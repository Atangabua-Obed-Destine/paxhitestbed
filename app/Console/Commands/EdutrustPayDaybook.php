<?php

namespace App\Console\Commands;

use App\Services\EdutrustPay\MonthlyDocument;
use Carbon\Carbon;

/**
 * Sends each month's daybook to the console, separately from the monthly report
 * so that a large daybook failing can never hold the report back.
 *
 * Unchanged months are skipped, and a month that has changed is filed again at the
 * next sequence, where the console keeps both versions.
 */
class EdutrustPayDaybook extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:daybook
        {period?* : Only these months, YYYY-MM. Otherwise every month already sent, this school year and the last}
        {--months= : At least the last N complete months}
        {--to-date : Also the month in progress, up to today, sent again as it changes}
        {--allow-empty : Send a month even when its entries are no longer in the accounts}
        {--dry-run : Build and count the lines without queueing anything}
        {--send : Attempt delivery immediately rather than waiting for the flush}';

    protected $description = 'Queue each month\'s daybook for the EdutrustPay console. These lines name people.';

    protected function kind(): string
    {
        return 'daybook';
    }

    protected function headings(): array
    {
        return ['Lines', 'Money in', 'Money out'];
    }

    protected function figures(array $document): array
    {
        return [count($document['lines']), $document['money_in'], $document['money_out']];
    }

    /** Money the report does not have, because the ledger does not. */
    protected function remarks(MonthlyDocument $source, array $months): array
    {
        $remarks = [];

        foreach ($months as $period) {
            $difference = $source->difference($period);

            if ($difference['count'] > 0) {
                $remarks[] = sprintf('%s: %d record(s) of money are here and not in the accounts, %s FCFA in less out. They are in the daybook sent, and not in the report\'s change in cash.',
                    Carbon::createFromFormat('!Y-m', $period)->format('F Y'), $difference['count'], number_format((float) $difference['amount']->value(), 0, '.', ' '));
            }
        }

        return $remarks;
    }
}
