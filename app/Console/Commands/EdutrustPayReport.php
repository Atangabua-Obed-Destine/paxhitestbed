<?php

namespace App\Console\Commands;

use App\Services\EdutrustPay\LastRuns;
use App\Services\EdutrustPay\MonthlyDocument;
use App\Services\EdutrustPay\PeriodReportBuilder;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\Validator;

/**
 * Builds this institution's monthly report and queues it for delivery.
 *
 * The report is generated from the ledger, never authored. There is no screen
 * for editing it before it goes.
 */
class EdutrustPayReport extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:report
        {period?* : Only these months, YYYY-MM. Otherwise every month already sent, this school year and the last}
        {--months= : At least the last N complete months}
        {--to-date : Also the month in progress, up to today, filed provisional and sent again as it changes}
        {--sequence= : Force a sequence. Normally worked out: unchanged months are skipped, changed ones refiled}
        {--status= : Force provisional or final instead of deciding from the accounting period}
        {--allow-empty : Send a month even when its entries are no longer in the accounts}
        {--dry-run : Build and show the figures without queueing anything}
        {--send : Attempt delivery immediately rather than waiting for the flush}';

    protected $description = 'Build the monthly EdutrustPay report from the ledger and queue it.';

    protected function kind(): string
    {
        return 'report';
    }

    protected function builder(MonthlyDocument $source, string $period): ?\Closure
    {
        return fn (int $sequence) => $source->build($period, $sequence, $this->option('status') ?: null);
    }

    protected function headings(): array
    {
        return ['Status', 'Capabilities', 'Income', 'Expenditure', 'Warnings'];
    }

    /**
     * Warnings are NOT errors: an unbalanced ledger is exactly the kind of thing
     * the console needs to be told about, so it is sent.
     */
    protected function figures(array $document): array
    {
        return [
            $document['status'],
            implode(', ', $document['capabilities']),
            $this->total($document, 'income_by_group'),
            $this->total($document, 'expenditure_by_group'),
            implode(',', array_column(app(Validator::class)->validate($document)['warnings'], 'code')) ?: '—',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function total(array $payload, string $key): string
    {
        if (! isset($payload['financial'][$key])) {
            return '—';
        }

        $groups = (array) $payload['financial'][$key];

        return number_format((float) Money::sum(array_values($groups))->value(), 0, '.', ' ');
    }

    /** All there is to know about the newest month, and of the others why a part is not sent. */
    protected function remarks(MonthlyDocument $source, array $months): array
    {
        $newest = array_pop($months);
        $why = [];

        foreach ($months as $month) {
            foreach ($source->leftOut($month) as $reason) {
                $why[$reason][] = $month;
            }
        }

        return $newest === null ? [] : array_merge($source->remarks($newest),
            array_map(fn (string $reason, array $months) => LastRuns::namesOf($months).': '.sprintf($reason, 'then'), array_keys($why), $why));
    }

    /**
     * Say plainly what is not being reported.
     *
     * Somebody reading the console will see "not yet reporting" against these
     * and should be able to find out why from this end without guessing.
     */
    protected function afterwards(): void
    {
        $missing = PeriodReportBuilder::notSent();

        if ($missing === []) {
            return;
        }

        $this->newLine();
        $this->line('<comment>Not declared:</comment> '.implode(', ', $missing));
        $this->line('The console will show these as "doesn\'t send this" rather than as zero, which is the intent.');

        if (in_array(Capability::BUDGET, $missing, true)) {
            $this->line('  budget — not part of this report. The budget sheet is sent on its own by edutrustpay:budget-sheet.');
        }
    }
}
