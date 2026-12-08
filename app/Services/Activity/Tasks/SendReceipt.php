<?php

namespace App\Services\Activity\Tasks;

use App\Models\Fee;
use App\Models\PaymentReceipt;
use App\Models\Student;
use App\Services\PlatformFeeAccess;
use App\Services\StudentReceiptSubmission;
use App\Support\FeesPaymentMethod;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "Send a payment receipt", a quick task in the student activity bubble.
 *
 * For the student who paid at the bank or by Mobile Money: which fee it was
 * for, how much and how (with the transaction reference), a photo of the
 * receipt taken there and then, read back and ticked, sent. The bursary
 * checks it; the student sees the answer in the bubble.
 *
 * Sent through the fees screen's own upload
 * (App\Services\StudentReceiptSubmission): the same refusals, the same file
 * in the same place, the same receipt waiting for the bursary.
 */
class SendReceipt
{
    /** The methods the upload screen offers a student. */
    public const METHODS = [2, 3, 4, 5, 6];

    public function __construct(protected StudentReceiptSubmission $submission)
    {
    }

    /** Only where the fees screen itself would let them in. */
    public static function available(?Student $student): bool
    {
        if (!$student) {
            return false;
        }
        try {
            if (!app(PlatformFeeAccess::class)->grantsAccess($student)) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        return Fee::whereHas('studentEnroll', fn ($q) => $q->where('student_id', $student->id))
            ->whereIn('status', [0, 2])->exists();
    }

    /** Their fees, each with whether a receipt can be sent for it now, and why not. */
    public function setup(Student $student): array
    {
        $fees = Fee::with(['category', 'studentEnroll.session', 'studentEnroll.semester', 'resitRequest', 'paymentPlan'])
            ->whereHas('studentEnroll', fn ($q) => $q->where('student_id', $student->id))
            ->whereIn('status', [0, 2])
            ->orderBy('due_date')->orderBy('id')
            ->get();

        $rows = [];
        foreach ($fees as $fee) {
            $balance = round((float) $fee->remaining_balance, 2);
            if ($balance <= 0.005) {
                continue;
            }
            $refusal = $this->submission->refusal($student, $fee, $balance);
            $pending = $refusal && $refusal['go'] === 'show';
            $rows[] = [
                'id' => $fee->id,
                'title' => optional($fee->category)->title ?? __('Fee'),
                'year' => optional(optional($fee->studentEnroll)->session)->title,
                'due' => $fee->due_date ? Carbon::parse($fee->due_date)->format('d M Y') : null,
                'overdue' => $fee->due_date && Carbon::parse($fee->due_date)->lt(today()),
                'balance' => $balance,
                'full_only' => (bool) $fee->resitRequest,
                // A refusal at the full balance is about the fee itself, not the amount.
                'blocked' => $refusal && !$pending ? $refusal['message'] : null,
                'pending' => $pending ? __('A receipt for this fee is already waiting for the bursary.') : null,
                'pending_url' => $pending ? route('student.manual-payment.show', $refusal['receipt_id']) : null,
            ];
        }

        return [
            'fees' => $rows,
            'methods' => collect(self::METHODS)->map(fn ($m) => ['value' => $m, 'label' => FeesPaymentMethod::label($m)])->all(),
            'today' => today()->format('Y-m-d'),
            'recent' => PaymentReceipt::with('fee.category')->where('student_id', $student->id)->latest()->limit(3)->get()->map(fn ($r) => [
                'what' => optional(optional($r->fee)->category)->title,
                'amount' => (float) $r->amount,
                'state' => $r->verification_status,
                'note' => $r->verification_status === 'rejected' ? $r->verification_note : null,
                'url' => route('student.manual-payment.show', $r->id),
            ])->all(),
        ];
    }

    /** @return array{ok: bool, message: string, url?: string} */
    public function send(Student $student, Request $request): array
    {
        $v = Validator::make($request->all(), [
            'fee_id' => 'required|exists:fees,id',
            'receipt_file' => 'required|file|mimes:jpeg,jpg,png,pdf|max:5120',
            'payment_reference' => 'nullable|string|max:255',
            'payment_date' => 'required|date|before_or_equal:today',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'required|integer|in:' . implode(',', self::METHODS),
            'student_note' => 'nullable|string|max:1000',
            'checked' => 'accepted',
        ], [
            'checked.accepted' => __('Tick the box to say the receipt and the amount are right.'),
            'receipt_file.required' => __('Add a photo or PDF of the receipt.'),
        ], [
            'receipt_file' => __('the receipt'),
        ]);

        if ($v->fails()) {
            return ['ok' => false, 'message' => $v->errors()->first()];
        }

        try {
            $result = $this->submission->submit($student, $request);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ['ok' => false, 'message' => __('This fee no longer takes a receipt: it may have been paid. Start again.')];
        }

        return [
            'ok' => $result['ok'],
            'message' => $result['message'],
            'url' => isset($result['receipt_id']) ? route('student.manual-payment.show', $result['receipt_id']) : null,
        ];
    }
}
