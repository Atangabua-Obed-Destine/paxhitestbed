<?php

namespace App\Services\WhatsApp;

use App\Models\Application;
use App\Models\Student;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Support\WhatsAppNumber;
use App\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The line every automatic message stands in, and the only way out of it.
 *
 *   prepare()  puts one message in the line, or says why this person gets none
 *   run()      sends what is due (artisan whatsapp:work, every two minutes)
 *
 * In the moment a message leaves, everything is asked again: is it still true,
 * does the person still agree, is it a decent hour, is there room in Meta's
 * daily limit. A message is taken out of the line before it is handed to Meta,
 * so two runs can never send the same one, and one that Meta did not answer
 * for is never sent again by itself.
 */
class Outbox
{
    /** Older than this in the line, a message has lost its meaning. */
    public const STALE_DAYS = 3;

    public const TRIES = 5;

    public function __construct(protected Facts $facts)
    {
    }

    /**
     * @param array{subject: int, about?: array, once: string, batch?: ?WhatsAppBatch, after?: ?Carbon, parent?: bool} $m
     * @return WhatsAppMessage|string|null the message; why there is none; null when it was prepared before
     */
    public function prepare(string $kind, Student|Application|User $person, array $m): WhatsAppMessage|string|null
    {
        $parent = $m['parent'] ?? false;
        if (WhatsAppMessage::where('once', $m['once'])->exists()) {
            return null;
        }
        if ($why = $this->unwilling($person, $parent)) {
            return $why;
        }
        $number = $this->number($person, $parent);
        if (!$number) {
            return $parent ? __('No mobile number for the parent.') : __('No usable mobile number.');
        }

        $batch = $m['batch'] ?? null;
        $message = new WhatsAppMessage([
            'direction' => 'out', 'kind' => $kind, 'subject_id' => $m['subject'],
            'student_id' => $person instanceof Student ? $person->id : null,
            'application_id' => $person instanceof Application ? $person->id : null,
            'user_id' => $person instanceof User ? $person->id : null,
            'to_parent' => $parent, 'batch_id' => optional($batch)->id, 'once' => $m['once'], 'about' => $m['about'] ?? [],
            'number' => $number, 'body' => '', 'send_after' => $m['after'] ?? null,
            'status' => $batch && $batch->status === WhatsAppBatch::CHECK ? WhatsAppMessage::CHECK : WhatsAppMessage::WAITING,
        ]);
        $facts = $this->facts->of($message);
        if (isset($facts['skip'])) {
            return $facts['skip'];
        }
        $message->body = Texts::fill(Facts::textOf($message), array_map([Texts::class, 'clean'], $facts['values']));

        try {
            $message->save();
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return null; // another run was a moment quicker
            }
            throw $e;
        }

        return $message;
    }

    /** Why this person is not written to, or null. */
    public function unwilling(Student|Application|User $person, bool $parent = false): ?string
    {
        $answer = WhatsAppConsent::of($person);

        return match (true) {
            !$answer => __('Has not said yes to WhatsApp messages.'),
            !$answer->agreed => __('Does not want WhatsApp messages.'),
            $parent && !$answer->parent_agreed => __('The student did not agree to messages to the parent.'),
            default => null,
        };
    }

    public function number(Student|Application|User $person, bool $parent = false): ?string
    {
        if (!$parent) {
            return WhatsAppNumber::all($person->phone)[0] ?? null;
        }
        $own = WhatsAppNumber::all($person->phone);
        foreach ($person instanceof Student ? $person->relatives()->orderBy('id')->pluck('phone') : [] as $phone) {
            foreach (WhatsAppNumber::all($phone) as $number) {
                if (!in_array($number, $own, true)) {
                    return $number;
                }
            }
        }

        return null;
    }

    /**
     * Send what is due.
     *
     * @return array{sent: int, skipped: int, failed: int, left: int, why: ?string}
     */
    public function run(?Carbon $now = null, ?int $most = null, int $seconds = 90): array
    {
        $now ??= now();
        $done = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'left' => 0, 'why' => null];
        $account = WhatsAppAccount::current();
        $until = microtime(true) + $seconds;
        $most ??= (int) config('whatsapp.per_run');

        // Taken out of the line, and the run died before Meta answered.
        WhatsAppMessage::where('status', WhatsAppMessage::SENDING)->where('updated_at', '<', $now->copy()->subMinutes(10))
            ->update(['status' => WhatsAppMessage::UNSURE, 'error' => __('The system was interrupted while sending it, so it may or may not have gone.')]);

        $due = fn () => WhatsAppMessage::where('status', WhatsAppMessage::WAITING)
            ->where(fn ($q) => $q->whereNull('send_after')->orWhere('send_after', '<=', $now));
        $stop = function (string $why) use (&$done, $due) {
            $done['why'] = $why;
            $done['left'] = $due()->count();

            return $done;
        };

        if (!$account->ready()) {
            return $stop($account->problem ?: __('WhatsApp is switched off.'));
        }
        if ($why = self::closedNow($account, $now)) {
            return $stop($why);
        }

        $reached = $this->reachedToday($now);
        $limit = $account->dailyLimit();
        $meta = new Meta($account);
        $this->facts->forget();

        // One person's own news (a payment, an answer) before the long lists.
        foreach ($due()->orderByRaw('batch_id is not null')->orderBy('id')->limit($most)->pluck('id') as $id) {
            if (microtime(true) > $until) {
                break;
            }
            $m = WhatsAppMessage::find($id);
            if (!$m) {
                continue;
            }
            if (!isset($reached[$m->number]) && count($reached) >= $limit) {
                return $stop(__('Meta\'s limit of :n people a day is reached. The rest goes tomorrow.', ['n' => $limit]));
            }

            // Out of the line first: whoever changes the row is the one who sends.
            $mine = WhatsAppMessage::where('id', $id)->where('status', WhatsAppMessage::WAITING)
                ->update(['status' => WhatsAppMessage::SENDING, 'tries' => $m->tries + 1, 'updated_at' => now()]);
            if ($mine !== 1) {
                continue;
            }
            $m->refresh();

            $result = $this->sendOne($m, $account, $meta, $now);
            if ($result === 'sent') {
                $done['sent']++;
                $reached[$m->number] = true;
                usleep(WhatsAppAccount::training() ? 0 : 150000);
            } elseif ($result === 'skipped') {
                $done['skipped']++;
            } elseif ($result === 'stop') {
                return $stop((string) $account->problem);
            } else {
                $done['failed']++;
            }
        }
        $done['left'] = $due()->count();

        return $done;
    }

    /** @return string sent | skipped | failed | stop */
    protected function sendOne(WhatsAppMessage $m, WhatsAppAccount $account, Meta $meta, Carbon $now): string
    {
        $skip = function (string $why) use ($m) {
            $m->update(['status' => WhatsAppMessage::SKIPPED, 'error' => mb_substr($why, 0, 500)]);

            return 'skipped';
        };

        try {
            $since = $m->send_after && $m->send_after->gt($m->created_at) ? $m->send_after : $m->created_at;
            if ($m->tries <= 1 && $since->lt($now->copy()->subDays(self::STALE_DAYS))) {
                return $skip(__('Waited too long, so it was not sent any more.'));
            }
            if (!$account->uses($m->kind) || ($m->to_parent && (!$account->setting('parents') || !$account->approved('fee_parent')))) {
                return $skip(__('This kind of message was switched off, or its text is not approved.'));
            }
            $person = $m->person();
            if (!$person) {
                return $skip(__('This person is no longer in the system.'));
            }
            if ($why = $this->unwilling($person, $m->to_parent)) {
                return $skip($why);
            }
            $number = $this->number($person, $m->to_parent);
            if (!$number) {
                return $skip(__('No usable mobile number.'));
            }
            $facts = $this->facts->of($m);
            if (isset($facts['skip'])) {
                return $skip($facts['skip']);
            }
        } catch (\Throwable $e) {
            // Nothing was handed to Meta, so it can wait for the next run.
            Log::error('WhatsApp message could not be written', ['id' => $m->id, 'kind' => $m->kind, 'error' => $e->getMessage()]);
            $this->later($m, 'system', __('The system could not work out this message.'));

            return 'failed';
        }

        $text = Facts::textOf($m);
        $values = array_map([Texts::class, 'clean'], $facts['values']);
        $m->fill(['number' => $number, 'body' => Texts::fill($text, $values), 'template' => $account->template($text)['name']])->save();

        if (WhatsAppAccount::training()) {
            $m->update(['status' => WhatsAppMessage::SENT, 'sent_at' => now(), 'wamid' => 'training-' . $m->id,
                'error' => __('Training copy: nothing was really sent.')]);

            return 'sent';
        }

        $answer = $meta->sendTemplate($number, $text, $values);
        if ($answer['ok']) {
            $m->update(['status' => WhatsAppMessage::SENT, 'sent_at' => now(), 'wamid' => $answer['json']['messages'][0]['id'], 'error_code' => null, 'error' => null]);

            return 'sent';
        }

        return $this->refusedBy($m, $account, $answer['code'], $answer['words'], $answer['what']);
    }

    /** What Meta's refusal means for this message and for the others; also used when the news comes later. */
    public function refusedBy(WhatsAppMessage $m, WhatsAppAccount $account, string $code, string $words, string $what): string
    {
        if ($what === 'unsure') {
            $m->update(['status' => WhatsAppMessage::UNSURE, 'error_code' => $code, 'error' => $words]);

            return 'failed';
        }
        if ($what === 'retry') {
            $this->later($m, $code, $words);

            return 'failed';
        }
        if ($what === 'stop') {
            // Not this message's fault: it goes back in the line.
            $m->update(['status' => WhatsAppMessage::WAITING, 'tries' => max(0, $m->tries - 1), 'error_code' => $code, 'error' => $words, 'wamid' => null]);
            $account->stop($code, $words);

            return 'stop';
        }

        if ($what === 'text') {
            $kind = Facts::textOf($m);
            $account->setTemplate($kind, ['status' => $code === '132015' || $code === '132016' ? 'PAUSED' : 'UNKNOWN', 'reason' => $words]);
            $account->save();
        }
        $m->update(['status' => WhatsAppMessage::FAILED, 'error_code' => $code, 'error' => $words]);

        return 'failed';
    }

    /** Again in 5 minutes, then 20, an hour, 4 hours; then it is given up. */
    protected function later(WhatsAppMessage $m, string $code, string $words): void
    {
        $m->update($m->tries >= self::TRIES
            ? ['status' => WhatsAppMessage::FAILED, 'error_code' => $code, 'error' => $words]
            : ['status' => WhatsAppMessage::WAITING, 'error_code' => $code, 'error' => $words,
                'send_after' => now()->addMinutes([5, 20, 60, 240][$m->tries - 1] ?? 240)]);
    }

    /** Different people the school's number wrote to in the last 24 hours. @return array<string, bool> */
    public function reachedToday(?Carbon $now = null): array
    {
        return WhatsAppMessage::where('direction', 'out')->whereNotNull('wamid')
            ->where('sent_at', '>', ($now ?? now())->copy()->subDay())->distinct()->pluck('number')->mapWithKeys(fn ($n) => [$n => true])->all();
    }

    /** Nobody is written to at night. */
    public static function closedNow(WhatsAppAccount $account, Carbon $now): ?string
    {
        $time = $now->format('H:i');
        if ($time < $account->setting('from') || $time >= $account->setting('until')) {
            return __('Messages go between :from and :until.', ['from' => $account->setting('from'), 'until' => $account->setting('until')]);
        }
        if ($now->isSunday() && !$account->setting('sunday')) {
            return __('No messages on Sundays.');
        }

        return null;
    }
}
