<?php

namespace App\Console\Commands;

/**
 * Sends the budget sheet as it stood at the end of each month. A month no budget
 * covers is skipped and said so, rather than sent as an empty sheet.
 */
class EdutrustPayBudgetSheet extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:budget-sheet
        {period?* : Only these months, YYYY-MM. Otherwise every month already sent, this school year and the last}
        {--months= : At least the last N complete months}
        {--to-date : Also the month in progress, up to today, sent again as it changes}
        {--allow-empty : Send a month even when its entries are no longer in the accounts}
        {--dry-run : Build the sheets without queueing anything}
        {--send : Attempt delivery immediately rather than waiting for the flush}';

    protected $description = 'Queue the budget sheet at the end of each month for the EdutrustPay console.';

    protected function kind(): string
    {
        return 'budget_sheet';
    }

    protected function headings(): array
    {
        return ['Budget', 'Lines'];
    }

    protected function figures(array $document): array
    {
        return [$document['budget']['title'], count($document['lines'])];
    }

    protected function nothing(): string
    {
        return 'no budget covers this month';
    }
}
