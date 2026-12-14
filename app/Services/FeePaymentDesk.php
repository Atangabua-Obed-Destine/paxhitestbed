<?php

namespace App\Services;

use App\Models\DefaultAccountMapping;
use App\Models\Fee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Taking a student's payment at the bursary: the Pay screen's save.
 *
 * Lifted unchanged out of FeesStudentController::pay() so that the Pay screen
 * and the activity bubble's "Receive a student payment" record money the one
 * same way: the same refusals, the same spread across the student's
 * instalments (FeePaymentDistribution), each part written by FeePaymentRecorder,
 * and money beyond every instalment held as credit only when the bursar has
 * said so. Two copies of this would drift, and a payment recorded almost like
 * another is the kind of fault only an audit finds.
 *
 * It answers instead of flashing: the controller turns the answer into the
 * messages and the redirect it always gave, the bubble into JSON.
 */
class FeePaymentDesk
{
    public function __construct(
        protected FeePaymentRecorder $recorder,
        protected FeePaymentDistribution $distributor
    ) {
    }

    /**
     * Why this fee cannot take a payment of this amount at all, or null.
     */
    public function refusal(Fee $fee, float $amount): ?string
    {
        // A fee held by a payment plan agreement is paid through its plan, and
        // while the agreement awaits approval, not at all.
        if ($fee->hasPendingPaymentPlan()) {
            return __('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.');
        }

        if ($fee->hasActivePaymentPlan()) {
            return 'This fee is currently under an active payment plan. Direct payment is not allowed. Please use the payment plan to make installment payments.';
        }

        // Resit fees require full payment - no partial payments allowed.
        $fee->loadMissing('resitRequest');
        if ($fee->resitRequest && $amount < $fee->remaining_balance) {
            return __('Partial payment is not allowed for resit fees. You must pay the full remaining balance.');
        }

        // The year's First Instalment is paid before its Second.
        if ($why = app(InstalmentOrder::class)->refusal($fee)) {
            return $why;
        }

        return null;
    }

    /**
     * The fee types among these fees that have no active account mapping:
     * money taken on them is recorded on the fee but never reaches the books
     * (FeeLedgerPosting skips it). SAHIK's First Installment went unmapped for
     * three months that way, 15.8 million unposted, because nothing said so.
     *
     * @param iterable<int> $feeIds
     * @return array<int, string> category titles
     */
    public static function unmappedTypes(iterable $feeIds): array
    {
        $ids = collect($feeIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $mapped = DefaultAccountMapping::where('mapping_type', 'fee_category')->where('status', 'active')
            ->pluck('category_id')->map(fn ($id) => (int) $id)->all();

        return Fee::with('category')->whereIn('id', $ids)->get()
            ->reject(fn (Fee $f) => in_array((int) $f->category_id, $mapped, true))
            ->map(fn (Fee $f) => optional($f->category)->title ?? ('#' . $f->category_id))
            ->unique()->values()->all();
    }

    /** What the bursar is told when unmappedTypes() is not empty. */
    public static function unmappedWarning(array $types): string
    {
        return __('This payment is recorded on the student\'s fees, but it is not in the accounting books: the fee type ":types" has no account mapping. Ask the accountant to map it under Accounting → Transaction Mappings, then post what is waiting from Accounting → Ledger health.', [
            'types' => implode('", "', $types),
        ]);
    }

    /**
     * Record the payment.
     *
     * $input carries what the Pay form sends: paid_amount, pay_date,
     * payment_method, payment_account_id, note, allow_overpayment,
     * allow_leftover_credit and, when the bursar moved money between the
     * instalments, allocation (fee_id, applied).
     *
     * @return array{ok: bool, error?: string, legs?: array, applied?: array<int, string>, credit?: float, credit_id?: int|null, fee?: Fee}
     */
    public function take(Fee $fee, array $input, int $userId): array
    {
        $new_payment = $input['paid_amount'];

        if ($refusal = $this->refusal($fee, (float) $new_payment)) {
            return ['ok' => false, 'error' => $refusal];
        }

        $discount_amount = $this->recorder->discountFor($fee);
        $fine_amount = $this->recorder->fineFor($fee);
        $net_amount = $this->recorder->netAmount($fee, $discount_amount, $fine_amount);

        DB::beginTransaction();

        try {
            $current_paid = $fee->paid_amount ?? 0;
            $total_paid = $current_paid + $new_payment;

            // Whether money beyond this fee's balance may be taken at all.
            $allow_overpayment = ($input['allow_overpayment'] ?? null) == '1';

            if ($total_paid > $net_amount && !$allow_overpayment) {
                DB::rollBack();

                return ['ok' => false, 'error' => __('overpayment_not_allowed')];
            }

            // Students here pay toward the year, not toward an instalment, so
            // more than this fee's balance is carried onto the student's other
            // instalments now rather than booked as credit to apply later.
            if (!empty($input['allocation'])) {
                // The bursar moved money between the instalments themselves.
                // Taken as submitted, then checked again below - never trusted.
                $legs = collect($input['allocation'])
                    ->map(fn ($leg) => [
                        'fee_id' => (int) ($leg['fee_id'] ?? 0),
                        'applied' => round((float) ($leg['applied'] ?? 0), 2),
                    ])
                    ->filter(fn ($leg) => $leg['applied'] > 0.005)
                    ->values()
                    ->all();

                $leftover = round($new_payment - collect($legs)->sum('applied'), 2);
            } else {
                $proposal = $this->distributor->propose($fee, (float) $new_payment);
                $legs = $proposal['legs'];
                $leftover = $proposal['leftover'];
            }

            $refusals = $this->distributor->blockers($fee, $legs, (float) $new_payment);

            if ($refusals !== []) {
                DB::rollBack();

                return ['ok' => false, 'error' => implode(' ', $refusals)];
            }

            // Money beyond every instalment the student owes is a genuine
            // prepayment. It still becomes credit, but never by accident.
            if ($leftover > 0.005 && ($input['allow_leftover_credit'] ?? null) != '1') {
                DB::rollBack();

                return ['ok' => false, 'error' => __('leftover_needs_confirmation', [
                    'amount' => number_format($leftover, 2),
                ])];
            }

            // One handover, several receipts, tied together by the group.
            $paymentGroup = count($legs) > 1 ? (string) Str::uuid() : null;

            $paymentData = [
                'pay_date' => $input['pay_date'],
                'payment_method' => $input['payment_method'],
                'payment_account_id' => $input['payment_account_id'] ?? null,
                'note' => $input['note'] ?? null,
                'user_id' => $userId,
                'payment_group' => $paymentGroup,
            ];

            $applied = [];

            foreach ($legs as $leg) {
                // Re-read each one inside the transaction: the figures the
                // browser had are not the figures money is moved against.
                $target = $leg['fee_id'] === $fee->id
                    ? $fee
                    : Fee::with(['category', 'studentEnroll.student'])->findOrFail($leg['fee_id']);

                $this->recorder->record($target, (float) $leg['applied'], $paymentData);

                $applied[] = ($target->category->title ?? __('field_fees')) . ' '
                    . number_format($leg['applied'], 2);
            }

            // Only what is left once every instalment is settled becomes credit.
            $overpayment_amount = $leftover > 0.005 ? round($leftover, 2) : 0;
            $creditId = null;

            if ($overpayment_amount > 0) {
                // Beyond every instalment: never added to a fee's paid amount,
                // so it is cash received in advance, posted as such (419).
                $credit = app(StudentCreditService::class)->createPrepayment(
                    $fee,
                    $overpayment_amount,
                    [
                        'pay_date' => $input['pay_date'],
                        'payment_method' => $input['payment_method'],
                        'payment_account_id' => $input['payment_account_id'] ?? null,
                    ],
                    $userId
                );
                $creditId = $credit->id;

                $fee->note = ($fee->note ? $fee->note . ' | ' : '') .
                    'Overpayment of ' . number_format($overpayment_amount, 2) . " credited (Credit ID: {$credit->id})";
                $fee->save();
            }

            DB::commit();

            return [
                'ok' => true,
                'legs' => $legs,
                'applied' => $applied,
                'credit' => (float) $overpayment_amount,
                'credit_id' => $creditId,
                'fee' => $fee,
                'unposted' => self::unmappedTypes(array_column($legs, 'fee_id')),
            ];
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }
}
