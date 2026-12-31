<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Signer;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Queues signed pushes locally and delivers them when the network allows.
 *
 * Two jobs, deliberately separated:
 *   enqueue()  serialise, sign, store. Never touches the network.
 *   flush()    deliver what is waiting. Never rebuilds a payload.
 *
 * That separation is the whole point of an outbox here. A bursary server loses
 * power and has a phone hotspot for a few minutes a day; if reporting a month
 * required the network to be up at the moment the month closed, months would
 * simply go missing — and on the console a missing month is indistinguishable
 * from an institution that has stopped reporting.
 *
 * A RETRY SENDS THE ORIGINAL BYTES. The signature covers exactly those bytes,
 * so rebuilding on retry would produce a different document; worse, if the
 * ledger moved in between, it would be a silent restatement of a month nobody
 * meant to restate.
 *
 * And a month may be prepared again while it is on its way. The answer is then
 * about figures this outbox no longer holds, and is not written on the new ones:
 * see answered().
 */
class OutboxService
{
    /** What is sent for each month, and who builds it. @var array<string, class-string<MonthlyDocument>> */
    public const SOURCES = [
        'report' => PeriodReportBuilder::class,
        'daybook' => DaybookExporter::class,
        'budget_sheet' => BudgetSheetExporter::class,
    ];

    /** What becomes of the reports of a school that is switched off on the console. */
    public const WAITS_FOR_THAT = 'What there is to send waits here, and goes on its own once that is done.';

    /**
     * Store a signed payload for delivery.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(array $payload, string $kind = 'report'): EdutrustPayOutbox
    {
        $json = Canonical::encode($payload);

        return EdutrustPayOutbox::updateOrCreate(
            [
                'kind' => $kind,
                'period' => $payload['period'] ?? null,
                'sequence' => $payload['sequence'] ?? 1,
            ],
            [
                'payload' => $json,
                'payload_hash' => hash('sha256', $json),
                'status' => EdutrustPayOutbox::PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_status_code' => null,
                'last_response' => null,
            ] + (EdutrustPayOutbox::keepsEdition() ? ['edition' => EdutrustPayOutbox::EDITION] : [])
        );
    }

    /**
     * The newest document of a kind held for a month, in any state.
     *
     * @param  string  $kind  'report', 'daybook' or 'budget_sheet'
     */
    public function latest(string $kind, string $period): ?EdutrustPayOutbox
    {
        return EdutrustPayOutbox::query()
            ->where('kind', $kind)
            ->where('period', $period)
            ->orderByDesc('sequence')
            ->first();
    }

    /** Everything but the payload, which can be large. */
    public const LIST_COLUMNS = [
        'id', 'kind', 'period', 'sequence', 'status', 'attempts', 'next_attempt_at',
        'delivered_at', 'last_status_code', 'last_response', 'created_at', 'updated_at',
    ];

    /**
     * Items the console refused that still matter: those not since replaced by
     * a later version of the same month that did go through.
     *
     * The one rule for this. The delivery, the check-in and the settings page
     * all ask here, so they never give different numbers.
     *
     * @return Collection<int, EdutrustPayOutbox>
     */
    public function problems(): Collection
    {
        $deliveredUpTo = EdutrustPayOutbox::where('status', EdutrustPayOutbox::DELIVERED)
            ->selectRaw('kind, period, MAX(sequence) as seq')
            ->groupBy('kind', 'period')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->kind.'|'.$row->period => (int) $row->seq]);

        // A check-in has no versions: a failed one is replaced only by a check-in
        // delivered after it, not by an older one that went through.
        $lastCheckIn = EdutrustPayOutbox::where('kind', 'heartbeat')->where('status', EdutrustPayOutbox::DELIVERED)->max('delivered_at');

        return EdutrustPayOutbox::where('status', EdutrustPayOutbox::FAILED)
            ->orderBy('id')
            ->get(self::LIST_COLUMNS)
            ->filter(fn ($row) => $row->kind === 'heartbeat'
                ? ! $lastCheckIn || Carbon::parse($lastCheckIn)->lt($row->updated_at)
                : ($deliveredUpTo[$row->kind.'|'.$row->period] ?? 0) < $row->sequence)
            ->values();
    }

    /**
     * Put what the console refused, and still matters, back in the queue. A
     * refused version that was replaced stays where it is: sent again, it would
     * only be refused again.
     */
    public function retryProblems(): int
    {
        return EdutrustPayOutbox::whereIn('id', $this->problems()->pluck('id'))
            ->update(['status' => EdutrustPayOutbox::PENDING, 'attempts' => 0, 'next_attempt_at' => null]);
    }

    /**
     * File a correction after the console said it already holds other figures.
     *
     * Happens when this outbox has lost its history (a restored database, a
     * reinstall) and the books differ from what was filed. Going to the next
     * sequence records it openly as a restatement; stopping here would leave the
     * console holding the old figures with only a log line to say so.
     */
    private function refileAfterConflict(EdutrustPayOutbox $item, string $body): ?EdutrustPayOutbox
    {
        $current = json_decode($body, true)['current_sequence'] ?? null;

        if (! isset(self::SOURCES[$item->kind]) || ! is_int($current)) {
            return null;
        }

        try {
            $source = app(self::SOURCES[$item->kind]);
            $document = $source->document($item->period, $current + 1);

            // A system set up again from nothing has an empty month where the
            // console has the real one. What the console has stands.
            return $document === null || $source->isEmpty($document) ? null : $this->enqueue($document, $item->kind);
        } catch (\Throwable $e) {
            Log::error('EdutrustPay could not refile a conflicting month.', [
                'period' => $item->period,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Attempt delivery of everything that is due.
     *
     * @return array{attempted: int, delivered: int, deferred: int, failed: int}
     */
    public function flush(?int $limit = null): array
    {
        $result = ['attempted' => 0, 'delivered' => 0, 'deferred' => 0, 'failed' => 0];

        // One at a time: a year of daybooks is too much to hold at once.
        $due = EdutrustPayOutbox::due()->when($limit, fn ($q) => $q->limit($limit))->pluck('id');

        foreach ($due as $id) {
            if (! $item = EdutrustPayOutbox::find($id)) {
                continue;
            }

            $result['attempted']++;

            $outcome = $this->deliver($item);
            $result[$outcome]++;

            // No network, somebody else answering, a school switched off, or a
            // console that asks to slow down: the rest will not get through
            // either. Stop rather than burning every item's attempt count on it.
            if ($outcome === 'deferred' && ((int) $item->last_status_code < 400 || $item->last_status_code === 429 || $item->isHeldBack())) {
                break;
            }
        }

        return $result;
    }

    /**
     * Whether this is the console saying that it holds what was sent: accepted,
     * or duplicate, the expected outcome of a retry that succeeded the first time
     * and lost the reply. A check-in is answered with ok.
     *
     * The code alone does not say it. The sign-in page of a hotspot answers 200
     * to everything, and a month counted as delivered there was lost.
     */
    public static function received(Response $response, string $kind): bool
    {
        return in_array($response->status(), [200, 202], true)
            && in_array($response->json('status'), $kind === 'heartbeat' ? ['ok'] : ['accepted', 'duplicate'], true);
    }

    /**
     * @return 'delivered'|'deferred'|'failed'
     */
    public function deliver(EdutrustPayOutbox $item): string
    {
        $settings = app(SettingsResolver::class)->resolve();

        if ($settings === null) {
            $item->forceFill([
                'status' => EdutrustPayOutbox::FAILED,
                'last_response' => 'No EdutrustPay credentials configured. Set them under Settings.',
            ])->save();

            return 'failed';
        }

        $endpoint = rtrim($settings['endpoint'], '/');
        $path = match ($item->kind) {
            'heartbeat' => '/api/v1/heartbeat',
            'daybook' => '/api/v1/daybook',
            'budget_sheet' => '/api/v1/budget-sheet',
            default => '/api/v1/reports',
        };

        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $signature = Signer::signRaw($item->payload, $timestamp, $settings['secret']);

        $item->increment('attempts');

        try {
            $response = Http::withHeaders([
                'X-Edutrust-Key-Id' => $settings['key_id'],
                'X-Edutrust-Timestamp' => $timestamp,
                'X-Edutrust-Signature' => $signature,
                'Accept' => 'application/json',
            ])
                ->withBody($item->payload, 'application/json')
                ->timeout((int) config('edutrustpay.timeout', 30))
                ->post($endpoint.$path);
        } catch (\Throwable $e) {
            // No network at all. Not a failure of the report — try again later.
            return $this->defer($item, null, $e->getMessage());
        }

        $status = $response->status();
        $body = (string) $response->body();

        if (self::received($response, $item->kind)) {
            $this->answered($item, [
                'status' => EdutrustPayOutbox::DELIVERED,
                'delivered_at' => now(),
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ]);

            return 'delivered';
        }

        /*
         * The school is switched off on the console. Nothing is wrong with what
         * was sent, so it waits, however long that takes, and is due at every
         * delivery: it goes as soon as the school is switched on again.
         */
        if ($response->json('error') === 'institution_inactive') {
            $this->answered($item, [
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ]);

            return 'deferred';
        }

        /*
         * 4xx means this payload will never be accepted, however many times it
         * is sent: a bad signature, an unsupported contract version, a sequence
         * conflict. Retrying is pointless and would bury the real problem under
         * attempt counts, so it stops and stays visible.
         *
         * 409 is one exception: this month was already filed with different
         * figures at the same sequence, so it is refiled at the next sequence.
         * 408 and 429 are the other: too slow, or too many in one minute. Nothing
         * is wrong with the payload, so it waits for the next delivery. So it does
         * when a web page says no: that is something on the way, not the console,
         * unless it says that the payload is too large (413).
         */
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true) && (is_array($response->json()) || $status === 413)) {
            if (! $this->answered($item, [
                'status' => EdutrustPayOutbox::FAILED,
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ])) {
                return 'deferred';
            }

            Log::warning('EdutrustPay rejected a push and it will not be retried.', [
                'outbox_id' => $item->id,
                'period' => $item->period,
                'status' => $status,
                'response' => mb_substr($body, 0, 500),
            ]);

            if ($status === 409 && ($next = $this->refileAfterConflict($item, $body))) {
                return $this->deliver($next);
            }

            return 'failed';
        }

        // 5xx, or an answer that is not the console's: probably temporary.
        return $this->defer($item, $status, $body);
    }

    /**
     * Write down what came of a delivery, if the row still holds what was sent.
     *
     * When the month was prepared again meanwhile, the row holds figures that no
     * console has seen: it stays waiting, as it was queued. The next delivery
     * sends it, and the console's own answer then makes it the next version.
     *
     * @param  array<string, mixed>  $outcome
     * @return bool whether the row still holds what was sent
     */
    private function answered(EdutrustPayOutbox $item, array $outcome): bool
    {
        // flush() reads the answer from the item, whatever became of its row.
        $item->forceFill($outcome);

        $asSent = fn () => EdutrustPayOutbox::whereKey($item->id)->where('payload_hash', $item->payload_hash);
        $asSent()->update($outcome);

        // Asked again: MySQL counts a row that already said the same as not updated.
        return $asSent()->exists();
    }

    /**
     * Schedule another attempt, or give up once the backoff is exhausted.
     *
     * Only the console itself can make it give up, by failing on it each time.
     * While nothing answers, or something on the way does, the console has not
     * seen it: the try is not counted, and it waits for the next delivery, however
     * long it takes. The same when the console asks to slow down.
     *
     * @return 'deferred'|'failed'
     */
    private function defer(EdutrustPayOutbox $item, ?int $status, string $message): string
    {
        if ($status < 500 || ! is_array(json_decode($message, true))) {
            $this->answered($item, [
                'attempts' => max(0, $item->attempts - 1),
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_response' => mb_substr($message, 0, 2000),
            ]);

            return 'deferred';
        }

        $max = (int) config('edutrustpay.max_attempts', 12);

        if ($item->attempts >= $max) {
            if (! $this->answered($item, [
                'status' => EdutrustPayOutbox::FAILED,
                'last_status_code' => $status,
                'last_response' => mb_substr($message, 0, 2000),
            ])) {
                return 'deferred';
            }

            Log::error('EdutrustPay push gave up after repeated failures.', [
                'outbox_id' => $item->id,
                'period' => $item->period,
                'attempts' => $item->attempts,
            ]);

            return 'failed';
        }

        $schedule = (array) config('edutrustpay.backoff_minutes', [1, 5, 15, 60, 240, 720]);
        $minutes = $schedule[min($item->attempts - 1, count($schedule) - 1)] ?? end($schedule);

        $this->answered($item, [
            'next_attempt_at' => now()->addMinutes($minutes),
            'last_status_code' => $status,
            'last_response' => mb_substr($message, 0, 2000),
        ]);

        return 'deferred';
    }
}
