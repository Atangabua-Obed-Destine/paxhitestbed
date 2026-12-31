<?php

namespace App\Services\EdutrustPay;

use App\Models\Fee;
use Carbon\Carbon;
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
 *
 * CLOSED MONTHS stay as they were closed. A payment typed with a day in a month
 * already closed is in the ledger the day it was typed, and one cancelled then
 * leaves it the day it was cancelled. `booked` is that day, and takenBack() the
 * payments cancelled so: one that was cancelled and typed again, on whatever
 * day or fee, is then never counted twice.
 */
class FeeCash
{
    /** Receipts the system writes for money already on a fee: they were not typed when they were made. */
    private const NOT_TYPED = ['Payment recorded before receipts were kept', 'Recorded on fee #%'];

    /** A payment typed on the same fee no later than this after a cancellation replaces the one cancelled. */
    private const TYPED_AGAIN_DAYS = 7;

    /** @var list<object{from: string, to: string, at: ?string}>|null months and years closed, and since when */
    private ?array $closed = null;

    /** @var array<int, list<array{day: string, made: string}>>|null */
    private ?array $entries = null;

    /**
     * @param  array<int>|null  $feeIds  every fee when null
     * @return array<int, list<array{day: string, booked: string, cents: int, method: ?string, by: string}>> by fee;
     *     `day` is the payment's own, `booked` the day it counts from; `by` is 'receipt', 'plan', or 'rest' for what neither accounts for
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
            ->get(['fee_id', 'payment_date', 'amount', 'payment_method', self::typed()])->groupBy('fee_id');

        $instalments = $some(DB::table('payment_plan_payments as pay')
            ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
            ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->where('pay.status', '!=', 'reversed'), 'p.fee_id')
            ->orderBy('pay.id')
            ->get(['p.fee_id', 'pay.payment_date', 'pay.amount', 'pay.payment_method', 'pay.created_at as typed'])->groupBy('fee_id');

        $fees = $some(DB::table('fees as f'), 'f.id')->orderBy('f.id')
            ->get(['f.id', 'f.assign_date', 'f.pay_date', 'f.payment_method', DB::raw(Fee::cashReceivedSql('f').' as cash')]);

        $all = [];

        foreach ($fees as $fee) {
            $last = $day($fee->pay_date) ?? $day($fee->assign_date);
            $way = CashBook::feeMethod($fee->payment_method);
            $rest = Cents::of($fee->cash);
            $money = [];

            foreach ($instalments[$fee->id] ?? [] as $paid) {
                $money[] = ['day' => $day($paid->payment_date), 'booked' => $this->booked($paid), 'cents' => Cents::of($paid->amount),
                    'method' => CashBook::planMethod($paid->payment_method), 'by' => 'plan'];
            }

            $rest -= array_sum(array_column($money, 'cents'));

            $given = collect($receipts[$fee->id] ?? [])->map(fn ($receipt) => ['day' => $day($receipt->payment_date), 'booked' => $this->booked($receipt),
                'cents' => Cents::of($receipt->amount), 'method' => CashBook::feeMethod($receipt->payment_method), 'by' => 'receipt']);
            $used = $given->sum('cents') <= $rest ? $given : $given->filter(fn (array $receipt) => $receipt['day'] < $last);

            if ($used->sum('cents') > $rest) {
                $used = collect();
            }

            $money = array_merge($money, $used->values()->all());
            $rest -= $used->sum('cents');

            if ($rest !== 0) {
                $accounted = array_filter($money, fn (array $paid) => $paid['day'] >= $last) !== [];
                $doubtful = $used->count() < $given->count() && $given->contains(fn (array $receipt) => $receipt['method'] !== $way);
                // The receipts of that day it stands for, if they were left out.
                $booked = $given->diffKeys($used)->where('day', $last)->max('booked') ?? $last;

                $money[] = ['day' => $last, 'booked' => $booked, 'cents' => $rest, 'method' => $accounted || $doubtful ? null : $way, 'by' => 'rest'];
            }

            $all[$fee->id] = $money;
        }

        return $all;
    }

    /**
     * Payments taken back in a later month, once their own was closed: they
     * counted until the day they left the ledger, as money given back does. One
     * taken back while its month was open was never there; nor is it here. An
     * entry of an earlier month than the payment's, or one that was gone before the
     * payment was typed, held other money: moving that says nothing about this one.
     *
     * Where the ledger has a payment twice, because it was typed again with a day
     * in a month still open, the first one counts only until that day. Nothing says
     * that a payment was typed again: one typed on the same fee within
     * TYPED_AGAIN_DAYS after the cancellation is taken for it, unless it was never
     * there itself.
     *
     * @return array<int, list<array{booked: string, cents: int, method: ?string}>> by fee; what came in, and the same going out
     */
    public function takenBack(): array
    {
        $month = fn (string $day) => substr($day, 0, 7);
        $back = [];

        // Entries that left the ledger in a later month than their own: a closed month keeps them.
        $left = DB::table('journal_entries as back')->join('journal_entries as entry', 'entry.id', '=', 'back.reversed_entry_id')
            ->leftJoin('fee_cash_parts as part', fn ($join) => $join->on('part.id', '=', 'entry.reference_id')->where('entry.reference_type', 'fee_receipt'))
            ->where('back.is_posted', 1)->whereNull('back.deleted_at')->whereIn('entry.reference_type', ['fee', 'fee_receipt', 'payment_plan_payment'])
            ->whereRaw("DATE_FORMAT(back.entry_date, '%Y-%m') > DATE_FORMAT(entry.entry_date, '%Y-%m')")
            ->orderBy('back.entry_date')->orderBy('back.id')
            ->get(['back.entry_date as off', 'entry.entry_date as from', 'entry.reference_type as type', 'entry.reference_id as id', 'part.fee_id', 'part.entry_date as day'])
            ->groupBy(fn ($entry) => $entry->type === 'payment_plan_payment' ? 'plan:'.$entry->id : 'fee:'.($entry->fee_id ?? $entry->id));

        if ($left->isEmpty()) {
            return [];
        }

        $payments = DB::table('payment_receipts')->whereIn('verification_status', ['approved', 'reversed'])->where('amount', '>', 0)->orderBy('id')
            ->get(['id', 'fee_id', 'payment_date', 'amount', 'payment_method', self::typed(), DB::raw("'receipt' as kind"),
                DB::raw("CASE WHEN verification_status = 'reversed' THEN updated_at END as cancelled")])
            ->concat(DB::table('payment_plan_payments as pay')->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
                ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')->orderBy('pay.id')
                ->get(['pay.id', 'p.fee_id', 'pay.payment_date', 'pay.amount', 'pay.payment_method', 'pay.created_at as typed', DB::raw("'plan' as kind"),
                    DB::raw("CASE WHEN pay.status = 'reversed' THEN COALESCE(pay.reversed_at, pay.updated_at) END as cancelled")]))
            ->groupBy('fee_id');

        // A payment moved to another fee of the student takes its receipts along, the
        // cancelled ones too. Their entries stay on the fee it left, which is cancelled.
        $leftFees = DB::table('fees as was')->join('student_enrolls as e', 'e.id', '=', 'was.student_enroll_id')->join('student_enrolls as same', 'same.student_id', '=', 'e.student_id')
            ->join('fees as fee', 'fee.student_enroll_id', '=', 'same.id')->where('was.status', '3')->whereColumn('fee.id', '!=', 'was.id')
            ->whereIn('was.id', $left->keys()->map(fn ($key) => (int) substr($key, 4))->all())->whereIn('fee.id', $payments->keys()->all())
            ->get(['was.id', 'fee.id as now'])->groupBy('now');

        foreach ($payments as $fee => $all) {
            $cancelled = $all->whereNotNull('cancelled');

            foreach ($cancelled as $paid) {
                $on = $this->booked($paid);
                $elsewhere = $paid->kind === 'plan' ? collect() : collect($leftFees[$fee] ?? [])->flatMap(fn ($was) => $left['fee:'.$was->id] ?? [])
                    ->filter(fn ($entry) => $entry->off === substr($paid->cancelled, 0, 10) && $month($entry->from) === $month($on));
                $paid->off = ($left[$paid->kind === 'plan' ? 'plan:'.$paid->id : 'fee:'.$fee] ?? collect())->concat($elsewhere)
                    ->filter(fn ($entry) => $month($entry->from) >= $month($on) && $month($entry->off) > $month($on)
                        && $entry->off >= substr((string) $paid->typed, 0, 10) && $entry->off <= substr($paid->cancelled, 0, 10)
                        && ($entry->day === null || $entry->day === substr($paid->payment_date, 0, 10)))
                    ->max('off');
            }

            foreach ($cancelled->whereNotNull('off') as $paid) {
                $on = $this->booked($paid);
                $until = Carbon::parse($paid->cancelled)->addDays(self::TYPED_AGAIN_DAYS)->toDateTimeString();
                $again = $all->filter(fn ($other) => $other->typed !== null && $other->typed >= $paid->cancelled && $other->typed <= $until
                    && ($other->cancelled === null || $other->off !== null))->map(fn ($other) => $this->booked($other))->min();
                $off = min($paid->off, $again ?? $paid->off);
                $method = $paid->kind === 'plan' ? CashBook::planMethod($paid->payment_method) : CashBook::feeMethod($paid->payment_method);

                if ($off > $on) {
                    $back[$fee][] = ['booked' => $on, 'cents' => Cents::of($paid->amount), 'method' => $method];
                    $back[$fee][] = ['booked' => $off, 'cents' => -Cents::of($paid->amount), 'method' => $method];
                }
            }
        }

        return $back;
    }

    /** The moment a receipt was typed or approved; null for one the system wrote for money it already had. */
    public static function typed()
    {
        [$before, $moved] = self::NOT_TYPED;

        return DB::raw("CASE WHEN student_note = '$before' OR student_note LIKE '$moved' THEN NULL ELSE COALESCE(verified_at, created_at) END as typed");
    }

    /**
     * The day a payment counts from: its own, unless its month was closed when it
     * was typed. The ledger then has it the day it was typed, which shows in the
     * entry made at that moment, and does so even if the month is opened again.
     * Without one, the months closed say it, if the ledger has the fee at all.
     *
     * @param  object{fee_id: int, payment_date: string, typed: ?string}  $payment
     */
    private function booked(object $payment): string
    {
        $day = substr((string) $payment->payment_date, 0, 10);
        $typed = substr((string) $payment->typed, 0, 10);

        if (substr($typed, 0, 7) <= substr($day, 0, 7)) {
            return $day;
        }

        $entries = $this->entries()[$payment->fee_id] ?? [];
        $then = array_filter($entries, fn (array $entry) => abs(strtotime($entry['made']) - strtotime($payment->typed)) <= 5);

        $late = $then !== []
            ? array_filter($then, fn (array $entry) => substr($entry['day'], 0, 7) === substr($day, 0, 7)) === []
            : max(array_merge([''], array_column($entries, 'day'))) >= $typed && $this->closedBefore($day, $payment->typed);

        return $late ? $typed : $day;
    }

    /** Whether the month of a day, or its year, was closed at a moment and still is. */
    private function closedBefore(string $day, string $moment): bool
    {
        $this->closed ??= collect(['accounting_periods', 'fiscal_years'])->flatMap(fn ($table) => DB::table($table)->where('is_closed', 1)
            ->get(['start_date as from', 'end_date as to', DB::raw('COALESCE(closed_at, updated_at) as at')]))->all();

        foreach ($this->closed as $time) {
            if ($day >= substr($time->from, 0, 10) && $day <= substr($time->to, 0, 10) && $time->at <= $moment) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entries the ledger has, or had, for the money of each fee.
     *
     * @return array<int, list<array{day: string, made: string}>>
     */
    private function entries(): array
    {
        if ($this->entries === null) {
            $this->entries = [];

            $entries = DB::table('journal_entries as e')
                ->leftJoin('fee_cash_parts as part', fn ($join) => $join->on('part.id', '=', 'e.reference_id')->where('e.reference_type', 'fee_receipt'))
                ->leftJoin('payment_plan_payments as pay', fn ($join) => $join->on('pay.id', '=', 'e.reference_id')->where('e.reference_type', 'payment_plan_payment'))
                ->leftJoin('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')->leftJoin('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
                ->where('e.is_posted', 1)->whereNull('e.deleted_at')->whereIn('e.reference_type', ['fee', 'fee_receipt', 'payment_plan_payment'])
                ->orderBy('e.id')->selectRaw("e.entry_date, e.created_at, COALESCE(part.fee_id, p.fee_id, e.reference_id) as fee_id")->get();

            foreach ($entries as $entry) {
                $this->entries[$entry->fee_id][] = ['day' => substr((string) $entry->entry_date, 0, 10), 'made' => (string) $entry->created_at];
            }
        }

        return $this->entries;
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
