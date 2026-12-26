<?php

namespace App\Services\EdutrustPay;

use App\Models\AccountingPeriod;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\EdutrustPayOutbox;
use App\Services\DaybookService;
use Carbon\Carbon;
use EdutrustPay\Contract\BudgetSheet;

/**
 * This institution's budget sheet at the end of one month, as its bursar reads it.
 *
 * Built by DaybookService::monthlySummary(), the same code behind the budget sheet
 * screen here, and on the same budget that screen would open for that month, so
 * the body and the bursar always read the same sheet.
 *
 * AND WHAT THE SHEET LEAVES OUT, so that it adds up to the daybook sent beside it:
 *
 *   - money on no budget line, or on a line since retired, is a line of its own
 *     under income and under expenditure: "Not on a budget line";
 *   - a last section, "other", holds what is no income and no spending (loans,
 *     capital, transfers, refunds), what was paid in cash for salaries, taxes and
 *     bills less the cost the sheet counts for them, and what the daybook has in
 *     another month or for another amount. It is money going out: money in has a
 *     minus.
 *
 * Income less expenditure, less capital, less other, is then money in less money
 * out in the daybook, for the month and since the budget began.
 */
class BudgetSheetExporter implements MonthlyDocument
{
    private const OTHER_SECTION = 'other';

    private const NEITHER = 'Loans, capital, transfers and refunds (money in has a minus)';

    private const PAID_LESS_COST = 'Salaries, taxes and supplier bills: paid in cash, less the cost counted above';

    /** Also true of money the accounts have nothing of: the daybook has it from the records, and may have it on another day. */
    private const RECORDED_OTHERWISE = 'Counted in another month, or for another amount, in the daybook';

    /** @var array<string, array<string, int>> what the sheet leaves out, by first and last day */
    private array $leftOut = [];

    /** @var array<int, int>|null the lines the sheet prints and can hold a figure, by id */
    private ?array $shown = null;

    public function __construct(private DaybookService $daybook, private CashBook $book)
    {
    }

    public function kind(): string
    {
        return 'budget_sheet';
    }

    public function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        return BudgetSheet::changed($sent->payload, $document);
    }

    public function errors(array $document): array
    {
        return BudgetSheet::errors($document);
    }

    /** Nothing moved on any line, whatever was budgeted. */
    public function isEmpty(array $document): bool
    {
        foreach ($document['lines'] ?? [] as $line) {
            if ((float) $line['month'] !== 0.0 || (float) $line['to_date'] !== 0.0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null  null when no budget covers the month
     */
    public function document(string $period, int $sequence = 1): ?array
    {
        $settings = app(SettingsResolver::class)->resolve();

        if ($settings === null) {
            throw new \RuntimeException('No EdutrustPay credentials are configured.');
        }

        $month = Carbon::createFromFormat('!Y-m', $period);

        // Matches MonthLinkController::budgetCovering(): where overlapping budgets
        // both cover a month, the newest wins there, so it wins here too.
        $budget = Budget::where('is_institutional', true)
            ->whereDate('start_date', '<=', $month->copy()->endOfMonth())
            ->whereDate('end_date', '>=', $month)
            ->orderByDesc('id')
            ->first();

        $accountingPeriod = AccountingPeriod::query()
            ->whereDate('start_date', '<=', $month->copy()->endOfMonth())
            ->whereDate('end_date', '>=', $month)
            ->orderBy('start_date')
            ->first();

        if (! $budget || ! $accountingPeriod) {
            return null;
        }

        $lines = array_values(array_map(fn (array $row) => [
            'code' => $row['line']->code,
            'name' => (string) $row['line']->name,
            'section' => (string) $row['line']->section,
            'heading' => (bool) $row['is_header'],
            'budget' => Cents::of($row['budget']),
            'month' => Cents::of($row['monthly']),
            'to_date' => Cents::of($row['cumulative']),
        ], $this->daybook->monthlySummary($budget, $accountingPeriod)['lines']));

        $starts = Carbon::parse($budget->start_date);
        $from = Carbon::parse($accountingPeriod->start_date);
        $to = Carbon::parse($accountingPeriod->end_date);

        $lines = array_merge($lines, $this->rest($lines, $this->between($from, $to), $this->between($starts->min($from), $to)));

        return BudgetSheet::build($settings['institution_ref'], $period, $sequence, gmdate('Y-m-d\TH:i:s\Z'), 'XAF', [
            'title' => (string) ($budget->title ?: $budget->budget_code ?: 'Budget'),
            'starts' => $starts->toDateString(),
            'ends' => Carbon::parse($budget->end_date)->toDateString(),
        ], array_map(fn (array $line) => ['budget' => Cents::money($line['budget']), 'month' => Cents::money($line['month']),
            'to_date' => Cents::money($line['to_date'])] + $line, $lines));
    }

    /**
     * The lines that make the sheet add up to the daybook, in its own signs:
     * income as money in, everything else as money out.
     *
     * @param  array<int, array<string, mixed>>  $lines  the bursar's own lines
     * @param  array<string, int>  $month  what they leave out in the month
     * @param  array<string, int>  $toDate  and since the budget began
     * @return list<array<string, mixed>>
     */
    private function rest(array $lines, array $month, array $toDate): array
    {
        $line = fn (string $name, string $section, int $inMonth, int $soFar) => ['code' => null, 'name' => $name, 'section' => $section,
            'heading' => false, 'budget' => 0, 'month' => $inMonth, 'to_date' => $soFar];
        $sum = fn (string $section, string $column) => array_sum(array_map(
            fn (array $l) => $l['section'] === $section && ! $l['heading'] ? $l[$column] : 0, $lines));

        $rest = [
            $line(CashBook::NO_LINE, BudgetLine::SECTION_INCOME, $month['income'], $toDate['income']),
            $line(CashBook::NO_LINE, BudgetLine::SECTION_EXPENDITURE, $month['spending'], $toDate['spending']),
            $line(self::NEITHER, self::OTHER_SECTION, $month['neither'], $toDate['neither']),
            $line(self::PAID_LESS_COST, self::OTHER_SECTION, $month['paid_less_cost'], $toDate['paid_less_cost']),
        ];

        // Whatever is left between the two: the same records, dated or counted
        // otherwise in the daybook. Said as a line, so it is never hidden.
        $dated = fn (array $left, string $column) => $sum(BudgetLine::SECTION_INCOME, $column) + $left['income']
            - $sum(BudgetLine::SECTION_EXPENDITURE, $column) - $sum(BudgetLine::SECTION_CAPITAL, $column) - $left['spending']
            - $left['neither'] - $left['paid_less_cost'] - $left['cash'];

        $rest[] = $line(self::RECORDED_OTHERWISE, self::OTHER_SECTION, $dated($month, 'month'), $dated($toDate, 'to_date'));

        return array_values(array_filter($rest, fn (array $l) => $l['month'] !== 0 || $l['to_date'] !== 0));
    }

    /**
     * What the bursar's sheet leaves out over some days, added up month by
     * month: each month is worked out once however many sheets need it.
     *
     * @return array{income: int, spending: int, neither: int, paid_less_cost: int, cash: int}
     */
    private function between(Carbon $from, Carbon $to): array
    {
        $sums = ['income' => 0, 'spending' => 0, 'neither' => 0, 'paid_less_cost' => 0, 'cash' => 0];

        for ($start = $from->copy(); $start->lte($to); $start = $start->copy()->addMonthNoOverflow()->startOfMonth()) {
            $end = $start->copy()->endOfMonth()->min($to);
            $days = [$start->toDateString(), $end->toDateString()];

            foreach ($this->leftOut[implode('|', $days)] ??= $this->leftOut(...$days) as $what => $cents) {
                $sums[$what] += $cents;
            }
        }

        return $sums;
    }

    /** @return array{income: int, spending: int, neither: int, paid_less_cost: int, cash: int} */
    private function leftOut(string $from, string $to): array
    {
        $this->shown ??= BudgetLine::sheet()->reject(fn ($line) => $line->is_header)->pluck('id')->flip()->all();
        $left = ['income' => 0, 'spending' => 0, 'neither' => 0, 'paid_less_cost' => 0, 'cash' => 0];

        foreach ($this->daybook->rows($from, $to) as $row) {
            // A payroll or a bill taken back is spending with a minus.
            $spending = isset($row['signed_amount']) || $row['direction'] === DaybookService::OUT;
            $cents = Cents::of($row['signed_amount'] ?? $row['amount']);

            if (! isset($this->shown[$row['line_id'] ?? 0])) {
                $left[$spending ? 'spending' : 'income'] += $cents;
            }

            if (in_array($row['source'], ['payroll', 'supplier_bill'], true)) {
                $left['paid_less_cost'] -= $cents;
            }
        }

        foreach ($this->book->lines($from, $to) as $line) {
            $net = CashBook::net([$line]);
            $left['cash'] += $net;

            match (true) {
                in_array($line['group'], ['payroll', 'remittance', 'supplier'], true) => $left['paid_less_cost'] -= $net,
                $line['group'] === 'other' => $left['neither'] -= $net,
                $line['group'] === 'by_hand' && $line['kind'] === 'expense' => $left['spending'] -= $net,
                $line['group'] === 'by_hand' => $left['income'] += $net,
                default => null, // on the sheet already, line by line
            };
        }

        return $left;
    }
}
