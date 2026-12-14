<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\PaymentReceipt;
use App\Models\Student;
use App\Traits\FileUploader;
use Illuminate\Http\Request;

/**
 * A student sending the bursary the receipt of a payment they made, for one fee.
 *
 * Lifted unchanged out of Student\ManualPaymentController::store() so that the
 * student fees screen and the activity bubble's "Send a payment receipt" take a
 * receipt the one same way: the same refusals, the same file kept in the same
 * place, the same pending receipt for the bursary to check.
 *
 * It answers instead of flashing: go says where the screen went next (index,
 * back, show), flash and message what it said.
 */
class StudentReceiptSubmission
{
    use FileUploader;

    public const PATH = 'payment-receipts';

    /** The fees a student can still send a receipt for: unpaid or part paid. Their own only. */
    public function fee(Student $student, $feeId): Fee
    {
        return Fee::with('resitRequest')->whereHas('studentEnroll', function ($query) use ($student) {
            $query->where('student_id', $student->id);
        })
            ->where('id', $feeId)
            ->whereIn('status', [0, 2]) // Allow unpaid (0) or partially paid (2)
            ->firstOrFail();
    }

    /**
     * Why this fee takes no receipt of this amount now, as the screen answers it, or null.
     *
     * @return array{flash: string, message: string, go: string, receipt_id?: int}|null
     */
    public function refusal(Student $student, Fee $fee, float $amount): ?array
    {
        // A fee held by a payment plan is paid through the plan's instalments;
        // one awaiting approval takes nothing at all.
        if ($fee->hasPendingPaymentPlan()) {
            return ['flash' => 'error', 'go' => 'index', 'message' => __('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.')];
        }

        if ($fee->hasActivePaymentPlan()) {
            return ['flash' => 'error', 'go' => 'index', 'message' => __('msg_pay_via_payment_plan')];
        }

        if ($fee->hasPendingMultiPayment()) {
            return ['flash' => 'error', 'go' => 'index', 'message' => 'This fee has a pending multi-payment verification. Cannot submit another payment.'];
        }

        // The year's First Instalment is paid before its Second.
        if ($why = app(InstalmentOrder::class)->refusal($fee, true)) {
            return ['flash' => 'error', 'go' => 'index', 'message' => $why];
        }

        // Check if payment amount exceeds remaining balance
        $remainingBalance = $fee->remaining_balance;
        if ($amount > $remainingBalance) {
            return ['flash' => 'error', 'go' => 'back', 'message' => __('msg_payment_exceeds_balance') . ' Remaining: ' . $remainingBalance];
        }

        // Resit fees require full payment — no partial payments allowed
        if ($fee->resitRequest && $amount < $remainingBalance) {
            return ['flash' => 'error', 'go' => 'back', 'message' => __('Partial payment is not allowed for resit fees. You must pay the full remaining balance.')];
        }

        $existingReceipt = $this->pending($student, $fee);
        if ($existingReceipt) {
            return ['flash' => 'warning', 'go' => 'show', 'receipt_id' => $existingReceipt->id, 'message' => __('msg_payment_receipt_already_submitted')];
        }

        return null;
    }

    /** A receipt for this fee the bursary has not checked yet. */
    public function pending(Student $student, Fee $fee): ?PaymentReceipt
    {
        return PaymentReceipt::where('fee_id', $fee->id)
            ->where('student_id', $student->id)
            ->where('verification_status', 'pending')
            ->first();
    }

    /**
     * Take the receipt. The request carries what the screen sends: fee_id,
     * receipt_file, payment_reference, payment_date, amount, payment_method,
     * student_note (validated by the caller).
     *
     * @return array{ok: bool, flash: string, message: string, go: string, receipt_id?: int}
     */
    public function submit(Student $student, Request $request): array
    {
        $fee = $this->fee($student, $request->fee_id);

        if ($refusal = $this->refusal($student, $fee, (float) $request->amount)) {
            return ['ok' => false] + $refusal;
        }

        // Upload receipt file
        $receiptFile = $this->uploadMedia($request, 'receipt_file', self::PATH);

        // A new receipt means a new item in the queue, so the menu badge
        // should show it now rather than when a two-minute cache expires.
        \App\Support\PendingVerifications::forget();

        $receipt = PaymentReceipt::create([
            'fee_id' => $request->fee_id,
            'student_id' => $student->id,
            'receipt_file' => $receiptFile,
            'payment_reference' => $request->payment_reference,
            'payment_date' => $request->payment_date,
            'amount' => $request->amount,
            'payment_method' => \App\Support\FeesPaymentMethod::normalize($request->payment_method),
            'student_note' => $request->student_note,
            'verification_status' => 'pending',
        ]);

        return ['ok' => true, 'flash' => 'success', 'go' => 'show', 'receipt_id' => $receipt->id, 'message' => __('msg_payment_receipt_submitted_successfully')];
    }
}
