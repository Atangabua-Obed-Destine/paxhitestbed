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
