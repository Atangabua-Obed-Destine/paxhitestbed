<?php

namespace App\Services\EdutrustPay;

use App\Models\Fee;
use Illuminate\Support\Facades\DB;

/**
 * How the cash of a fee came in: how much, on which day, and how it was paid.
 *
 * A fee row only knows the day and the way of its LAST payment. Its receipts
 * know their own, so each approved receipt counts on its own day with its own
 * way of paying, and so does each instalment of a payment plan.
 *
 * What no receipt accounts for counts on the day of the last payment, as in the
 * ledger. It is taken as paid the way the fee says only when it can be that last
 * payment: when a receipt already stands for the last payment, how the rest was
 * paid is known to nobody, and that is what is said.
 *
 * Receipts that claim more than the fee received cannot all be right. Then only
 * those before the last payment are used, if even they fit: the ledger's own
 * rule (FeeLedgerPosting).
 *
 * The amounts of a fee add up to exactly Fee::cashReceivedSql(). In cents.
 */
class FeeCash
{
    /**
     * @param  array<int>|null  $feeIds  every fee when null
     * @return array<int, list<array{day: string, cents: int, method: ?string, by: string}>> by fee;
     *     `by` is 'receipt', 'plan', or 'rest' for what neither accounts for
     */
    public function of(?array $feeIds = null): array
    {
        if ($feeIds === []) {
            return [];
        }

        $day = fn ($date) => $date === null ? null : substr((string) $date, 0, 10);
        $some = fn ($query, string $column) => $feeIds === null ? $query : $query->whereIn($column, $feeIds);

        $receipts = $some(DB::table('payment_receipts')->where('verification_status', 'approved')->where('amount', '>', 0), 'fee_id')
            ->orderBy('payment_date')->orderBy('id')
            ->get(['fee_id', 'payment_date', 'amount', 'payment_method'])->groupBy('fee_id');

        $instalments = $some(DB::table('payment_plan_payments as pay')
            ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
            ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->where('pay.status', '!=', 'reversed'), 'p.fee_id')
            ->orderBy('pay.id')
            ->get(['p.fee_id', 'pay.payment_date', 'pay.amount', 'pay.payment_method'])->groupBy('fee_id');

        $fees = $some(DB::table('fees as f'), 'f.id')->orderBy('f.id')
            ->get(['f.id', 'f.assign_date', 'f.pay_date', 'f.payment_method', DB::raw(Fee::cashReceivedSql('f').' as cash')]);

        $all = [];

        foreach ($fees as $fee) {
            $last = $day($fee->pay_date) ?? $day($fee->assign_date);
            $way = CashBook::feeMethod($fee->payment_method);
            $rest = Cents::of($fee->cash);
            $money = [];

            foreach ($instalments[$fee->id] ?? [] as $paid) {
                $money[] = ['day' => $day($paid->payment_date), 'cents' => Cents::of($paid->amount), 'method' => CashBook::planMethod($paid->payment_method), 'by' => 'plan'];
            }

            $rest -= array_sum(array_column($money, 'cents'));

            $given = collect($receipts[$fee->id] ?? [])->map(fn ($receipt) => ['day' => $day($receipt->payment_date), 'cents' => Cents::of($receipt->amount),
                'method' => CashBook::feeMethod($receipt->payment_method), 'by' => 'receipt']);
            $used = $given->sum('cents') <= $rest ? $given : $given->filter(fn (array $receipt) => $receipt['day'] < $last);

            if ($used->sum('cents') > $rest) {
                $used = collect();
            }

            $money = array_merge($money, $used->values()->all());
            $rest -= $used->sum('cents');

            if ($rest !== 0) {
                $accounted = array_filter($money, fn (array $paid) => $paid['day'] >= $last) !== [];
                $doubtful = $used->count() < $given->count() && $given->contains(fn (array $receipt) => $receipt['method'] !== $way);

                $money[] = ['day' => $last, 'cents' => $rest, 'method' => $accounted || $doubtful ? null : $way, 'by' => 'rest'];
            }

            $all[$fee->id] = $money;
        }

        return $all;
    }

    /**
     * Payments taken back in a later month, once their own was closed: they
     * counted until that day, as in the ledger, and as money given back does. One
     * taken back while its month was open was never there; nor is it here.
     *
     * @return array<int, list<array{day: string, cents: int, method: ?string}>> by fee; what came in, and the same going out
     */
    public function takenBack(): array
    {
        $day = fn ($date) => substr((string) $date, 0, 10);
        $back = [];
        $add = function (int $fee, $on, $off, $amount, ?string $method) use (&$back, $day) {
            $back[$fee][] = ['day' => $day($on), 'cents' => Cents::of($amount), 'method' => $method];
            $back[$fee][] = ['day' => $day($off), 'cents' => -Cents::of($amount), 'method' => $method];
        };

        // The ledger takes back whatever entry the receipt was in, the day the receipt is.
        $reversals = fn () => DB::table('journal_entries as back')->join('journal_entries as entry', 'entry.id', '=', 'back.reversed_entry_id')
            ->where('back.is_posted', 1)->whereNull('back.deleted_at')
            ->whereRaw("DATE_FORMAT(back.entry_date, '%Y-%m') > DATE_FORMAT(entry.entry_date, '%Y-%m')");

        $receipts = DB::table('payment_receipts as r')->where('r.verification_status', 'reversed')->where('r.amount', '>', 0)
            ->whereRaw("DATE_FORMAT(r.updated_at, '%Y-%m') > DATE_FORMAT(r.payment_date, '%Y-%m')")
            ->whereExists(fn ($q) => $q->selectRaw('1')->fromSub($reversals()
                ->leftJoin('fee_cash_parts as part', fn ($join) => $join->on('part.id', '=', 'entry.reference_id')->where('entry.reference_type', 'fee_receipt'))
                ->whereIn('entry.reference_type', ['fee', 'fee_receipt'])
                ->selectRaw("back.entry_date, CASE WHEN entry.reference_type = 'fee' THEN entry.reference_id ELSE part.fee_id END as fee_id"), 'b')
                ->whereColumn('b.fee_id', 'r.fee_id')->whereRaw('b.entry_date = DATE(r.updated_at)'))
            ->orderBy('r.id')->get(['r.fee_id', 'r.payment_date', 'r.updated_at', 'r.amount', 'r.payment_method']);

        foreach ($receipts as $receipt) {
            $add($receipt->fee_id, $receipt->payment_date, $receipt->updated_at, $receipt->amount, CashBook::feeMethod($receipt->payment_method));
        }

        $instalments = $reversals()->join('payment_plan_payments as pay', 'pay.id', '=', 'entry.reference_id')
            ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->where('entry.reference_type', 'payment_plan_payment')->where('pay.status', 'reversed')
            ->orderBy('pay.id')->get(['p.fee_id', 'pay.payment_date', 'back.entry_date', 'pay.amount', 'pay.payment_method']);

        foreach ($instalments as $paid) {
            $add($paid->fee_id, $paid->payment_date, $paid->entry_date, $paid->amount, CashBook::planMethod($paid->payment_method));
        }

        return $back;
    }

    /**
     * An amount by how it was paid, given the payments that stand behind it:
     * one part for each way and day. When the payments come to more than the
     * amount, it is one of them if exactly one way comes to it; otherwise how it
     * was paid is said only if all were paid the same way.
     *
     * @param  array<array{day: string, cents: int, method: ?string}>  $money
     * @return list<array{cents: int, method: ?string, day: ?string}> adding up to exactly the amount
     */
    public static function split(int $cents, array $money): array
    {
        $ways = [];
        $parts = [];

        foreach ($money as $paid) {
            $way = (string) $paid['method'];
            $ways[$way] = ($ways[$way] ?? 0) + $paid['cents'];
            $parts[$way.'|'.$paid['day']] ??= ['cents' => 0, 'method' => $paid['method'], 'day' => $paid['day']];
            $parts[$way.'|'.$paid['day']]['cents'] += $paid['cents'];
        }

        $rest = $cents - array_sum($ways);

        if ($rest < 0) {
            $same = count($ways) === 1 ? array_keys($ways) : array_keys($ways, $cents, true);

            return [['cents' => $cents, 'method' => count($same) === 1 && $same[0] !== '' ? $same[0] : null, 'day' => null]];
        }

        return array_merge(array_values($parts), $rest > 0 ? [['cents' => $rest, 'method' => null, 'day' => null]] : []);
    }
}
