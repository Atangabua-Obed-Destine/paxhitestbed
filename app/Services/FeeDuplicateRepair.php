<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\PaymentReceipt;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Repairs fees duplicated by the old Quick Received.
 *
 * Quick Received used to create a new fee for every payment, even when the
 * student's instalment had already been assigned. That left two fees of one
 * type on one enrolment:
 *
 *   MOVE    the original is unpaid and the copy holds the payment. The
 *           original still shows as owed in full. The payment is moved onto
 *           the original (which keeps its true billed amount, so a part payer
 *           still owes the rest) with a receipt, and the copy is cancelled.
 *
 *   DOUBLE  the original was ALSO paid later, for the same amount on the same
 *           day: one payment booked twice. The copy is cancelled and its
 *           student-ledger credit reversed. The original keeps its payment.
 *
 *   CHECK   anything else (amounts or dates differ, credit or a payment plan
 *           involved, more than two fees). Listed, never touched.
 *
 * Every change goes through the Fee model, so the fee observers move the
 * ledger exactly as an ordinary payment or cancellation would: the original
 * posts its cash, the cancelled copy's billing and cash postings are reversed.
 */
class FeeDuplicateRepair
{
    public const MOVE = 'move';
    public const DOUBLE = 'double';
    public const CHECK = 'check';

    /** Fee ids created through Quick Received, per the audit log. */
    public function quickIds(): array
    {
        return DB::table('audit_logs')
            ->where('auditable_type', 'like', '%Fee')
            ->where('event', 'created')
            ->where('url', 'like', '%fees-student-quick-received%')
            ->pluck('auditable_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Every enrolment with the same fee type twice where one is a Quick
     * Received copy, classified.
     *
     * @return array<int, array{action:string, reason:string, original:?Fee, copy:?Fee, fees:\Illuminate\Support\Collection, student:string, matricule:string, type:string}>
     */
    public function find(): array
    {
        $quick = array_flip($this->quickIds());
        if (!$quick) {
            return [];
        }

        $groups = DB::table('fees')->where('status', '<>', '3')
            ->select('student_enroll_id', 'category_id', DB::raw('COUNT(*) n'))
            ->groupBy('student_enroll_id', 'category_id')->having('n', '>', 1)->get();

        $out = [];
        foreach ($groups as $g) {
            $fees = Fee::with(['category', 'studentEnroll.student'])
                ->where('student_enroll_id', $g->student_enroll_id)->where('category_id', $g->category_id)
                ->where('status', '<>', '3')->orderBy('id')->get();
            $copies = $fees->filter(fn ($f) => isset($quick[$f->id]))->values();
            if ($copies->isEmpty()) {
                continue; // e.g. one resit fee per resit course: not a duplicate
            }
            $originals = $fees->reject(fn ($f) => isset($quick[$f->id]))->values();
            $enrol = $fees->first()->studentEnroll;

            $row = [
                'student' => trim(optional(optional($enrol)->student)->first_name . ' ' . optional(optional($enrol)->student)->last_name),
                'matricule' => (string) optional($enrol)->matricule,
                'type' => (string) optional($fees->first()->category)->title,
                'fees' => $fees,
                'original' => $originals->count() === 1 ? $originals->first() : null,
                'copy' => $copies->count() === 1 ? $copies->first() : null,
            ];
            [$row['action'], $row['reason']] = $this->classify($row['original'], $row['copy'], $originals->count(), $copies->count());
            $out[] = $row;
        }

        return $out;
    }

    protected function classify(?Fee $orig, ?Fee $copy, int $origCount, int $copyCount): array
    {
        if ($origCount !== 1 || $copyCount !== 1) {
            return [self::CHECK, "$origCount original(s) and $copyCount Quick Received copy(ies)"];
        }
        foreach ([$orig, $copy] as $f) {
            if (DB::table('credit_applications')->where('fee_id', $f->id)->exists()
                || DB::table('student_credits')->where('source_fee_id', $f->id)->exists()) {
                return [self::CHECK, "fee #{$f->id} has credit moved in or out"];
            }
            if (!empty($f->payment_plan_id)) {
                return [self::CHECK, "fee #{$f->id} is on a payment plan"];
            }
        }

        $copyPaid = round((float) $copy->paid_amount, 2);
        $origPaid = round((float) $orig->paid_amount, 2);
        $origNet = round(((float) $orig->fee_amount - (float) $orig->discount_amount) + (float) $orig->fine_amount, 2);

        if ($copyPaid <= 0) {
            return [self::CHECK, 'the copy holds no payment'];
        }
        if ($origPaid == 0.0) {
            if ($copyPaid > $origNet + 0.005) {
                return [self::CHECK, 'the copy paid ' . number_format($copyPaid) . ', more than the original asks (' . number_format($origNet) . ')'];
            }

            return [self::MOVE, 'original unpaid; payment sits on the copy'];
        }
        $sameDay = $orig->pay_date && $copy->pay_date && substr((string) $orig->pay_date, 0, 10) === substr((string) $copy->pay_date, 0, 10);
        if ($sameDay && abs($origPaid - $copyPaid) < 0.005) {
            if (DB::table('payment_account_transactions')->where('reference_type', 'fees')->where('reference_id', $copy->id)->exists()) {
                return [self::CHECK, 'same payment twice, and the copy also credited a payment account'];
            }

            return [self::DOUBLE, 'same amount, same day, recorded on both'];
        }

        return [self::CHECK, 'both hold payments that differ (' . number_format($origPaid) . ' on ' . substr((string) $orig->pay_date, 0, 10) . ', ' . number_format($copyPaid) . ' on ' . substr((string) $copy->pay_date, 0, 10) . ')'];
    }

    /** Repair one classified group. Must be called inside a transaction. */
    public function repair(array $row, int $by): void
    {
        /** @var Fee $orig */
        $orig = Fee::lockForUpdate()->findOrFail($row['original']->id);
        /** @var Fee $copy */
        $copy = Fee::lockForUpdate()->findOrFail($row['copy']->id);
        $paid = round((float) $copy->paid_amount, 2);
        $when = substr((string) $copy->created_at, 0, 10);

        if ($row['action'] === self::MOVE) {
            $this->movePayment(
                $orig, $copy, $by,
                "Payment of " . number_format($paid) . " moved here from duplicate fee #{$copy->id} (Quick Received {$when}).",
                "Cancelled: duplicate of #{$orig->id} created by Quick Received on {$when}. Its payment of " . number_format($paid) . " was moved to #{$orig->id}.",
                "Moved from duplicate fee #{$copy->id} during the Quick Received repair"
            );

            return;
        } else {
            // The same money was booked twice: take the second booking off the
            // student's ledger. The original keeps its payment and receipts.
            $student = $copy->studentEnroll->student;
            $t = new Transaction;
            $t->transaction_id = Str::random(16);
            $t->amount = $paid;
            $t->type = '2';
            $t->created_by = $by;
            $student->transactions()->save($t);
            PaymentReceipt::where('fee_id', $copy->id)->update(['verification_status' => 'reversed']);

            $copyNote = "Cancelled: the same payment of " . number_format($paid) . " on " . substr((string) $copy->pay_date, 0, 10) . " is recorded on #{$orig->id}. Entered twice (Quick Received {$when}).";
        }

        $this->cancel($copy, $copyNote, $by);
    }

    /**
     * Move the whole payment held by $from onto $to (which holds none), then
     * cancel $from. Through the Fee model, so the observers post $to's cash and
     * reverse $from's billing and cash; the receipt and any payment-account
     * entry follow the money. Must be called inside a transaction.
     */
    public function movePayment(Fee $to, Fee $from, int $by, string $toNote, string $fromNote, string $receiptNote): void
    {
        $paid = round((float) $from->paid_amount, 2);
        $net = ((float) $to->fee_amount - (float) $to->discount_amount) + (float) $to->fine_amount;

        $to->paid_amount = round((float) $to->paid_amount + $paid, 2);
        $to->pay_date = $from->pay_date;
        $to->payment_method = $from->payment_method;
        $to->payment_account_id = $from->payment_account_id;
        $to->status = (float) $to->paid_amount + 0.005 >= $net ? '1' : '2';
        $to->note = trim(($to->note ? $to->note . ' ' : '') . $toNote);
        $to->updated_by = $by;
        $to->save();

        // The payment's evidence follows it: $from's receipts if it had any,
        // otherwise a receipt for what was moved.
        $moved = PaymentReceipt::where('fee_id', $from->id)->toBase()->update(['fee_id' => $to->id]); // updated_at stays: on a cancelled receipt it is the day of the cancellation
        if (!$moved) {
            PaymentReceipt::create([
                'fee_id' => $to->id,
                'student_id' => $to->studentEnroll->student_id,
                'payment_reference' => 'MOVE-' . $from->id . '-' . $to->id . '-' . Str::random(4),
                'payment_date' => $from->pay_date,
                'amount' => $paid,
                'payment_method' => $from->payment_method,
                'verification_status' => 'approved',
                'verified_by' => $by,
                'verified_at' => now(),
                'payment_account_id' => $from->payment_account_id,
                'student_note' => 'Recorded on fee #' . $from->id . ' on ' . substr((string) $from->created_at, 0, 10),
                'verification_note' => $receiptNote,
            ]);
        }
        DB::table('payment_account_transactions')->where('reference_type', 'fees')->where('reference_id', $from->id)
            ->update(['reference_id' => $to->id, 'updated_at' => now()]);

        $this->cancel($from, $fromNote, $by);
    }

    protected function cancel(Fee $fee, string $note, int $by): void
    {
        $fee->paid_amount = 0;
        $fee->pay_date = null;
        $fee->payment_method = null;
        $fee->payment_account_id = null;
        $fee->status = '3';
        $fee->note = $note;
        $fee->updated_by = $by;
        $fee->save();
    }
}
