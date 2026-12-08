<?php

namespace App\Services\Activity\Tasks;

use App\Models\InstallmentPaymentReceipt;
use App\Models\MultiPayment;
use App\Models\PaymentAccount;
use App\Models\PaymentReceipt;
use App\Services\PaymentReceiptDecision;
use App\Support\FeesPaymentMethod;
use App\Support\ReceiptFile;
use App\User;
use Carbon\Carbon;

/**
 * "Check payment receipts", a quick task in the staff activity bubble.
 *
 * The receipts students and applicants sent, oldest first, one at a time: who,
 * for what, how much, the receipt itself beside the figures, and what approving
 * it does to what they owe. Approve says into which account the money came and
 * is read back and ticked before anything is recorded; Refuse says why, and the
 * student sees it. Then the next one.
 *
 * The decision is the Verify payments screen's own
 * (App\Services\PaymentReceiptDecision).
 */
class CheckReceipts
{
    public const PERMISSION = 'payment-receipt-verify';

    public function __construct(protected PaymentReceiptDecision $decision)
    {
    }

    public static function available(?User $user): bool
    {
        return $user && $user->can(self::PERMISSION);
    }

    /** What is waiting, oldest first: a short line for each. */
    public function queue(): array
    {
        $rows = collect();

        foreach (PaymentReceipt::with(['student', 'applicant', 'fee.category'])->where('verification_status', 'pending')->oldest()->limit(50)->get() as $r) {
            $rows->push(['type' => 'fee', 'id' => $r->id, 'who' => $this->name($r->student ?? $r->applicant),
                'what' => optional(optional($r->fee)->category)->title, 'amount' => (float) $r->amount, 'sent' => $r->created_at]);
        }
        foreach (InstallmentPaymentReceipt::with(['student', 'installment.paymentPlan.fee.category'])->where('status', 'pending')->oldest()->limit(50)->get() as $r) {
            $rows->push(['type' => 'installment', 'id' => $r->id, 'who' => $this->name($r->student),
                'what' => __('Payment plan, instalment :n', ['n' => optional($r->installment)->installment_number]), 'amount' => (float) $r->amount, 'sent' => $r->created_at]);
        }
        foreach (MultiPayment::with(['student'])->where('status', 'pending')->oldest()->limit(50)->get() as $r) {
            $rows->push(['type' => 'multi', 'id' => $r->id, 'who' => $this->name($r->student),
                'what' => __('Several fees'), 'amount' => (float) $r->amount_paid, 'sent' => $r->created_at]);
        }

        return $rows->sortBy('sent')->values()->map(function ($r) {
            $r['sent'] = $r['sent'] ? Carbon::parse($r['sent'])->diffForHumans() : null;

            return $r;
        })->all();
    }

    /** One receipt in full: who, what for, the file, and what approving it does. */
    public function detail(string $type, int $id): array
    {
        if ($type === 'fee') {
            $r = PaymentReceipt::with(['student.currentEnroll.program', 'applicant.program', 'fee.category', 'fee.studentEnroll.session', 'fee.studentEnroll.semester', 'fee.resitRequest', 'fee.paymentPlan'])->findOrFail($id);
            $fee = $r->fee;
            $person = $r->student ?? $r->applicant;
            $balance = $fee ? max(0, (float) $fee->fee_amount + (float) $fee->fine_amount - (float) $fee->discount_amount - (float) $fee->paid_amount) : 0;
            $lines = $fee ? [[
                'title' => optional($fee->category)->title,
                'year' => optional(optional($fee->studentEnroll)->session)->title,
                'owed' => round($balance, 2),
                'after' => round($balance - (float) $r->amount, 2),
            ]] : [];
            $warnings = [];
            if ($fee && (float) $r->amount - $balance > 0.005) {
                $warnings[] = __('This is :over more than the fee still needs.', ['over' => \App\Services\Activity\StudentActivity::money((float) $r->amount - $balance)]);
            }
            if ($fee && $fee->hasPendingPaymentPlan()) {
                $warnings[] = __('This fee is on a payment plan waiting for approval: it cannot be approved until the plan is decided.');
            }
            if ($fee && $fee->resitRequest && in_array($fee->resitRequest->workflow_state, ['rejected', 'cancelled', 'declined'], true)) {
                $warnings[] = __('The resit request for this fee was :state: it cannot be approved.', ['state' => __($fee->resitRequest->workflow_state)]);
            }
            $reference = $r->payment_reference;
            $file = $this->file($r->receipt_file, 'payment-receipts');
            $status = $r->verification_status;
            $note = $r->student_note;
            $paid = $r->payment_date;
            $method = $r->payment_method;
            $amount = (float) $r->amount;
        } elseif ($type === 'installment') {
            $r = InstallmentPaymentReceipt::with(['student.currentEnroll.program', 'installment.paymentPlan.fee.category', 'installment.paymentPlan.fee.studentEnroll.session'])->findOrFail($id);
            $inst = $r->installment;
            $fee = optional(optional($inst)->paymentPlan)->fee;
            $person = $r->student;
            $owed = $inst ? max(0, (float) $inst->amount + (float) ($inst->late_fee ?? 0) - (float) ($inst->paid_amount ?? 0)) : 0;
            $lines = [[
                'title' => trim((optional(optional($fee)->category)->title ?? '') . ' · ' . __('instalment :n', ['n' => optional($inst)->installment_number])),
                'year' => optional(optional(optional($fee)->studentEnroll)->session)->title,
                'owed' => round($owed, 2),
                'after' => round($owed - (float) $r->amount, 2),
            ]];
            $warnings = [];
            if (!optional(optional($inst)->paymentPlan)->isActive()) {
                $warnings[] = __('This payment plan is not active, so its instalments cannot take a payment.');
            }
            $reference = null;
            $file = $this->file($r->receipt_file, 'installment-receipts');
            $status = $r->status;
            $note = $r->note;
            $paid = $r->payment_date;
            $method = $r->payment_method;
            $amount = (float) $r->amount;
        } else {
            $r = MultiPayment::with(['student.currentEnroll.program', 'distributions.fee.category', 'distributions.fee.studentEnroll.session', 'distributions.installment'])->findOrFail($id);
            $person = $r->student;
            $lines = $r->distributions->where('amount_applied', '>', 0)->map(fn ($d) => [
                'title' => optional(optional($d->fee)->category)->title . ($d->installment ? ' · ' . __('instalment :n', ['n' => $d->installment->installment_number]) : ''),
                'year' => optional(optional(optional($d->fee)->studentEnroll)->session)->title,
                'owed' => round((float) $d->balance_before, 2),
                'after' => round((float) $d->balance_after, 2),
            ])->values()->all();
            $warnings = [];
            $reference = $r->transaction_id;
            $file = $r->receipt_path ? ['url' => asset('storage/' . $r->receipt_path), 'pdf' => str_ends_with(strtolower($r->receipt_path), '.pdf'), 'missing' => false] : null;
            $status = $r->status;
            $note = $r->admin_note;
            $paid = $r->payment_date;
            $method = $r->payment_method;
            $amount = (float) $r->amount_paid;
        }

        // The same transfer sent twice is the commonest way to be paid once and
        // record it twice: say so when the reference was used before.
        if ($reference) {
            $twin = PaymentReceipt::where('payment_reference', $reference)->where('id', '!=', $type === 'fee' ? $id : 0)
                ->whereIn('verification_status', ['approved', 'pending'])->first();
            if ($twin) {
                $warnings[] = __('The same reference (:ref) is on another receipt (#:id, :state).', ['ref' => $reference, 'id' => $twin->id, 'state' => __($twin->verification_status)]);
            }
        }

        $enrol = optional($person)->currentEnroll;

        return [
            'type' => $type,
            'id' => $id,
            'pending' => $status === 'pending',
            'who' => $this->name($person),
            'ident' => $enrol->matricule ?? ($person->student_id ?? ($person->registration_no ?? null)),
            'programme' => optional(optional($enrol)->program)->title ?? optional(optional($person)->program)->title,
            'applicant' => $type === 'fee' && !$r->student_id,
            'amount' => $amount,
            'method' => FeesPaymentMethod::label($method),
            'paid_on' => $paid ? Carbon::parse($paid)->format('d M Y') : null,
            'sent' => $r->created_at ? $r->created_at->format('d M Y H:i') : null,
            'reference' => $reference,
            'note' => $note,
            'lines' => $lines,
            'warnings' => $warnings,
            'file' => $file,
            'screen' => route('admin.payment-verification.show', [$type, $id]),
        ];
    }

    public static function accounts(): array
    {
        return PaymentAccount::where('status', 1)->orderBy('title')->get(['id', 'title'])
            ->map(fn ($a) => ['id' => $a->id, 'title' => $a->title])->all();
    }

    /** @return array{ok: bool, flash: string, message: string} */
    public function approve(string $type, int $id, ?string $note, $accountId): array
    {
        return $this->decision->approve($type, $id, $note, $accountId ?: null);
    }

    /** @return array{ok: bool, flash: string, message: string} */
    public function reject(string $type, int $id, string $note): array
    {
        return $this->decision->reject($type, $id, $note);
    }

    protected function name($person): string
    {
        return $person ? trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')) : __('Unknown');
    }

    protected function file(?string $name, string $dir): ?array
    {
        if (!trim((string) $name)) {
            return null;
        }
        $found = ReceiptFile::locate($name, $dir);

        return [
            'url' => $found ? asset($found['relative']) : null,
            'pdf' => str_ends_with(strtolower((string) $name), '.pdf'),
            'missing' => !$found,
        ];
    }
}
