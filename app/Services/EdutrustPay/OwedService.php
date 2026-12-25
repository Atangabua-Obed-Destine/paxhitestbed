<?php

namespace App\Services\EdutrustPay;

use App\Services\Accounting\FeeAccrual;
use App\Services\Accounting\StudentCreditLedger;
use App\Services\Accounting\SupplierPayables;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the school was owed and what it owed at the end of a day, by age.
 *
 * WHAT STUDENTS OWE IS COUNTED ONCE, FEE BY FEE. It is in two places here: the
 * fees themselves, and account 411 of the ledger since fees are posted there
 * when they are billed. Adding the two, as this report did, doubled it. The
 * fees are the one that is right for every month: they know which bill a
 * payment was for and when it was due, and they go back before the day billing
 * was posted. From the ledger comes only what is not a student's fee: money
 * other customers owe, written on the 41 accounts by hand.
 *
 * againstLedger() compares the two sources, so a difference is known.
 *
 * WHAT IS OWED TO SUPPLIERS is counted bill by bill in the same way, plus what
 * was written on the 40 accounts by hand.
 *
 * AGE is counted from the day a bill was due. Not yet due counts as up to 30
 * days. A payment takes down the bill it pays, or the oldest one when nothing
 * says which, so no band is ever below zero.
 */
class OwedService
{
    /** Entries that are students' fees, already counted fee by fee. */
    private const FEE_ENTRIES = [
        'fee', 'fee_receipt', 'payment_plan_payment', 'fee_billing', 'student_credit_hold', 'student_credit_release',
        'student_credit_refund', 'student_credit_forfeit', 'student_credit_receipt', 'student_credit_discount',
    ];

    /** Entries that are supplier bills, already counted bill by bill. */
    private const SUPPLIER_ENTRIES = ['supplier_bill', 'supplier_payment'];

    public function __construct(private FeePositions $fees, private SupplierPayables $suppliers)
    {
    }

    /** @return array{0_30: int, 31_60: int, 61_90: int, 90_plus: int} cents by age */
    public function receivables(string $day): array
    {
        $open = array_map(fn ($fee) => [$fee->due, $fee->owed], array_filter($this->fees->at($day), fn ($fee) => $fee->owed > 0));

        return $this->byAge(array_merge($open, $this->byHand('41', self::FEE_ENTRIES, 1, $day)), $day);
    }

    /** @return array{0_30: int, 31_60: int, 61_90: int, 90_plus: int} cents by age */
    public function payables(string $day): array
    {
        $open = $this->suppliers->openBills(null, $day)
            ->filter(fn ($bill) => $bill->owed > 0)
            ->map(fn ($bill) => [substr((string) ($bill->due_date ?: $bill->bill_date), 0, 10), Cents::of($bill->owed)])
            ->all();

        return $this->byAge(array_merge($open, $this->byHand('40', self::SUPPLIER_ENTRIES, -1, $day)), $day);
    }

    /**
     * What students owe, fee by fee, against the ledger, so that a difference
     * between the two sources is known.
     *
     * The ledger's accounts for students (411, and 419 for overpayments it
     * holds) carry what they owe less what they have paid too much or too
     * early, so those are taken off before comparing.
     *
     * @return array{owed: int, ahead: int, ledger: int, difference: int}|null
     *     null when this school does not post its billing
     */
    public function againstLedger(string $day): ?array
    {
        $account = FeeAccrual::enabled() ? FeeAccrual::receivableAccountId() : null;

        if (! $account) {
            return null;
        }

        $fees = $this->fees->at($day);
        $owed = array_sum(array_column($fees, 'owed'));
        $ahead = array_sum(array_column($fees, 'overpaid')) + $this->fees->paidAhead($day);
        $accounts = array_filter([$account, app(StudentCreditLedger::class)->liabilityAccountId()]);
        $ledger = Cents::of($this->posted($day)->whereIn('l.account_id', $accounts)->sum(DB::raw('l.debit - l.credit')));

        return ['owed' => $owed, 'ahead' => $ahead, 'ledger' => $ledger, 'difference' => $ledger - ($owed - $ahead)];
    }

    /**
     * What is still open on a family of accounts from entries no bill or fee
     * stands behind, oldest settled first, account by account.
     *
     * @param  int  $way  1 when a debit is a debt owed to the school, -1 when a credit is one it owes
     * @return list<array{0: string, 1: int}> date and cents
     */
    private function byHand(string $family, array $counted, int $way, string $day): array
    {
        $entries = $this->posted($day)
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversed_entry_id')
            ->where('a.account_code', 'like', $family.'%')
            // A reversal is about whatever the entry it reverses was about.
            ->where(fn ($q) => $q->whereRaw('COALESCE(o.reference_type, e.reference_type) IS NULL')
                ->orWhereNotIn(DB::raw('COALESCE(o.reference_type, e.reference_type)'), $counted))
            ->orderBy('e.entry_date')->orderBy('e.id')->orderBy('l.id')
            ->get(['l.account_id', 'e.entry_date', DB::raw('l.debit - l.credit as net')])
            ->groupBy('account_id');

        $open = [];

        foreach ($entries as $lines) {
            $amounts = $lines->map(fn ($line) => [substr((string) $line->entry_date, 0, 10), $way * Cents::of($line->net)]);
            $settled = -$amounts->sum(fn (array $a) => min(0, $a[1]));

            foreach ($amounts->filter(fn (array $a) => $a[1] > 0) as [$date, $cents]) {
                $paid = min($settled, $cents);
                $settled -= $paid;

                if ($cents > $paid) {
                    $open[] = [$date, $cents - $paid];
                }
            }
        }

        return $open;
    }

    private function posted(string $day)
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.is_posted', 1)
            ->whereNull('e.deleted_at')
            ->where('e.entry_date', '<=', $day);
    }

    private function byAge(array $open, string $day): array
    {
        $bands = ['0_30' => 0, '31_60' => 0, '61_90' => 0, '90_plus' => 0];
        $end = Carbon::parse($day);

        foreach ($open as [$due, $cents]) {
            $days = $due >= $day ? 0 : (int) abs($end->diffInDays(Carbon::parse($due)));

            $bands[match (true) {
                $days <= 30 => '0_30',
                $days <= 60 => '31_60',
                $days <= 90 => '61_90',
                default => '90_plus',
            }] += $cents;
        }

        return $bands;
    }
}
