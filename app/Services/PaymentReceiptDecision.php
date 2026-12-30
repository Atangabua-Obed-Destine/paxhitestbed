<?php

namespace App\Services;

use App\Models\InstallmentPaymentReceipt;
use App\Models\MultiPayment;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentReceipt;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Approving or refusing a payment receipt a student or applicant sent.
 *
 * Lifted unchanged out of Admin\PaymentVerificationController so that the
 * Verify payments screen and the activity bubble's "Check payment receipts"
 * decide a receipt the one same way, for each of its three kinds: a receipt
 * against one fee ('fee'), against a payment plan instalment ('installment'),
 * and one payment spread over several fees ('multi').
 *
 * It answers instead of flashing: ok says whether it went through (the screen
 * then returns to its list, otherwise to where it was), flash is the kind of
 * message the screen always showed, message its words.
 */
class PaymentReceiptDecision
{
    public const TYPES = ['fee', 'installment', 'multi'];

    /**
     * @return array{ok: bool, flash: string, message: string}
     */
    public function approve(string $type, int $id, ?string $note, $accountId): array
    {
        // The menu badge reads a cached count; it answers to this decision now.
        \App\Support\PendingVerifications::forget();

        if ($type === 'fee') {
            return $this->approveFeeReceipt($id, $note, $accountId);
        }
        if ($type === 'installment') {
            return $this->approveInstallmentReceipt($id, $note, $accountId);
        }

        return $this->approveMultiPayment($id, $note, $accountId);
    }

    /**
     * @return array{ok: bool, flash: string, message: string}
     */
    public function reject(string $type, int $id, string $note): array
    {
        \App\Support\PendingVerifications::forget();

        $answer = match ($type) {
            'fee' => $this->rejectFeeReceipt($id, $note),
            'installment' => $this->rejectInstallmentReceipt($id, $note),
            default => $this->rejectMultiPayment($id, $note),
        };
        if ($answer['ok']) {
            app(\App\Services\WhatsApp\News::class)->refused(in_array($type, self::TYPES, true) ? $type : 'multi', $id);
        }

        return $answer;
    }

    protected function answer(bool $ok, string $flash, string $message): array
    {
        return compact('ok', 'flash', 'message');
    }

    protected function approveFeeReceipt(int $id, ?string $note, $accountId): array
    {
        $receipt = PaymentReceipt::with('fee')->findOrFail($id);

        // Check if already processed
        if ($receipt->verification_status !== 'pending') {
            return $this->answer(false, 'warning', __('msg_payment_receipt_already_processed'));
        }

        // Approving it would pay a fee whose agreement the Vice Chancellor has
        // not approved yet. It stays pending; it can be approved once the
        // agreement is decided.
        if ($receipt->fee && $receipt->fee->hasPendingPaymentPlan()) {
            return $this->answer(false, 'error', __('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.'));
        }

        // A receipt sent against a Second Instalment while the same year's
        // First still owes (students can no longer send one; this catches any
        // sent before). It stays waiting, untouched.
        if ($receipt->fee && ($why = app(InstalmentOrder::class)->refusal($receipt->fee))) {
            return $this->answer(false, 'error', $why . ' ' . __('This receipt was sent against the second one: reject it and ask the student to send it again against the first, or take the money on the Pay screen of the first.'));
        }

        try {
            DB::beginTransaction();

            // Check if this is a resit fee linked to a rejected/cancelled/declined request
            $fee = $receipt->fee;
            if ($fee->resitRequest) {
                $resitRequest = $fee->resitRequest;
                $invalidStates = ['rejected', 'cancelled', 'declined'];

                if (in_array($resitRequest->workflow_state, $invalidStates)) {
                    DB::rollBack();

                    return $this->answer(false, 'error', __('Cannot verify payment for a resit fee linked to a :state request. The student must create a new resit request.',
                        ['state' => ucfirst($resitRequest->workflow_state)]));
                }
            }

            // Update receipt status
            $receipt->update([
                'verification_status' => 'approved',
                'verification_note' => $note,
                'verified_by' => Auth::id(),
                'verified_at' => now(),
                'payment_account_id' => $accountId, // Link receipt to account
            ]);

            // Calculate new paid amount (add to existing)
            $newPaidAmount = $fee->paid_amount + $receipt->amount;

            // Calculate total amount due (fee + fine - discount)
            $totalDue = $fee->fee_amount + $fee->fine_amount - $fee->discount_amount;

            // 0 = Unpaid, 1 = Fully Paid, 2 = Partially Paid, 3 = Cancelled
            if ($newPaidAmount >= $totalDue) {
                $status = 1; // Fully Paid
            } elseif ($newPaidAmount > 0) {
                $status = 2; // Partially Paid
            } else {
                $status = 0; // Unpaid
            }

            $receiptIds = $fee->paymentReceipts()->where('verification_status', 'approved')->pluck('id')->toArray();

            $fee->update([
                'status' => $status,
                'paid_amount' => $newPaidAmount,
                'pay_date' => $receipt->payment_date,
                'payment_method' => $receipt->payment_method,
                'payment_account_id' => $accountId,
                'note' => 'Payment received via manual receipt(s): #' . implode(', #', $receiptIds) . ' (Total: ' . $newPaidAmount . '/' . $totalDue . ')',
                'updated_by' => Auth::id(),
            ]);

            // Create Payment Account Transaction if account is selected
            if ($accountId) {
                $payment_account = PaymentAccount::findOrFail($accountId);
                $new_balance = $payment_account->current_balance + $receipt->amount;

                $account_transaction = new PaymentAccountTransaction;
                $account_transaction->payment_account_id = $accountId;
                $account_transaction->transaction_type = 'credit'; // Money coming IN
                $account_transaction->amount = $receipt->amount;
                $account_transaction->transaction_date = $receipt->payment_date;
                $account_transaction->title = 'Fee Payment (Verified) - ' . ($fee->studentEnroll->student->first_name ?? '') . ' ' . ($fee->studentEnroll->student->last_name ?? '');
                $account_transaction->description = 'Verified fee payment via receipt #' . $receipt->id . ' - ' . ($fee->category->title ?? 'Fee');
                $account_transaction->payment_method = $receipt->payment_method;
                $account_transaction->reference_type = 'fees';
                $account_transaction->reference_id = $fee->id;
                $account_transaction->balance_after = $new_balance;
                $account_transaction->created_by = Auth::id();
                $account_transaction->save();

                $payment_account->current_balance = $new_balance;
                $payment_account->save();
            }

            DB::commit();

            return $status == 1
                ? $this->answer(true, 'success', __('msg_payment_receipt_approved_fully_paid'))
                : $this->answer(true, 'success', __('msg_payment_receipt_approved_partially_paid'));
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->answer(false, 'error', __('msg_payment_verification_error') . ': ' . $e->getMessage());
        }
    }

    protected function rejectFeeReceipt(int $id, string $note): array
    {
        $receipt = PaymentReceipt::findOrFail($id);

        if ($receipt->verification_status !== 'pending') {
            return $this->answer(false, 'warning', __('msg_payment_receipt_already_processed'));
        }

        $receipt->update([
            'verification_status' => 'rejected',
            'verification_note' => $note,
            'verified_by' => Auth::id(),
            'verified_at' => now(),
        ]);

        return $this->answer(true, 'info', __('msg_payment_receipt_rejected_admin'));
    }

    protected function approveInstallmentReceipt(int $id, ?string $note, $accountId): array
    {
        $receipt = InstallmentPaymentReceipt::with('installment.paymentPlan.fee.studentEnroll.student')->findOrFail($id);

        if ($receipt->status !== 'pending') {
            return $this->answer(false, 'warning', 'This receipt has already been processed.');
        }

        if (!optional(optional($receipt->installment)->paymentPlan)->isActive()) {
            return $this->answer(false, 'error', optional(optional($receipt->installment)->paymentPlan)->isPending()
                ? __('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.')
                : __('This payment plan is not active, so its instalments cannot take a payment.'));
        }

        try {
            DB::beginTransaction();

            // Record the payment using the installment's recordPayment method with payment account
            $receipt->installment->recordPayment($receipt->amount, [
                'payment_method' => $receipt->payment_method,
                'payment_date' => $receipt->payment_date,
                'note' => $receipt->note,
                'payment_account_id' => $accountId,
            ]);

            if ($accountId) {
                $payment_account = PaymentAccount::findOrFail($accountId);
                $new_balance = $payment_account->current_balance + $receipt->amount;

                $fee = $receipt->installment->paymentPlan->fee;
                $student = $fee->studentEnroll->student ?? null;
                $studentName = $student ? trim($student->first_name . ' ' . $student->last_name) : 'Student';

                $account_transaction = new PaymentAccountTransaction;
                $account_transaction->payment_account_id = $accountId;
                $account_transaction->transaction_type = 'credit'; // Money coming IN
                $account_transaction->amount = $receipt->amount;
                $account_transaction->transaction_date = $receipt->payment_date;
                $account_transaction->title = 'Installment Payment (Verified) - ' . $studentName;
                $account_transaction->description = 'Verified installment payment via receipt #' . $receipt->id . ' - ' . ($fee->category->title ?? 'Fee');
                $account_transaction->payment_method = $receipt->payment_method;
                $account_transaction->reference_type = 'fees';
                $account_transaction->reference_id = $fee->id;
                $account_transaction->balance_after = $new_balance;
                $account_transaction->created_by = Auth::id();
                $account_transaction->save();

                $payment_account->current_balance = $new_balance;
                $payment_account->save();
            }

            $receipt->status = 'approved';
            $receipt->verified_by = Auth::id();
            $receipt->verified_at = now();
            $receipt->verification_note = $note;
            $receipt->save();

            DB::commit();

            return $this->answer(true, 'success', 'Installment payment receipt approved successfully. Payment has been recorded.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->answer(false, 'error', 'Failed to approve receipt: ' . $e->getMessage());
        }
    }

    protected function rejectInstallmentReceipt(int $id, string $note): array
    {
        $receipt = InstallmentPaymentReceipt::findOrFail($id);

        if ($receipt->status !== 'pending') {
            return $this->answer(false, 'warning', 'This receipt has already been processed.');
        }

        $receipt->status = 'rejected';
        $receipt->verified_by = Auth::id();
        $receipt->verified_at = now();
        $receipt->verification_note = $note;
        $receipt->save();

        return $this->answer(true, 'warning', 'Installment payment receipt rejected. Student has been notified.');
    }

    protected function approveMultiPayment(int $id, ?string $note, $accountId): array
    {
        $multiPayment = MultiPayment::with(['student', 'distributions.fee', 'distributions.installment'])->findOrFail($id);

        if ($multiPayment->status !== 'pending') {
            return $this->answer(false, 'warning', 'This multi-payment has already been processed.');
        }

        // None of it is applied while any part would land on a plan whose
        // agreement is still waiting for the Vice Chancellor.
        foreach ($multiPayment->distributions as $distribution) {
            $plan = optional($distribution->installment)->paymentPlan;

            if ((float) $distribution->amount_applied > 0
                && (($plan && !$plan->isActive()) || optional($distribution->fee)->hasPendingPaymentPlan())) {
                return $this->answer(false, 'error', __('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.'));
            }
        }

        try {
            DB::beginTransaction();

            foreach ($multiPayment->distributions as $distribution) {
                if ($distribution->amount_applied <= 0) {
                    continue;
                }

                $fee = $distribution->fee;

                if ($distribution->installment_id && $distribution->installment) {
                    // Payment for a specific installment
                    $installment = $distribution->installment;

                    $installmentPaidBefore = $installment->paid_amount ?? 0;
                    $installmentNewPaid = $installmentPaidBefore + $distribution->amount_applied;
                    $installmentTotal = $installment->amount + ($installment->late_fee ?? 0);

                    if ($installmentNewPaid >= $installmentTotal) {
                        $installmentStatus = 'paid';
                        $installmentPaidAt = now();
                    } elseif ($installmentNewPaid > 0) {
                        $installmentStatus = 'partial';
                        $installmentPaidAt = $installment->paid_at;
                    } else {
                        $installmentStatus = $installment->status;
                        $installmentPaidAt = $installment->paid_at;
                    }

                    $installment->update([
                        'paid_amount' => $installmentNewPaid,
                        'status' => $installmentStatus,
                        'paid_at' => $installmentPaidAt,
                    ]);

                    // Also update the main fee's paid amount
                    $fee->paid_amount = ($fee->paid_amount ?? 0) + $distribution->amount_applied;
                    $feeTotalDue = $fee->fee_amount + $fee->fine_amount - $fee->discount_amount;

                    if ($fee->paid_amount >= $feeTotalDue) {
                        $fee->status = 1; // Fully Paid
                    } elseif ($fee->paid_amount > 0) {
                        $fee->status = 2; // Partially Paid
                    } else {
                        $fee->status = 0; // Unpaid
                    }

                    $fee->update([
                        'status' => $fee->status,
                        'paid_amount' => $fee->paid_amount,
                        'pay_date' => $multiPayment->payment_date,
                        'payment_method' => $multiPayment->payment_method,
                        'payment_account_id' => $accountId,
                        'note' => 'Multi-payment #' . $multiPayment->id . ' - Installment ' . $installment->installment_number . ' - Applied: ' . $distribution->amount_applied,
                        'updated_by' => Auth::id(),
                    ]);

                    // Check if all installments are paid and update payment plan status
                    if ($fee->paymentPlan) {
                        $allInstallmentsPaid = $fee->paymentPlan->installments()
                            ->where('status', '!=', 'paid')
                            ->count() === 0;

                        if ($allInstallmentsPaid) {
                            $fee->paymentPlan->update(['status' => 'completed']);
                            if ($fee->status == 1) {
                                $fee->update(['payment_plan_id' => null]);
                            }
                        }
                    }
                } else {
                    // Regular fee payment (no installment)
                    $newPaidAmount = ($fee->paid_amount ?? 0) + $distribution->amount_applied;
                    $totalDue = $fee->fee_amount + $fee->fine_amount - $fee->discount_amount;

                    if ($newPaidAmount >= $totalDue) {
                        $status = 1; // Fully Paid
                    } elseif ($newPaidAmount > 0) {
                        $status = 2; // Partially Paid
                    } else {
                        $status = 0; // Unpaid
                    }

                    $fee->update([
                        'status' => $status,
                        'paid_amount' => $newPaidAmount,
                        'pay_date' => $multiPayment->payment_date,
                        'payment_method' => $multiPayment->payment_method,
                        'payment_account_id' => $accountId,
                        'note' => 'Multi-payment #' . $multiPayment->id . ' - Applied: ' . $distribution->amount_applied . ' (Balance after: ' . $distribution->balance_after . ')',
                        'updated_by' => Auth::id(),
                    ]);
                }
            }

            $multiPayment->update([
                'status' => 'approved',
                'verified_by' => Auth::id(),
                'verified_at' => now(),
                'admin_note' => $note,
            ]);

            if ($accountId) {
                $payment_account = PaymentAccount::findOrFail($accountId);
                $new_balance = $payment_account->current_balance + $multiPayment->amount_paid;

                $account_transaction = new PaymentAccountTransaction;
                $account_transaction->payment_account_id = $accountId;
                $account_transaction->transaction_type = 'credit';
                $account_transaction->amount = $multiPayment->amount_paid;
                $account_transaction->transaction_date = $multiPayment->payment_date;
                $account_transaction->title = 'Multi-Fee Payment (Verified) - ' . trim($multiPayment->student->first_name . ' ' . $multiPayment->student->last_name);
                $account_transaction->description = 'Verified multi-fee payment #' . $multiPayment->id . ' - ' . $multiPayment->distributions->where('amount_applied', '>', 0)->count() . ' items paid';
                $account_transaction->payment_method = $multiPayment->payment_method;
                $account_transaction->reference_type = 'multi_payments';
                $account_transaction->reference_id = $multiPayment->id;
                $account_transaction->balance_after = $new_balance;
                $account_transaction->created_by = Auth::id();
                $account_transaction->save();

                $payment_account->current_balance = $new_balance;
                $payment_account->save();
            }

            DB::commit();

            return $this->answer(true, 'success', 'Multi-payment approved successfully. All fees and installments have been updated.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->answer(false, 'error', 'Failed to approve multi-payment: ' . $e->getMessage());
        }
    }

    protected function rejectMultiPayment(int $id, string $note): array
    {
        $multiPayment = MultiPayment::findOrFail($id);

        if ($multiPayment->status !== 'pending') {
            return $this->answer(false, 'warning', 'This multi-payment has already been processed.');
        }

        $multiPayment->update([
            'status' => 'rejected',
            'verified_by' => Auth::id(),
            'verified_at' => now(),
            'admin_note' => $note,
        ]);

        return $this->answer(true, 'info', 'Multi-payment rejected. Student has been notified.');
    }
}
