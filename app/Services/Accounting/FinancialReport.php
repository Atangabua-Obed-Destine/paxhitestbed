<?php

namespace App\Services\Accounting;

use App\Models\FiscalYear;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The full financial report: income statement, balance sheet, cash flow and
 * trial balance with the detail behind them, in one document a bank or a
 * board can be handed.
 *
 * Everything is read from the posted ledger, the detail included, so every
 * table adds up to the statement it explains. What the books do not hold
 * (fees still owed on a cash basis, salaries prepared and not paid, balances
 * from before the system) is said in the notes rather than left out.
 */
class FinancialReport
{
    public function __construct(
        protected FinancialStatements $statements,
        protected CashFlowService $cashFlow,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(FiscalYear $year, ?string $to = null): array
    {
        $from = Carbon::parse($year->start_date)->toDateString();
        $yearEnd = Carbon::parse($year->end_date)->toDateString();
        // Never past the year, and never past today: a date to come has
        // nothing in the books, and would read as a finished year.
        $to = min(max($to ? Carbon::parse($to)->toDateString() : $yearEnd, $from), $yearEnd, now()->toDateString());
        $to = max($to, $from);

        $previous = FiscalYear::whereDate('end_date', '<', $from)->orderByDesc('end_date')->first();
        $prevFrom = $previous ? Carbon::parse($previous->start_date)->toDateString() : null;
        $prevTo = $previous ? Carbon::parse($previous->end_date)->toDateString() : null;

        $income = $this->result($from, $to);
        $incomeBefore = $previous ? $this->result($prevFrom, $prevTo) : null;
        $sheet = $this->statements->balanceSheet($to);
        $cash = $this->cashFlow->generateCashFlowStatement($year->id, $from, $to);

        return [
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'interim' => $to < $yearEnd,
            'previous' => $previous,
            'prevFrom' => $prevFrom,
            'prevTo' => $prevTo,
            'income' => $income,
            'incomeBefore' => $incomeBefore,
            'incomeLines' => $this->sideBySide($income, $incomeBefore),
            'sheet' => $sheet,
            'sheetBefore' => $previous ? $this->statements->balanceSheet($prevTo) : null,
            'cash' => $cash,
            'months' => $this->months($from, $to),
            'sources' => $this->sources($from, $to),
            'assets' => $this->assets($to),
            'trial' => $this->trial($from, $to),
            'notes' => $this->notes($from, $to, $yearEnd, $sheet, $prevTo, $cash['opening_entries_cash']),
        ];
    }

    /** Posted lines, the year-end closing left out: it empties 6, 7 and 8. */
    protected function lines(?string $from, string $to)
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereNull('e.deleted_at')
            ->where('e.is_posted', 1)
            ->where('e.journal_type', '!=', 'closing')
            ->when($from, fn ($q) => $q->whereDate('e.entry_date', '>=', $from))
            ->whereDate('e.entry_date', '<=', $to);
    }

    /** Income, expenses and other results of a period, account by account. */
    protected function result(string $from, string $to): array
    {
        $rows = $this->lines($from, $to)
            ->whereIn(DB::raw('LEFT(a.account_code, 1)'), ['6', '7', '8'])
            ->groupBy('a.account_code', 'a.account_name')
            ->orderBy('a.account_code')
            ->selectRaw('a.account_code AS code, a.account_name AS name, SUM(l.credit - l.debit) AS net')
            ->get()
            ->map(fn ($r) => (object) ['code' => (string) $r->code, 'name' => $r->name, 'net' => round((float) $r->net, 2)])
            ->filter(fn ($r) => abs($r->net) > 0.004);

        $class = fn (string $c, int $sign) => $rows->filter(fn ($r) => $r->code[0] === $c)
            ->map(fn ($r) => (object) ['code' => $r->code, 'name' => $r->name, 'amount' => $r->net * $sign])->values();
        $revenue = $class('7', 1);
        $expenses = $class('6', -1);
        $other = $class('8', 1);

        return [
            'revenue' => $revenue, 'expenses' => $expenses, 'other' => $other,
            'totalRevenue' => round($revenue->sum('amount'), 2),
            'totalExpenses' => round($expenses->sum('amount'), 2),
            'totalOther' => round($other->sum('amount'), 2),
            'net' => round($rows->sum('net'), 2),
        ];
    }

    /** Each account once, with this period and the year before next to it. */
    protected function sideBySide(array $now, ?array $before): array
    {
        $out = [];
        foreach (['revenue', 'expenses', 'other'] as $part) {
            $a = $now[$part]->keyBy('code');
            $b = $before ? $before[$part]->keyBy('code') : collect();
            $out[$part] = $a->keys()->merge($b->keys())->unique()->sort(SORT_STRING)->map(fn ($code) => (object) [
                'code' => $code,
                'name' => ($a[$code] ?? $b[$code])->name,
                'now' => $a[$code]->amount ?? 0.0,
                'before' => $b[$code]->amount ?? 0.0,
            ])->values();
        }

        return $out;
    }

    /** Income and expenses month by month, the empty months included. */
    protected function months(string $from, string $to): array
    {
        $rows = $this->lines($from, $to)
            ->whereIn(DB::raw('LEFT(a.account_code, 1)'), ['6', '7'])
            ->selectRaw("DATE_FORMAT(e.entry_date, '%Y-%m') AS m,
                SUM(CASE WHEN LEFT(a.account_code, 1) = '7' THEN l.credit - l.debit ELSE 0 END) AS income,
                SUM(CASE WHEN LEFT(a.account_code, 1) = '6' THEN l.debit - l.credit ELSE 0 END) AS expenses")
            ->groupBy('m')->get()->keyBy('m');

        $out = [];
        for ($c = Carbon::parse($from)->startOfMonth(); $c->toDateString() <= $to; $c->addMonth()) {
            $r = $rows[$c->format('Y-m')] ?? null;
            $out[] = (object) [
                'label' => $c->translatedFormat('F Y'),
                'income' => round((float) ($r->income ?? 0), 2),
                'expenses' => round((float) ($r->expenses ?? 0), 2),
            ];
        }

        return $out;
    }

    /**
     * What each account is made of, in the words the entries were recorded
     * under: the income and expense categories, and for the rest what made
     * the entry (fees, payroll).
     */
    protected function sources(string $from, string $to): Collection
    {
        $base = "TRIM(TRAILING '_reversal' FROM COALESCE(e.reference_type, ''))";

        return $this->lines($from, $to)
            ->whereIn(DB::raw('LEFT(a.account_code, 1)'), ['6', '7'])
            ->leftJoin('expenses as x', fn ($j) => $j->on('x.id', '=', 'e.reference_id')->whereRaw("$base = 'expense'"))
            ->leftJoin('expense_categories as xc', 'xc.id', '=', 'x.category_id')
            ->leftJoin('incomes as i', fn ($j) => $j->on('i.id', '=', 'e.reference_id')->whereRaw("$base = 'income'"))
            ->leftJoin('income_categories as ic', 'ic.id', '=', 'i.category_id')
            ->selectRaw("a.account_code AS code, a.account_name AS name, $base AS kind,
                COALESCE(xc.title, ic.title) AS category, SUM(l.credit - l.debit) AS net")
            ->groupBy('code', 'name', 'kind', 'category')
            ->get()
            ->map(function ($r) {
                $r->label = $r->category ?: match (true) {
                    str_starts_with($r->kind, 'fee'), str_starts_with($r->kind, 'payment'), str_starts_with($r->kind, 'student') => __('Student fees'),
                    str_starts_with($r->kind, 'payroll') => __('Payroll'),
                    str_starts_with($r->kind, 'depreciation') => __('Depreciation'),
                    default => __('Other entries'),
                };

                return $r;
            })
            ->groupBy(fn ($r) => $r->code . '|' . $r->label)
            ->map(fn ($g) => (object) [
                'code' => (string) $g[0]->code, 'name' => $g[0]->name, 'label' => $g[0]->label,
                'amount' => round($g->sum('net') * (((string) $g[0]->code)[0] === '7' ? 1 : -1), 2),
            ])
            ->filter(fn ($r) => abs($r->amount) > 0.004)
            ->sort(fn ($a, $b) => strcmp($a->code, $b->code) ?: $b->amount <=> $a->amount)
            ->values();
    }

    /** Every purchase kept as an asset, cancelled ones left out. */
    protected function assets(string $to): Collection
    {
        $base = "TRIM(TRAILING '_reversal' FROM COALESCE(e.reference_type, ''))";

        return $this->lines(null, $to)
            ->whereRaw("LEFT(a.account_code, 1) = '2' AND LEFT(a.account_code, 2) NOT IN ('28', '29')")
            ->orderBy('e.id')
            ->selectRaw("e.id, e.entry_date, e.description, e.reference_id, $base AS kind, e.reversed_entry_id,
                a.account_code AS code, a.account_name AS name, l.debit - l.credit AS net")
            ->get()
            ->groupBy(fn ($r) => $r->reference_id ? $r->kind . '#' . $r->reference_id : 'e' . ($r->reversed_entry_id ?: $r->id))
            ->map(fn ($g) => (object) [
                'date' => Carbon::parse($g->last()->entry_date)->toDateString(),
                'what' => $this->assetName($g->last(), $g->first()),
                'amount' => round($g->sum('net'), 2),
            ])
            ->filter(fn ($r) => abs($r->amount) > 0.004)
            ->sortBy('date')
            ->values();
    }

    protected function assetName(object $last, object $first): string
    {
        if ($first->kind === 'expense' && $first->reference_id) {
            $x = DB::table('expenses as x')->leftJoin('expense_categories as c', 'c.id', '=', 'x.category_id')
                ->where('x.id', $first->reference_id)->first(['x.title', 'c.title as category']);
            if ($x) {
                return trim($x->category . ' - ' . $x->title, ' -');
            }
        }

        return (string) $last->description;
    }

    protected function trial(string $from, string $to): Collection
    {
        return $this->statements->accounts($from, $to)
            ->filter(fn ($a) => abs($a->opening) > 0.004 || $a->debit > 0.004 || $a->credit > 0.004)
            ->values();
    }

    /**
     * What a reader has to know to read the figures rightly.
     *
     * @return array<int, array{title: string, text: string}>
     */
    protected function notes(string $from, string $to, string $yearEnd, array $sheet, ?string $prevTo, float $openingCash = 0.0): array
    {
        $d = fn ($date) => Carbon::parse($date)->format('d/m/Y');
        $fcfa = fn ($v) => format_amount($v) . ' FCFA';
        $notes = [];

        $notes[] = ['title' => __('Basis'), 'text' => __('These statements are drawn from the entries posted in the school\'s accounting system. Amounts are in CFA francs (FCFA). They have not been audited.')];

        if ($to < $yearEnd) {
            $notes[] = ['title' => __('Interim figures'), 'text' => __('The year runs to :end. These figures stop at :to and are not those of a full year.', ['end' => $d($yearEnd), 'to' => $d($to)])];
        }

        $owed = DB::table('fees')->whereNotIn('status', [1, 3])
            ->selectRaw('SUM(GREATEST(fee_amount - COALESCE(discount_amount, 0) + COALESCE(fine_amount, 0) - COALESCE(paid_amount, 0), 0)) AS total,
                SUM(CASE WHEN due_date <= ? THEN GREATEST(fee_amount - COALESCE(discount_amount, 0) + COALESCE(fine_amount, 0) - COALESCE(paid_amount, 0), 0) ELSE 0 END) AS due', [now()->toDateString()])
            ->first();
        $total = (float) ($owed->total ?? 0);
        $today = now()->format('d/m/Y');
        if (FeeAccrual::enabled()) {
            $notes[] = ['title' => __('Student fees'), 'text' => __('Fees are counted as income when they are charged to the student, not when they are paid. On :today students still owed :total, of which :due was due.', ['today' => $today, 'total' => $fcfa($total), 'due' => $fcfa($owed->due ?? 0)])];
        } else {
            $notes[] = ['title' => __('Student fees'), 'text' => __('Fees are counted as income when they are paid. On :today students still owed :total, of which :due was due. That money is not in these statements.', ['today' => $today, 'total' => $fcfa($total), 'due' => $fcfa($owed->due ?? 0)])];
        }

        $unpaid = DB::table('payrolls')->where('status', 0)->selectRaw('COUNT(*) AS n, SUM(gross_salary) AS gross')->first();
        if ($unpaid && $unpaid->n > 0) {
            $notes[] = ['title' => __('Salaries not yet paid'), 'text' => __(':n salaries are prepared in the system and not marked paid, :gross before deductions. They are not in these statements.', ['n' => $unpaid->n, 'gross' => $fcfa($unpaid->gross)])];
        }

        $assets = (float) $sheet['fixedAssets']->sum('balance');
        $hasDepreciation = $sheet['fixedAssets']->contains(fn ($a) => str_starts_with((string) $a->account_code, '28'));
        if ($assets > 0 && !$hasDepreciation) {
            $notes[] = ['title' => __('Fixed assets'), 'text' => __('Equipment and other assets are shown at what they cost. No depreciation has been charged.')];
        }

        $hasOpening = DB::table('chart_of_accounts')->where('opening_balance', '!=', 0)->exists()
            || DB::table('journal_entries')->where('journal_type', 'opening')->where('is_posted', 1)->whereNull('deleted_at')
                ->whereDate('entry_date', '<=', $to)->exists();
        $owns = fn (string $code) => $sheet['fixedAssets']->contains(fn ($a) => str_starts_with((string) $a->account_code, $code));
        $missing = array_keys(array_filter([
            __('capital') => $sheet['equity']->isEmpty(),
            __('land') => !$owns('22'),
            __('buildings') => !$owns('23'),
            __('vehicles') => !$owns('245'),
            __('loans') => $sheet['financialDebts']->isEmpty(),
        ]));
        // One opening entry (a bank balance, say) does not mean all were made,
        // so what is missing is still named.
        if ($missing) {
            $notes[] = ['title' => __('Not in these statements'), 'text' => $hasOpening
                ? __('The balance sheet has no figure for: :list. If the school has any of these, they are not shown here.', ['list' => implode(', ', $missing)])
                : __('No balances from before the system was started have been entered. The balance sheet has no figure for: :list. If the school has any of these, they are not shown here.', ['list' => implode(', ', $missing)])];
        }
        if (abs($openingCash) >= 0.01) {
            $notes[] = ['title' => __('Opening balances'), 'text' => __('Cash at the start includes :amount the school already held, entered as opening balances during this period.', ['amount' => $fcfa($openingCash)])];
        }

        // Income categories may post to an amount owed: fees collected for
        // another university. That cash is not the school's to spend.
        $forOthers = DB::table('default_account_mappings')->where('mapping_type', 'income_category')->pluck('credit_account_id');
        $held = $sheet['payables']->filter(fn ($a) => $forOthers->contains($a->id) && $a->balance > 0.004);
        if ($held->isNotEmpty()) {
            $notes[] = ['title' => __('Money held for others'), 'text' => __('Cash includes :amount collected for others and not yet sent on (:accounts). It is shown as an amount owed. It is not counted as income of the school.', ['amount' => $fcfa($held->sum('balance')), 'accounts' => $held->map(fn ($a) => $a->account_code . ' ' . $a->account_name)->implode(', ')])];
        }

        $banks = $sheet['cashAndBanks']->concat($sheet['treasuryLiabilities']);
        if ($banks->count() === 1) {
            $notes[] = ['title' => __('Cash and banks'), 'text' => __('All money received and paid is recorded in one account, :account. It covers cash in hand, the bank and mobile money together.', ['account' => $banks->first()->account_code . ' ' . $banks->first()->account_name])];
        }

        // Cash cannot go below zero: money was spent whose origin is not in
        // the books. Better said here than found by the reader.
        foreach (array_filter([$prevTo, $to]) as $date) {
            $below = $this->statements->accounts(null, $date)
                ->filter(fn ($a) => str_starts_with((string) $a->account_code, '57') && $a->closing < -0.004);
            if ($below->isNotEmpty()) {
                $notes[] = ['title' => __('Cash below zero'), 'text' => __('On :date the books show :amount more paid out of cash than was recorded coming in. The money that paid for it has not been entered.', ['date' => $d($date), 'amount' => $fcfa(-$below->sum('closing'))])];
            }
        }

        return $notes;
    }
}
