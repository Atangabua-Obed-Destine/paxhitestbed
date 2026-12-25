<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use Illuminate\Support\Facades\DB;

/**
 * Builds one month's document and queues it, if it needs to go.
 *
 * The same rules for the report, the daybook and the budget sheet:
 *   - a month already received by the console goes again only when it changed,
 *     as a new version beside the old one;
 *   - what cannot be built, or is not valid, leaves what was sent as it is;
 *   - a month that was sent with something in it is not replaced by an empty
 *     one when the ledger has nothing at all for it. An entry taken back leaves
 *     both entries behind; a table lost, or a backup restored from before that
 *     month, leaves none. Somebody has to look first;
 *   - nor by a poorer one: with the entries lost, a daybook and a budget sheet
 *     can still be made from the receipts and the payments, without the loans,
 *     the transfers and the corrections that only the accounts have.
 */
class MonthFiler
{
    public const UNCHANGED = 'unchanged';

    public const NOTHING = 'nothing for this month';

    public const KEPT = 'kept back';

    public const INVALID = 'not valid';

    public function __construct(private OutboxService $outbox)
    {
    }

    /**
     * @param  \Closure(int): ?array|null  $build  builds it for a given sequence; the document's own way by default
     * @param  array{dry?: bool, send?: bool, sequence?: ?int, allow_empty?: bool}  $options
     * @return array{outcome: string, document: ?array, detail: ?string}
     *     outcome is a constant above, or the state of the queued item, or 'not queued' on a dry run
     */
    public function file(MonthlyDocument $source, string $period, array $options = [], ?\Closure $build = null): array
    {
        $build ??= fn (int $sequence) => $source->document($period, $sequence);
        $kind = $source->kind();
        $forced = $options['sequence'] ?? null;
        $latest = $forced ? null : $this->outbox->latest($kind, $period);
        $document = $build($forced ?? $latest?->sequence ?? 1);

        if ($document === null) {
            return ['outcome' => self::NOTHING, 'document' => null, 'detail' => null];
        }

        if ($source->isEmpty($document) && ! ($options['allow_empty'] ?? false)
            && $this->holdsSomething($source, $latest) && $this->nothingInTheLedger($period)) {
            return ['outcome' => self::KEPT, 'document' => null,
                'detail' => 'The accounts have no entry at all for this month now, and they had when it was last sent. '
                    .'What was sent before was kept. If the entries were removed on purpose, run this again with --allow-empty.'];
        }

        if ($latest !== null && ! ($options['allow_empty'] ?? false) && $source->changed($latest, $document)
            && $lost = $this->monthsLost($period, $document)) {
            return ['outcome' => self::KEPT, 'document' => null,
                'detail' => 'The entries of '.implode(', ', array_map(fn (string $month) => Carbon::createFromFormat('!Y-m', $month)->format('F Y'), $lost))
                    .' are no longer in the accounts, and they were when the report was sent. What was sent before was kept. '
                    .'If the entries were removed on purpose, run: php artisan edutrustpay:report '.implode(' ', $lost).' --allow-empty. The rest then follows the next night.'];
        }

        if ($latest?->isDelivered()) {
            if (! $source->changed($latest, $document)) {
                // Compared whole once, and right: from now on like any other.
                if ($latest->isOfOlderEdition() && ! ($options['dry'] ?? false)) {
                    EdutrustPayOutbox::whereKey($latest->id)->toBase()->update(['edition' => EdutrustPayOutbox::EDITION]);
                }

                return ['outcome' => self::UNCHANGED, 'document' => $document, 'detail' => null];
            }

            $document = ['sequence' => $latest->sequence + 1] + $document;
        }

        // Found out here, not at the other end after a round trip on a hotspot.
        if ($errors = $source->errors($document)) {
            return ['outcome' => self::INVALID, 'document' => $document, 'detail' => implode('; ', array_slice($errors, 0, 5))];
        }

        if ($options['dry'] ?? false) {
            return ['outcome' => 'not queued', 'document' => $document, 'detail' => null];
        }

        $item = $this->outbox->enqueue($document, $kind);

        if ($options['send'] ?? false) {
            $this->outbox->deliver($item);
            $item = $this->outbox->latest($kind, $period);
        }

        return ['outcome' => $item->status, 'document' => $document, 'detail' => null];
    }

    private function holdsSomething(MonthlyDocument $source, ?EdutrustPayOutbox $sent): bool
    {
        return $sent !== null && ! $source->isEmpty(Canonical::decode($sent->payload));
    }

    /**
     * The months this document leans on whose entries were in the last report
     * and are here no more: its own, and for a budget sheet those since the
     * budget began. A report sent since without them says that it was meant.
     *
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function monthsLost(string $period, array $document): array
    {
        $reports = EdutrustPayOutbox::where('kind', 'report')
            ->whereBetween('period', [min($period, substr($document['budget']['starts'] ?? $period, 0, 7)), $period])
            ->orderBy('sequence')->get(['period', 'payload'])->keyBy('period')->sortKeys();

        return $reports->filter(function (EdutrustPayOutbox $last) {
            $report = Canonical::decode($last->payload);

            // A month with no entry of its own still had the cash of those before it.
            return in_array(Capability::LEDGER, $report['capabilities'] ?? [], true)
                && ((int) ($report['financial']['control']['journal_entry_count'] ?? 0) > 0 ? $this->nothingInTheLedger($last->period)
                    : ! (new LedgerSummaryService($last->period))->hasStarted());
        })->keys()->all();
    }

    /** Not even an entry taken back, thrown away or not yet posted. */
    private function nothingInTheLedger(string $period): bool
    {
        $month = Carbon::createFromFormat('!Y-m', $period);

        return DB::table('journal_entries')->whereBetween('entry_date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->doesntExist();
    }
}
