<?php

namespace App\Services;

use App\Models\BudgetLine;
use Illuminate\Support\Facades\DB;

/**
 * Does the budget sheet agree with the ledger?
 *
 * The two are computed by different routes from the same underlying money:
 *
 *   sheet   expense/income/fee -> category -> default_account_mappings.budget_line_id
 *   ledger  expense/income/fee -> category -> default_account_mappings.debit/credit_account_id
 *
 * They share the bridge table, so they agree by construction — but only for as
 * long as every category actually carries both halves of that mapping. Add an
 * expense category and forget its mapping and the sheet drifts from the accounts
 * silently, which is the failure this class exists to make loud.
 *
 * Nothing here recomputes either side: the sheet total comes from
 * BudgetActualsService (the one place that decides where money lands on the
 * sheet) and the ledger total from the posted journal lines.
 */
class BudgetReconciliationService
{
    /**
     * Which ledger class each section of the sheet should land in, and which way
     * round its balance runs.
     *
     * Capital is the interesting one: buying a vehicle is not an expense, so it
     * is capitalised to a class 2 asset rather than charged to class 6. The
     * sheet still shows it, because the Bursar budgets for it.
     */
    protected const SECTION_CLASSES = [
        'income' => ['class' => 7, 'normal' => 'credit', 'label' => 'Income'],
        'expenditure' => ['class' => 6, 'normal' => 'debit', 'label' => 'Expenditure'],
        'capital' => ['class' => 2, 'normal' => 'debit', 'label' => 'Capital'],
    ];

    public function __construct(protected BudgetActualsService $actuals)
    {
    }

    /**
     * Compare every section of the sheet with the ledger for a date range.
     *
     * @return array{
     *     sections: array<int, array{section:string,label:string,class:int,sheet:float,ledger:float,difference:float,agrees:bool,accounts:array}>,
     *     issues: array<int, array{type:string,detail:string}>,
     *     unallocated: array<string,float>,
     *     agrees: bool,
     *     from: ?string, to: ?string
     * }
     */
    public function reconcile(?string $from = null, ?string $to = null): array
    {
        $actuals = $this->actuals->forPeriod($from, $to);

        // A known, quantified difference, kept apart from real drift.
        //
        // When an overpaid fee's excess was applied to another fee as student
        // credit, the ledger posted it as cash received on that second fee too —
        // income, and cash, counted twice. The sheet counts the cash once, when
        // it arrived. So the sheet's income is lower than the ledger's by exactly
        // that credit. It is a pending ledger correction, reported by
        // `php artisan fees:credit-audit`; until it is made, it is named here
        // rather than turning the whole verdict red, and anything beyond it
        // still does.
        $creditPostedAsCash = $this->feeCreditPostedAsCash($from, $to);

        // The second is timing, and permanent by design. An overpayment is held
        // on account 419 until it settles another fee (StudentCreditLedger), so
        // the ledger takes it to income when it is used; the sheet, like the
        // daybook, counts fee cash in the month it arrived. Over a window the two
        // differ by exactly what the credit postings moved in or out of income.
        $creditTiming = $this->feeIncomeTiming($from, $to);

        // The third is money that passes through the school without being its
        // income or its cost: the owner's capital, fees collected for another
        // university and sent on. The sheet lists it, as cash in or out; the
        // ledger holds it in class 1 or 4, on purpose.
        $notResult = $this->movementsOutsideResult($from, $to);

        $sections = [];
        foreach (self::SECTION_CLASSES as $section => $meta) {
            $sheet = $this->actuals->sectionTotal($actuals['lines'], $section);
            $accounts = $this->ledgerAccounts($meta['class'], $meta['normal'], $from, $to);
            $ledger = array_sum(array_column($accounts, 'amount'));

            $difference = round($sheet - $ledger, 2);
            $explained = $section === 'income' ? -$creditPostedAsCash - $creditTiming : 0.0;
            $explained = round($explained + $notResult->where('section', $section)->sum('amount'), 2);

            $sections[] = [
                'section' => $section,
                'label' => $meta['label'],
                'class' => $meta['class'],
                'sheet' => $sheet,
                'ledger' => $ledger,
                'difference' => $difference,
                'explained' => $explained,
                'unexplained' => round($difference - $explained, 2),
                'agrees' => abs($difference - $explained) < 0.01,
                'accounts' => $accounts,
            ];
        }

        $knownDifferences = [];

        if (abs($creditPostedAsCash) > 0.009) {
            $knownDifferences[] = [
                'section' => 'income',
                'amount' => $creditPostedAsCash,
                'detail' => sprintf(
                    'The ledger posted %s FCFA of student credit as cash received: overpayment moved from one fee to another was booked as income on both fees. The sheet counts that cash once. This needs a ledger correction; run php artisan fees:credit-audit for the detail.',
                    number_format($creditPostedAsCash)
                ),
            ];
        }

        if (abs($creditTiming) > 0.009) {
            $knownDifferences[] = [
                'section' => 'income',
                'amount' => $creditTiming,
                'detail' => sprintf(
                    'Fee income timing: %s FCFA net. The sheet counts fee cash when it arrives. The ledger counts a fee as income when it is billed (fees on accrual), and money paid ahead or overpaid when it settles a fee (held on 419 until then). This is timing, not an error.',
                    number_format($creditTiming)
                ),
            ];
        }

        foreach ($notResult as $row) {
            $knownDifferences[] = [
                'section' => $row->section,
                'amount' => (float) $row->amount,
                'detail' => $row->section === 'income'
                    ? __(':amount FCFA received is on the sheet and is not income in the accounts: it is held on :account.', ['amount' => number_format((float) $row->amount), 'account' => $row->account])
                    : __(':amount FCFA paid is on the sheet and is not a cost in the accounts: it is held on :account.', ['amount' => number_format((float) $row->amount), 'account' => $row->account]),
            ];
        }

        $issues = array_merge(
            $this->unmappedCategories(),
            $this->unreachableLines(),
            $this->retiredLinesCarryingMoney($actuals['lines']),
        );

        // Money the sheet could not place is reported by BudgetActualsService
        // rather than dropped; surface it here as an issue in its own right.
        foreach ($actuals['unallocated'] as $source => $amount) {
            if ($amount > 0) {
                $issues[] = [
                    'type' => 'unallocated',
                    'detail' => sprintf('%s: %s FCFA could not be placed on any budget line', $source, number_format($amount)),
                ];
            }
        }

        $agrees = true;
        foreach ($sections as $s) {
            $agrees = $agrees && $s['agrees'];
        }

        return [
            'sections' => $sections,
            'issues' => $issues,
            'known_differences' => $knownDifferences,
            'unallocated' => $actuals['unallocated'],
            'agrees' => $agrees && $issues === [],
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * Income and expenses on the sheet whose category posts to capital (class
     * 1) or to an amount owed (class 4), by section and account.
     *
     * Read from the live postings, so a category moved to such an account
     * without re-posting its old entries still shows as a difference. A class 2
     * account under an expenditure line is not covered: that is drift.
     *
     * @return \Illuminate\Support\Collection<int, object{section:string,account:string,amount:string}>
     */
    protected function movementsOutsideResult(?string $from, ?string $to): \Illuminate\Support\Collection
    {
        $rows = collect();

        foreach (['income' => ['incomes', 'credit_account_id'], 'expense' => ['expenses', 'debit_account_id']] as $type => [$table, $side]) {
            $rows = $rows->concat(DB::table('transaction_mappings as tm')
                ->join($table . ' as t', 't.id', '=', 'tm.transaction_id')
                ->join('chart_of_accounts as a', 'a.id', '=', 'tm.' . $side)
                ->leftJoin('default_account_mappings as m', fn ($j) => $j->on('m.category_id', '=', 't.category_id')
                    ->where('m.mapping_type', '=', $type . '_category'))
                ->join('budget_lines as b', 'b.id', '=', DB::raw('COALESCE(t.budget_line_id, m.budget_line_id)'))
                ->where('tm.transaction_type', $type)
                ->where('tm.status', 'active')
                ->whereIn('a.class_number', [1, 4])
                ->when($from, fn ($q) => $q->whereDate('t.date', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('t.date', '<=', $to))
                ->groupBy('b.section', 'a.account_code', 'a.account_name')
                ->selectRaw("b.section, CONCAT(a.account_code, ' ', a.account_name) AS account, SUM(tm.amount) AS amount")
                ->get());
        }

        return $rows;
    }

    /**
     * Fee credit the ledger posted as cash a second time, for fees paid in the
     * window.
     *
     * Read from what is actually posted, not from paid_amount: once the ledger
     * has been corrected (Fees → Credit audit), each posting carries the cash
     * received and this is zero. Worked out from paid_amount instead, it would
     * go on "explaining" a gap that no longer exists and turn the sheet red.
     */
    protected function feeCreditPostedAsCash(?string $from, ?string $to): float
    {
        $posted = DB::table('transaction_mappings as tm')
            ->join('journal_entries as je', 'je.id', '=', 'tm.journal_entry_id')
            ->where('tm.transaction_type', 'fee')
            ->where('tm.status', 'active')
            ->select('tm.transaction_id', 'je.total_debit');

        return round((float) DB::table('fees as f')
            ->joinSub($posted, 'p', 'p.transaction_id', '=', 'f.id')
            ->when($from, fn ($q) => $q->whereDate('f.pay_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('f.pay_date', '<=', $to))
            // Instalments taken through a payment plan post on their own, so a
            // fee's posting carries its cash less those (FeeLedgerPosting).
            ->sum(DB::raw('p.total_debit - ' . \App\Services\FeeLedgerPosting::remainderSql('f'))), 2);
    }

    /**
     * Fee cash the ledger posted in the window, less the fee income it
     * recognised there: billing on accrual, credit used, discounts honoured.
     * The sheet counts the first; the ledger's class 7 holds the second. On a
     * cash basis this is just the student credit timing; on accrual it also
     * carries fees billed in one month and paid in another.
     */
    protected function feeIncomeTiming(?string $from, ?string $to): float
    {
        $window = fn ($q) => $q->where('e.is_posted', 1)->whereNull('e.deleted_at')
            ->when($from, fn ($q) => $q->whereDate('e.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('e.entry_date', '<=', $to));

        $cash = (float) DB::table('journal_entries as e')->tap($window)
            ->whereIn('e.reference_type', ['fee', 'payment_plan_payment', 'fee_receipt'])->sum('e.total_debit')
            - (float) DB::table('journal_entries as e')->tap($window)
            ->whereIn('e.reference_type', ['fee_reversal', 'payment_plan_payment_reversal', 'payment_plan_payments', 'fee_receipt_reversal'])->sum('e.total_debit');

        $types = array_merge(
            ['fee', 'fee_reversal', 'payment_plan_payment', 'payment_plan_payment_reversal', 'payment_plan_payments', 'fee_receipt', 'fee_receipt_reversal'],
            \App\Services\Accounting\FeeAccrual::REFERENCE_TYPES,
            \App\Services\Accounting\StudentCreditLedger::REFERENCE_TYPES
        );
        $income = (float) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->tap($window)
            ->whereIn('e.reference_type', $types)
            ->where('a.account_code', 'like', '7%')
            ->sum(DB::raw('l.credit - l.debit'));

        // Positive when the ledger recognised more fee income than cash came in.
        return round($income - $cash, 2);
    }

    /**
     * Net movement per account in one ledger class, in its normal direction.
     *
     * @return array<int, array{code:string,name:string,amount:float}>
     */
    protected function ledgerAccounts(int $class, string $normal, ?string $from, ?string $to): array
    {
        $signed = $normal === 'credit'
            ? 'SUM(l.credit) - SUM(l.debit)'
            : 'SUM(l.debit) - SUM(l.credit)';

        $rows = DB::table('journal_entry_lines as l')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('a.class_number', $class)
            ->when($from, fn ($q) => $q->whereDate('j.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('j.entry_date', '<=', $to))
            ->groupBy('a.account_code', 'a.account_name')
            ->havingRaw($signed . ' <> 0')
            ->orderBy('a.account_code')
            ->selectRaw('a.account_code, a.account_name, ' . $signed . ' as amount')
            ->get();

        return $rows->map(fn ($r) => [
            'code' => $r->account_code,
            'name' => $r->account_name,
            'amount' => (float) $r->amount,
        ])->all();
    }

    /**
     * Categories that reach the ledger but not the sheet.
     *
     * Only one direction can break. `debit_account_id` and `credit_account_id`
     * are NOT NULL, so the database itself guarantees every category reaches the
     * chart of accounts; `budget_line_id` is nullable, so the sheet is the half
     * that can silently lose a category. That asymmetry is the whole risk.
     *
     * @return array<int, array{type:string,detail:string}>
     */
    protected function unmappedCategories(): array
    {
        return DB::table('default_account_mappings')
            ->whereNull('budget_line_id')
            ->get()
            ->map(fn ($row) => [
                'type' => 'unmapped_category',
                'detail' => sprintf(
                    '%s #%s posts to the ledger but reaches no budget line, so its money is missing from the sheet',
                    $row->mapping_type,
                    $row->category_id
                ),
            ])
            ->all();
    }

    /**
     * Budget lines that no category maps to.
     *
     * Not an error on its own — a line budgeted for but not yet spent against is
     * perfectly normal — so these are reported only where money has already been
     * posted with nowhere on the sheet to land. Lines with a faculty are excluded
     * because tuition reaches them through the enrolment, not a category.
     *
     * @return array<int, array{type:string,detail:string}>
     */
    /**
     * Money attributed to a line that has been taken off the sheet.
     *
     * The quietest way to lose money in this system, and the only one that
     * reports nothing at all.
     *
     * Retiring a line sets status to false. BudgetLine::sheet() renders only
     * active lines, but the transactions pointing at it keep their
     * budget_line_id — so the money is neither on the sheet nor unallocated.
     * Measured on this database: retiring one line took 35,357,704 off the
     * rendered sheet, left the section totals unchanged, and raised not a
     * single flag.
     *
     * Retiring a line is legitimate — a school stops using a category and
     * wants it off next year's form — so this reports rather than forbids. It
     * only has to stop being silent.
     *
     * @param  array<int, float> $lineTotals  from BudgetActualsService
     */
    protected function retiredLinesCarryingMoney(array $lineTotals): array
    {
        $funded = array_keys(array_filter($lineTotals, fn ($amount) => abs((float) $amount) > 0.009));

        if ($funded === []) {
            return [];
        }

        return BudgetLine::whereIn('id', $funded)
            ->where('status', false)
            ->get()
            ->map(fn ($line) => [
                'type' => 'retired_line_with_money',
                'detail' => sprintf(
                    'budget line %s "%s" carries %s FCFA but has been retired, so that money appears on no sheet',
                    $line->code,
                    $line->name,
                    number_format((float) $lineTotals[$line->id], 2)
                ),
            ])
            ->all();
    }

    protected function unreachableLines(): array
    {
        $reached = DB::table('default_account_mappings')
            ->whereNotNull('budget_line_id')
            ->pluck('budget_line_id')
            ->all();

        $orphans = BudgetLine::where('is_header', false)
            ->whereNull('faculty_id')
            ->whereNotIn('id', $reached ?: [0])
            ->whereIn('id', function ($q) {
                // Only lines that money has actually been pinned to by hand.
                $q->select('budget_line_id')->from('expenses')->whereNotNull('budget_line_id');
            })
            ->get();

        return $orphans->map(fn ($l) => [
            'type' => 'unreachable_line',
            'detail' => sprintf('budget line %s "%s" is used by transactions but no category maps to it', $l->code, $l->name),
        ])->all();
    }

    /**
     * The chart account(s) each budget line posts to, keyed by budget line id.
     *
     * Read from the existing bridge rather than a table of its own — there is
     * one mapping in this system and this is a view of it. A line reached by
     * several categories shows the distinct set.
     *
     * @return array<int, array<int, string>>  e.g. [12 => ['606 Carburants et lubrifiants']]
     */
    public function accountsByLine(): array
    {
        $rows = DB::table('default_account_mappings as m')
            ->whereNotNull('m.budget_line_id')
            ->leftJoin('chart_of_accounts as d', 'd.id', '=', 'm.debit_account_id')
            ->leftJoin('chart_of_accounts as c', 'c.id', '=', 'm.credit_account_id')
            ->selectRaw('m.budget_line_id, m.mapping_type, d.account_code as dc, d.account_name as dn, c.account_code as cc, c.account_name as cn')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            // Expenditure is what the debit side names; income what the credit
            // side names. Showing both would list the bank account on every line.
            $isIncome = $row->mapping_type !== 'expense_category';
            $code = $isIncome ? $row->cc : $row->dc;
            $name = $isIncome ? $row->cn : $row->dn;

            if (!$code) {
                continue;
            }

            $label = $code . ' ' . $name;
            $id = (int) $row->budget_line_id;
            if (!isset($map[$id]) || !in_array($label, $map[$id], true)) {
                $map[$id][] = $label;
            }
        }

        return $map;
    }

    /**
     * The categories that reach each budget line, keyed by budget line id.
     *
     * The screen already shows which ACCOUNT a line posts to, which answers
     * "where does this sit in the ledger" but not "what actually feeds this
     * line" — and the second is the question someone looking at an empty line
     * is asking. Read from the same bridge, so the two views cannot disagree.
     *
     * `seeded` distinguishes a mapping that shipped with the system from one
     * somebody here decided on. DefaultBudgetMappingSeeder runs unauthenticated
     * so leaves created_by null, while Mapping Settings and the budget line
     * screen both write Auth::id(). Editing a seeded mapping through Mapping
     * Settings therefore flips it to configured — which is the honest reading:
     * the flag records "still as shipped", not original authorship.
     *
     * @return array<int, array<int, array{type: string, name: string, seeded: bool}>>
     */
    public function categoriesByLine(): array
    {
        $tables = [
            'fee_category' => 'fees_categories',
            'income_category' => 'income_categories',
            'expense_category' => 'expense_categories',
        ];

        $map = [];

        foreach ($tables as $type => $table) {
            $rows = DB::table('default_account_mappings as m')
                ->where('m.mapping_type', $type)
                ->whereNotNull('m.budget_line_id')
                ->join($table . ' as c', 'c.id', '=', 'm.category_id')
                ->selectRaw('m.budget_line_id, c.id as category_id, c.title, m.created_by')
                ->get();

            foreach ($rows as $row) {
                $map[(int) $row->budget_line_id][] = [
                    'type' => $type,
                    'id' => (int) $row->category_id,
                    'name' => $row->title,
                    'seeded' => $row->created_by === null,
                ];
            }
        }

        return $map;
    }

    /**
     * Which budget line each category currently feeds, keyed by
     * "type:category_id".
     *
     * Pointing a category at a new line silently takes its money off whatever
     * line it fed before. Every category in this installation is already
     * mapped, so that is the ordinary case rather than an edge one, and the
     * screen has to be able to name the line it is about to empty.
     *
     * @return array<string, array{line_id: int, code: string, name: string}>
     */
    public function lineByCategory(): array
    {
        $rows = DB::table('default_account_mappings as m')
            ->whereNotNull('m.budget_line_id')
            ->whereNotNull('m.category_id')
            ->join('budget_lines as b', 'b.id', '=', 'm.budget_line_id')
            ->selectRaw('m.mapping_type, m.category_id, b.id as line_id, b.code, b.name')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[$row->mapping_type . ':' . $row->category_id] = [
                'line_id' => (int) $row->line_id,
                'code' => $row->code,
                'name' => $row->name,
            ];
        }

        return $map;
    }
}
