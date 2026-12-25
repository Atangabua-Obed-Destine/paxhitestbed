<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Money;

/**
 * This institution's daybook for one month, in the shape the console receives:
 * every movement of cash, bank and mobile money, from CashBook.
 *
 * Money in less money out equals the change in cash of the monthly report. When
 * it does not, money was recorded with no entry in the ledger: those lines say
 * so, and difference() says how much they come to.
 *
 * Nothing is typed in or edited on the way.
 *
 * THESE LINES NAME PEOPLE. The body chose to hold them, and the settings screen
 * says so to whoever runs this institution.
 */
class DaybookExporter implements MonthlyDocument
{
    /** @var array<string, array{count: int, cents: int}> what the ledger does not have, by month */
    private array $missing = [];

    public function __construct(private CashBook $book)
    {
    }

    public function kind(): string
    {
        return 'daybook';
    }

    public function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        return Daybook::changed($sent->payload, $document);
    }

    public function errors(array $document): array
    {
        return Daybook::errors($document);
    }

    public function isEmpty(array $document): bool
    {
        return ($document['lines'] ?? []) === [];
    }

    /**
     * @param  string  $period  calendar month, "YYYY-MM"
     * @return array<string, mixed>|null  null for a month with no money recorded, before the first entry in the accounts
     */
    public function document(string $period, int $sequence = 1): ?array
    {
        $settings = app(SettingsResolver::class)->resolve();

        if ($settings === null) {
            throw new \RuntimeException('No EdutrustPay credentials are configured.');
        }

        $lines = array_map(fn (array $line) => [
            'date' => $line['date'],
            'ref' => mb_substr($line['ref'], 0, 190),
            'description' => $line['description'],
            'party' => $line['party'] === null ? null : mb_substr($line['party'], 0, 190),
            'heading' => mb_substr($line['heading'], 0, 190),
            'kind' => $line['kind'],
            'direction' => $line['direction'],
            'amount' => Cents::money($line['cents']),
            'method' => $line['method'],
            'source_id' => $line['source_id'],
        ], $this->book->lines(...self::days($period)));

        $this->missing[$period] = $this->book->missingIn(...self::days($period));

        if ($lines === [] && ! (new LedgerSummaryService($period))->hasStarted()) {
            return null;
        }

        return Daybook::build($settings['institution_ref'], $period, $sequence, gmdate('Y-m-d\TH:i:s\Z'), 'XAF', $lines);
    }

    /**
     * Money in this daybook that the ledger does not have, so the monthly
     * report's change in cash does not have it either.
     *
     * @return array{count: int, amount: Money}
     */
    public function difference(string $period): array
    {
        $missing = $this->missing[$period] ?? $this->book->missingIn(...self::days($period));

        return ['count' => $missing['count'], 'amount' => Cents::money($missing['cents'])];
    }

    /** @return array{0: string, 1: string} the first and last day of a month */
    private static function days(string $period): array
    {
        $month = Carbon::createFromFormat('!Y-m', $period);

        return [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }
}
