<?php

namespace App\Services\EdutrustPay;

use App\Models\StudentCredit;
use App\Services\Accounting\StudentCreditLedger;
use Illuminate\Support\Facades\DB;

/**
 * What every student's fee asked, had received and still owed on any day.
 *
 * ONE PLACE, so the year's fees, what students owe in all, the collection rate
 * and the share taken in cash can never disagree with each other.
 *
 * WHICH FEES. Those on an enrolment that names a student, assigned by that day.
 * An applicant who never enrolled owes nothing, as in the school's own accounts.
 *
 * WHAT A FEE ASKS is the fee, plus any fine, less any discount, as they stand
 * now: the system keeps no date for a discount or a fine. A cancelled fee
 * (status 3) asks for nothing, so money left on it is paid too much. This is
 * Fee::getTotalAmountAttribute(): what is owed here is what is owed on the
 * school's own fees report.
 *
 * WHAT IT HAD RECEIVED is built from what is dated:
 *   - its receipts and payment plan instalments on their own day, and the rest
 *     of its cash on the day of its last payment (FeeCash);
 *   - a payment taken back after its month was closed, until that day, and one
 *     typed after its month was closed, from that day (FeeCash);
 *   - credit from another fee, on the day it was applied, taken off the fee it
 *     came from the same day;
 *   - money given back, off the fee it was paid too much on, or off what is
 *     held for the student, on the day it was given back.
 * Added up over all time this is exactly Fee::netPaidSql(), less what was given
 * back, which the fee itself does not show. It can be below zero: credit used
 * on another fee whose payment was cancelled since is owed again on this one,
 * as on the fees report. A part payment made without a
 * receipt and topped up in a later month is the one thing it cannot see: until
 * then it reads as unpaid.
 *
 * WHAT CAME IN ALL TOGETHER is another question, asked of every fee and not only
 * of those a student owes: received().
 *
 * Loaded once and read for as many days as wanted. Amounts are in cents.
 */
class FeePositions
{
    /** The status of a cancelled fee. Not 2, "Cancel" in the column's comment: that is part paid. */
    public const CANCELLED = 3;

    /** @var array<int, object>|null */
    private ?array $fees = null;

    /** @var array<int, list<array{day: string, cents: int, cash: bool, method: ?string, back?: bool}>> by fee id; `back` is money given back */
    private array $events = [];

    /** @var list<array{day: string, cents: int, cash: bool, method: ?string, back?: bool}> money taken in advance and held for a student, on no fee yet */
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

            if ($fee->cancelled && $collected === 0) {
                continue;
            }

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
     * All the money received for fees and kept, up to a day: money set against
     * fees, money held as credit or paid ahead, and the fees of applicants who
     * are not students yet. Using a credit is not receiving money again. Money
     * given back is off from the day it was given back.
     *
     * It is the fee money the ledger has, whatever became of the fee since.
     */
    public function received(string $day): int
    {
        $this->load();
        $received = 0;

        foreach (array_merge([$this->held], array_values($this->events)) as $events) {
            foreach ($events as $event) {
                $received += ($event['cash'] || isset($event['back'])) && $event['day'] <= $day ? $event['cents'] : 0;
            }
        }

        return $received;
    }

    /**
     * What had been received by a day for students' fees not billed yet: paid
     * before the fee was assigned, or taken in advance and held for the student.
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
     * How everything received up to a day was paid. Credit moved between fees is
     * not a payment and is not in it.
     *
     * @return array{total: int, cash: int, unknown: int} `unknown` has no way of paying recorded
     */
    public function waysOfPaying(string $day): array
    {
        $this->load();
        $sums = ['total' => 0, 'cash' => 0, 'unknown' => 0];

        foreach (array_merge([$this->held], array_values($this->events)) as $events) {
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

        $rows = DB::table('fees as f')
            ->join('student_enrolls as e', 'e.id', '=', 'f.student_enroll_id')
            ->leftJoin('programs as p', 'p.id', '=', 'e.program_id')
            ->leftJoin('fees_categories as c', 'c.id', '=', 'f.category_id')
            ->whereNotNull('e.student_id')
            ->whereNotNull('f.assign_date')
            ->selectRaw('f.id, f.status, e.student_id, e.session_id, p.title as level, c.title as category, f.assign_date, f.due_date,
                         (f.fee_amount + COALESCE(f.fine_amount, 0) - COALESCE(f.discount_amount, 0)) as expected')
            ->orderBy('f.id')
            ->get();

        $this->fees = [];

        $cash = new FeeCash();

        foreach ([$cash->of(), $cash->takenBack()] as $payments) {
            foreach ($payments as $fee => $paid) {
                foreach ($paid as $money) {
                    $this->events[$fee][] = ['day' => $money['booked'], 'cents' => $money['cents'], 'cash' => true, 'method' => $money['method']];
                }
            }
        }

        foreach ($rows as $row) {
            $this->fees[$row->id] = (object) [
                'id' => (int) $row->id,
                'student_id' => (int) $row->student_id,
                'session_id' => (int) $row->session_id,
                'level' => $row->level,
                'category' => $row->category,
                'assigned' => $day($row->assign_date),
                'due' => $day($row->due_date) ?: $day($row->assign_date),
                'cancelled' => (int) $row->status === self::CANCELLED,
                'expected' => (int) $row->status === self::CANCELLED ? 0 : Cents::of($row->expected),
            ];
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

        // Typed after its month was closed, it is in the ledger the day it was typed.
        $posted = DB::table('student_credit_postings')->where('kind', StudentCreditLedger::RECEIPT)->groupBy('student_credit_id')
            ->selectRaw('student_credit_id, MIN(entry_date) as first')->pluck('first', 'student_credit_id');

        foreach (DB::table('student_credits')->where('source_type', StudentCredit::SOURCE_PREPAYMENT)->orderBy('id')
            ->get(['id', 'original_amount', 'received_on', 'received_method', 'created_at']) as $taken) {
            $received = $day($taken->received_on ?? $taken->created_at);
            $booked = $day($posted[$taken->id] ?? null) ?? $received;

            $this->held[] = ['day' => substr($booked, 0, 7) > substr($received, 0, 7) ? $booked : $received, 'cents' => Cents::of($taken->original_amount),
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
                $event = ['day' => $refund['date'], 'cents' => -Cents::of($refund['amount']), 'cash' => false, 'method' => null, 'back' => true];

                if ($credit->source_type === StudentCredit::SOURCE_PREPAYMENT) {
                    $this->held[] = $event;
                } else {
                    $this->events[$credit->source_fee_id][] = $event;
                }
            }
        }
    }
}
