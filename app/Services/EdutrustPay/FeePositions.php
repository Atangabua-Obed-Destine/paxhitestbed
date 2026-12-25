<?php

namespace App\Services\EdutrustPay;

use App\Models\Fee;
use App\Models\StudentCredit;
use App\Services\Accounting\StudentCreditLedger;
use Illuminate\Support\Facades\DB;

/**
 * What every student's fee asked, had received and still owed on any day.
 *
 * ONE PLACE, so the year's fees, what students owe in all, the collection rate
 * and the share taken in cash can never disagree with each other.
 *
 * WHICH FEES. Those on an enrolment that names a student, assigned by that day
 * and not cancelled. A fee counts as cancelled only when it is status 2 or 3
 * and nothing was paid on it: the application also uses 2 for part paid. An
 * applicant who never enrolled owes nothing, as in the school's own accounts.
 *
 * WHAT A FEE ASKS is the fee, plus any fine, less any discount, as they stand
 * now: the system keeps no date for a discount or a fine.
 *
 * WHAT IT HAD RECEIVED is built from what is dated:
 *   - approved receipts earlier than the fee's last payment, on their own day;
 *   - payment plan instalments, on their own day;
 *   - the rest of its cash, on the day of its last payment (pay_date);
 *   - credit from another fee, on the day it was applied, taken off the fee it
 *     came from the same day;
 *   - money given back, off the fee it was paid too much on, or off what is
 *     held for the student, on the day it was given back.
 * Added up over all time this is exactly Fee::netPaidSql(), less what was given
 * back, which the fee itself does not show. A part payment
 * made without a receipt and topped up in a later month is the one thing it
 * cannot see: until then it reads as unpaid.
 *
 * Loaded once and read for as many days as wanted. Amounts are in cents.
 */
class FeePositions
{
    /** @var array<int, object>|null */
    private ?array $fees = null;

    /** @var array<int, list<array{day: string, cents: int, cash: bool, method: ?string}>> by fee id */
    private array $events = [];

    /** @var list<array{day: string, cents: int, cash: bool, method: ?string}> money taken in advance and held for a student, on no fee yet */
    private array $held = [];

    /**
     * Every fee as it stood at the end of a day.
     *
     * @return list<object{id: int, student_id: int, session_id: int, level: ?string, category: ?string,
     *     due: string, expected: int, collected: int, owed: int, overpaid: int}>
     */
    public function at(string $day): array
    {
        $this->load();
        $positions = [];

        foreach ($this->fees as $fee) {
            if ($fee->assigned > $day) {
                continue;
            }

            $collected = 0;

            foreach ($this->events[$fee->id] ?? [] as $event) {
                $collected += $event['day'] <= $day ? $event['cents'] : 0;
            }

            $collected = max(0, $collected);

            $positions[] = (object) [
                'id' => $fee->id,
                'student_id' => $fee->student_id,
                'session_id' => $fee->session_id,
                'level' => $fee->level,
                'category' => $fee->category,
                'due' => $fee->due,
                'expected' => $fee->expected,
                'collected' => $collected,
                'owed' => max(0, $fee->expected - $collected),
                'overpaid' => max(0, $collected - $fee->expected),
            ];
        }

        return $positions;
    }

    /**
     * What had been received by a day for fees not billed yet: paid before the
     * fee was assigned, or taken in advance and held for the student.
     */
    public function paidAhead(string $day): int
    {
        $this->load();
        $ahead = 0;

        foreach ($this->fees as $fee) {
            foreach ($fee->assigned > $day ? $this->events[$fee->id] ?? [] : [] as $event) {
                $ahead += $event['day'] <= $day ? $event['cents'] : 0;
            }
        }

        foreach ($this->held as $event) {
            $ahead += $event['day'] <= $day ? $event['cents'] : 0;
        }

        return $ahead;
    }

    /**
     * How everything received up to a day was paid, fees not billed yet
     * included. Credit moved between fees is not a payment and is not in it.
     *
     * @return array{total: int, cash: int, unknown: int} `unknown` has no way of paying recorded
     */
    public function waysOfPaying(string $day): array
    {
        $this->load();
        $sums = ['total' => 0, 'cash' => 0, 'unknown' => 0];

        foreach (array_merge([$this->held], array_values(array_intersect_key($this->events, $this->fees))) as $events) {
            foreach ($events as $event) {
                if ($event['cash'] && $event['day'] <= $day) {
                    $sums['total'] += $event['cents'];
                    $sums['cash'] += $event['method'] === 'cash' ? $event['cents'] : 0;
                    $sums['unknown'] += $event['method'] === null ? $event['cents'] : 0;
                }
            }
        }

        return $sums;
    }

    private function load(): void
    {
        if ($this->fees !== null) {
            return;
        }

        $day = fn ($date) => $date === null ? null : substr((string) $date, 0, 10);

        $receipts = DB::table('payment_receipts')->where('verification_status', 'approved')->where('amount', '>', 0)
            ->orderBy('payment_date')->orderBy('id')
            ->get(['fee_id', 'payment_date', 'amount', 'payment_method'])->groupBy('fee_id');

        $instalments = DB::table('payment_plan_payments as pay')
            ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
            ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->where('pay.status', '!=', 'reversed')
            ->orderBy('pay.id')
            ->get(['p.fee_id', 'pay.payment_date', 'pay.amount', 'pay.payment_method'])->groupBy('fee_id');

        $rows = DB::table('fees as f')
            ->join('student_enrolls as e', 'e.id', '=', 'f.student_enroll_id')
            ->leftJoin('programs as p', 'p.id', '=', 'e.program_id')
            ->leftJoin('fees_categories as c', 'c.id', '=', 'f.category_id')
            ->whereNotNull('e.student_id')
            ->whereNotNull('f.assign_date')
            ->whereRaw('NOT (f.status IN (2, 3) AND f.paid_amount = 0)')
            ->selectRaw('f.id, e.student_id, e.session_id, p.title as level, c.title as category, f.assign_date, f.due_date, f.pay_date, f.payment_method,
                         (f.fee_amount + COALESCE(f.fine_amount, 0) - COALESCE(f.discount_amount, 0)) as expected,
                         '.Fee::cashReceivedSql('f').' as cash')
            ->orderBy('f.id')
            ->get();

        $this->fees = [];

        foreach ($rows as $row) {
            $this->fees[$row->id] = (object) [
                'id' => (int) $row->id,
                'student_id' => (int) $row->student_id,
                'session_id' => (int) $row->session_id,
                'level' => $row->level,
                'category' => $row->category,
                'assigned' => $day($row->assign_date),
                'due' => $day($row->due_date) ?: $day($row->assign_date),
                'expected' => Cents::of($row->expected),
            ];

            $paidOn = $day($row->pay_date) ?? $day($row->assign_date);
            $rest = Cents::of($row->cash);

            foreach ($instalments[$row->id] ?? [] as $instalment) {
                $rest -= $this->add($row->id, $day($instalment->payment_date), $instalment->amount, CashBook::planMethod($instalment->payment_method));
            }

            // Receipts that claim more than the fee received date nothing, as
            // when the ledger posts them (FeeLedgerPosting).
            $earlier = collect($receipts[$row->id] ?? [])->filter(fn ($receipt) => $day($receipt->payment_date) < $paidOn);

            if ($earlier->sum(fn ($receipt) => Cents::of($receipt->amount)) <= $rest) {
                foreach ($earlier as $receipt) {
                    $rest -= $this->add($row->id, $day($receipt->payment_date), $receipt->amount, CashBook::feeMethod($receipt->payment_method));
                }
            }

            if ($rest !== 0) {
                $this->events[$row->id][] = ['day' => $paidOn, 'cents' => $rest, 'cash' => true, 'method' => CashBook::feeMethod($row->payment_method)];
            }
        }

        $this->loadCredits($day);
    }

    /** Credit moved between fees: on to one, off the other, the same day. */
    private function loadCredits(\Closure $day): void
    {
        $moved = fn ($fee, $date, int $cents) => $this->events[$fee][] = ['day' => $day($date), 'cents' => $cents, 'cash' => false, 'method' => null];

        $applied = DB::table('credit_applications as a')->join('student_credits as c', 'c.id', '=', 'a.student_credit_id')
            ->orderBy('a.id')->get(['a.fee_id', 'a.amount_applied', 'a.created_at', 'c.source_fee_id', 'c.source_type']);

        foreach ($applied as $credit) {
            $moved($credit->fee_id, $credit->created_at, Cents::of($credit->amount_applied));

            if ($credit->source_type === StudentCredit::SOURCE_OVERPAYMENT && $credit->source_fee_id) {
                $moved($credit->source_fee_id, $credit->created_at, -Cents::of($credit->amount_applied));
            } elseif ($credit->source_type === StudentCredit::SOURCE_PREPAYMENT) {
                $this->held[] = ['day' => $day($credit->created_at), 'cents' => -Cents::of($credit->amount_applied), 'cash' => false, 'method' => null];
            }
        }

        foreach (DB::table('student_credits')->where('source_type', StudentCredit::SOURCE_PREPAYMENT)->orderBy('id')
            ->get(['original_amount', 'received_on', 'received_method', 'created_at']) as $taken) {
            $this->held[] = ['day' => $day($taken->received_on ?? $taken->created_at), 'cents' => Cents::of($taken->original_amount),
                'cash' => true, 'method' => CashBook::feeMethod($taken->received_method)];
        }

        // A transfer took its amount off the fee when it was made.
        foreach (DB::table('student_credits')->where('source_type', StudentCredit::SOURCE_TRANSFER)->whereNotNull('source_fee_id')
            ->orderBy('id')->get(['source_fee_id', 'original_amount', 'created_at']) as $transfer) {
            $moved($transfer->source_fee_id, $transfer->created_at, -Cents::of($transfer->original_amount));
        }

        $this->loadRefunds();
    }

    /**
     * Money given back to students. How much, and on which day, is what the
     * school's own ledger says: only what a payment really brought in can be
     * given back, so credit no payment stands behind took nothing out.
     */
    private function loadRefunds(): void
    {
        $refunded = DB::table('student_credits')->where('status', StudentCredit::STATUS_REFUNDED)->whereNotNull('refund_processed_at')
            ->orderBy('id')->get(['id', 'student_id', 'source_fee_id', 'source_type'])->keyBy('id');

        foreach ($refunded->pluck('student_id')->unique() as $student) {
            foreach (app(StudentCreditLedger::class)->desired((int) $student)->where('kind', StudentCreditLedger::REFUND) as $refund) {
                $credit = $refunded[$refund['student_credit_id']];
                $event = ['day' => $refund['date'], 'cents' => -Cents::of($refund['amount']), 'cash' => false, 'method' => null];

                if ($credit->source_type === StudentCredit::SOURCE_PREPAYMENT) {
                    $this->held[] = $event;
                } else {
                    $this->events[$credit->source_fee_id][] = $event;
                }
            }
        }
    }

    private function add(int $fee, string $day, $amount, ?string $method): int
    {
        $cents = Cents::of($amount);
        $this->events[$fee][] = ['day' => $day, 'cents' => $cents, 'cash' => true, 'method' => $method];

        return $cents;
    }
}
