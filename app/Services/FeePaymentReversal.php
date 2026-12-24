<?php

namespace App\Services;

use App\Models\CreditApplication;
use App\Models\Fee;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentReceipt;
use App\Support\FeesPaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Taking back a payment from the fees list.
 *
 * "Unpay" used to set the fee to unpaid and nothing else: the paid amount, the
 * receipt and the money in the cash box all stayed, so the fee read unpaid and
 * paid at once and the next payment came on top of the old one. Now the person
 * picks the payment that was wrong and it is reversed by PaymentReversalService,
 * the same way the receipt screen does it: receipt, fee, credit, cash box,
 * statement and ledger together, or nothing at all.
 *
 * Payments taken before receipts were kept have no receipt to reverse. They are
 * given one first, dated as the fee says, so that they too leave a record.
 */
class FeePaymentReversal
{
    /** The choice that stands for money on the fee with no receipt behind it. */
    public const WITHOUT_RECEIPT = 'none';

    public function __construct(protected PaymentReversalService $reversal)
    {
    }

    /** Why nothing can be taken back from this fee here; null when something can. */
    public function refusal(Fee $fee): ?string
    {
        if ($fee->payment_plan_id) {
            return __('This fee is on a payment plan. Reverse the payment on the plan\'s own page.');
        }
        if ($fee->hasPendingMultiPayment()) {
            return __('A payment for several fees is waiting for approval on this fee. Decide that one first.');
        }
        if ($this->payments($fee)->isEmpty()) {
            return (float) CreditApplication::where('fee_id', $fee->id)->sum('amount_applied') > 0.005
                ? __('This fee was settled with credit from another fee, so there is no payment on it to reverse. Reverse the payment on the fee the money came in on.')
                : __('No payment is recorded on this fee.');
        }

        return null;
    }

    /**
     * The payments standing on this fee, newest first.
     *
     * @return Collection<int, array{key: string, date: ?Carbon, amount: float, method: string, number: ?string, others: int}>
     */
    public function payments(Fee $fee): Collection
    {
        $receipts = $fee->relationLoaded('approvedReceipts') ? $fee->approvedReceipts : $fee->approvedReceipts()->get();

        $rows = $receipts->map(fn (PaymentReceipt $r) => [
            'key' => (string) $r->id,
            'date' => $r->payment_date,
            'amount' => (float) $r->amount,
            'method' => $r->payment_method !== null ? FeesPaymentMethod::label($r->payment_method) : '',
            'number' => $r->receipt_number,
            'others' => $r->payment_group === null ? 0 : PaymentReceipt::where('payment_group', $r->payment_group)
                ->where('fee_id', '!=', $fee->id)->where('verification_status', 'approved')->count(),
        ])->sortByDesc(fn ($r) => [optional($r['date'])->format('Y-m-d'), (int) $r['key']])->values();

        $rest = $this->withoutReceipt($fee);
        if ($rest > 0.5) {
            $rows->push([
                'key' => self::WITHOUT_RECEIPT,
                'date' => $fee->pay_date ? Carbon::parse($fee->pay_date) : null,
                'amount' => $rest,
                'method' => $fee->payment_method !== null ? FeesPaymentMethod::label($fee->payment_method) : '',
                'number' => null,
                'others' => 0,
            ]);
        }

        return $rows;
    }

    /** Cash on the fee that no approved receipt accounts for. */
    protected function withoutReceipt(Fee $fee): float
    {
        return round($fee->cash_received_amount - (float) $fee->approvedReceipts()->sum('amount'), 2);
    }

    /**
     * Reverse the chosen payments, all of them or none.
     *
     * @param  array<int, string>  $keys  receipt ids, or WITHOUT_RECEIPT
     * @return array{ok: bool, message: string}
     */
    public function reverse(Fee $fee, array $keys, string $reason): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));

        try {
            $said = DB::transaction(function () use ($fee, $keys, $reason) {
                $fee = Fee::lockForUpdate()->findOrFail($fee->id);

                if ($why = $this->refusal($fee)) {
                    throw new \DomainException($why);
                }
                $standing = $this->payments($fee)->pluck('key')->all();
                if ($keys === [] || array_diff($keys, $standing) !== []) {
                    throw new \DomainException(__('That payment is no longer on this fee: it may have been reversed already. Open the list again and check.'));
                }

                $said = [];
                foreach ($keys as $key) {
                    $receipt = $key === self::WITHOUT_RECEIPT
                        ? $this->giveReceipt($fee->fresh())
                        : PaymentReceipt::where('fee_id', $fee->id)->findOrFail((int) $key);

                    $result = $this->reversal->reverse($receipt->load('fee'), $reason);
                    if (!$result['reversed']) {
                        throw new \DomainException($result['message']);
                    }
                    $said[] = $result['message'] . ($result['application']
                        ? ' ' . __('Application :no has been returned to draft.', ['no' => $result['application']->registration_no]) : '');
                }

                return $said;
            });
        } catch (\DomainException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        return ['ok' => true, 'message' => implode(' ', $said)];
    }

    /** A receipt for money that never had one, so that its reversal is on record like any other. */
    protected function giveReceipt(Fee $fee): PaymentReceipt
    {
        $amount = $this->withoutReceipt($fee);

        // The cash box is only given back what it was credited with for this fee.
        $moves = PaymentAccountTransaction::where('reference_type', 'fees')->where('reference_id', $fee->id)
            ->where('payment_account_id', $fee->payment_account_id);
        $receipts = (float) $fee->approvedReceipts()->where('payment_account_id', $fee->payment_account_id)->sum('amount');
        $inBox = $fee->payment_account_id
            ? (float) (clone $moves)->where('transaction_type', 'credit')->sum('amount')
                - (float) (clone $moves)->where('transaction_type', 'debit')->sum('amount') - $receipts
            : 0.0;

        return PaymentReceipt::create([
            'fee_id' => $fee->id,
            'student_id' => optional($fee->studentEnroll)->student_id,
            'applicant_id' => $fee->applicant_id,
            'payment_reference' => 'ADMIN-' . date('Ymd') . '-' . $fee->id . '-' . Str::random(4),
            'payment_date' => $fee->pay_date ?: now()->toDateString(),
            'amount' => $amount,
            'payment_method' => $fee->payment_method,
            'verification_status' => 'approved',
            'verified_by' => Auth::guard('web')->id(),
            'verified_at' => now(),
            'payment_account_id' => $inBox >= $amount - 0.5 ? $fee->payment_account_id : null,
            'student_note' => 'Payment recorded before receipts were kept',
            'verification_note' => 'Receipt made so that the payment could be reversed',
        ]);
    }
}
