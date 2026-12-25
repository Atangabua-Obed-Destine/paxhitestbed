<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a month's salaries cost, and what the school had still to pay over in
 * taxes and social insurance.
 *
 * STAFF COST counts the salaries paid for that month: net pay, the taxes and
 * insurance kept back, the employer's share, and any loan repayment kept back.
 * A repayment is money the staff member earned and gave back, so leaving it out
 * made the cost too small. A payroll prepared and not paid is not in the
 * accounts yet, and counts once it is paid.
 *
 * WHAT IS TO BE PAID OVER is the balance of the accounts those taxes are held
 * on, on the day: what was kept back since the start, less what was paid over.
 *
 * Amounts are in cents. Nobody's pay is named.
 */
class PayrollSummaryService
{
    /** Has a salary been paid through the payroll for this month or an earlier one? */
    public function inUseBy(string $period): bool
    {
        return DB::table('payrolls')->where('status', 1)->where('salary_month', '<=', $this->lastDay($period))->exists();
    }

    public function staffCost(string $period): int
    {
        $paid = DB::table('payrolls as p')->where('p.status', 1)->whereBetween('p.salary_month', [$period.'-01', $this->lastDay($period)]);

        $repaid = (clone $paid)->join('payroll_details as d', 'd.payroll_id', '=', 'p.id')
            ->whereNotNull('d.staff_loan_id')->where('d.status', 0)->sum('d.amount');

        return Cents::of($paid->sum('p.total_cost')) + Cents::of($repaid);
    }

    public function toPayOver(string $day): int
    {
        $accounts = DB::table('tax_settings')->whereNotNull('liability_account_id')->distinct()->pluck('liability_account_id')
            ->merge(DB::table('payroll_tax_lines')->whereNotNull('liability_account_id')->distinct()->pluck('liability_account_id'))
            ->merge(DB::table('tax_remittances')->distinct()->pluck('liability_account_id'))
            ->unique();

        $held = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('l.account_id', $accounts)
            ->where('e.is_posted', 1)->whereNull('e.deleted_at')->where('e.entry_date', '<=', $day)
            ->groupBy('l.account_id')
            ->selectRaw('SUM(l.credit) - SUM(l.debit) as held')
            ->get()
            // Paid over too much to one authority does not settle another.
            ->sum(fn ($account) => max(0, Cents::of($account->held)));

        // Paid salaries that never reached the ledger still kept back taxes.
        $unposted = DB::table('payroll_tax_lines as t')->join('payrolls as p', 'p.id', '=', 't.payroll_id')
            ->where('p.status', 1)->where('p.pay_date', '<=', $day)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.reference_type', 'payroll')->whereColumn('e.reference_id', 'p.id')
                ->where('e.is_posted', 1)->where('e.is_reversed', 0)->whereNull('e.deleted_at'))
            ->sum(DB::raw('t.employee_amount + t.employer_amount'));

        return $held + Cents::of($unposted);
    }

    private function lastDay(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();
    }
}
