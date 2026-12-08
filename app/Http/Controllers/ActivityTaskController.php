<?php

namespace App\Http\Controllers;

use App\Models\Fee;
use App\Models\Student;
use App\Services\Activity\Tasks\CheckReceipts;
use App\Services\Activity\Tasks\ReceivePayment;
use App\Services\Activity\Tasks\SendReceipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The activity bubble's quick tasks (App\Services\Activity\Tasks): guided
 * steps inside the bubble, each ending on a check screen that is ticked before
 * anything is saved, each saving through the system's own code.
 *
 * Staff: "Receive a student payment" (fees-student-action), "Check payment
 * receipts" (payment-receipt-verify). Students: "Send a payment receipt", on
 * routes under student/manual-payment so the fee middlewares treat it exactly
 * as the upload screen.
 */
class ActivityTaskController extends Controller
{
    protected function staff()
    {
        return Auth::guard('web')->user();
    }

    protected function deny(string $permission)
    {
        abort_unless($this->staff() && $this->staff()->can($permission), 403);
    }

    /* ---- Receive a student payment ------------------------------------ */

    public function paymentStudents(Request $request, ReceivePayment $task)
    {
        $this->deny(ReceivePayment::PERMISSION);

        return response()->json(['students' => $task->students((string) $request->query('q', ''))] + ReceivePayment::choices());
    }

    public function paymentStudent(Student $student, ReceivePayment $task)
    {
        $this->deny(ReceivePayment::PERMISSION);

        return response()->json($task->student($student));
    }

    public function paymentSpread(Request $request, ReceivePayment $task)
    {
        $this->deny(ReceivePayment::PERMISSION);
        $request->validate(['fee_id' => 'required|integer', 'amount' => 'required|numeric|min:0']);

        $fee = Fee::with(['category.discounts', 'category.fines'])->whereIn('status', ['0', '2'])->findOrFail($request->integer('fee_id'));

        return response()->json($task->spread($fee, (float) $request->input('amount')));
    }

    public function paymentSave(Request $request, ReceivePayment $task)
    {
        $this->deny(ReceivePayment::PERMISSION);
        $result = $task->save($this->staff(), $request->all());

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /* ---- Check payment receipts --------------------------------------- */

    public function receipts(CheckReceipts $task)
    {
        $this->deny(CheckReceipts::PERMISSION);

        return response()->json(['queue' => $task->queue(), 'accounts' => CheckReceipts::accounts()]);
    }

    public function receipt(string $type, int $id, CheckReceipts $task)
    {
        $this->deny(CheckReceipts::PERMISSION);
        abort_unless(in_array($type, \App\Services\PaymentReceiptDecision::TYPES, true), 404);

        return response()->json($task->detail($type, $id));
    }

    public function receiptApprove(Request $request, string $type, int $id, CheckReceipts $task)
    {
        $this->deny(CheckReceipts::PERMISSION);
        abort_unless(in_array($type, \App\Services\PaymentReceiptDecision::TYPES, true), 404);
        $request->validate([
            'verification_note' => 'nullable|string|max:1000',
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
            'checked' => 'accepted',
        ], ['checked.accepted' => __('Tick the box to say the money is there.')]);

        $result = $task->approve($type, $id, $request->verification_note, $request->payment_account_id);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    public function receiptReject(Request $request, string $type, int $id, CheckReceipts $task)
    {
        $this->deny(CheckReceipts::PERMISSION);
        abort_unless(in_array($type, \App\Services\PaymentReceiptDecision::TYPES, true), 404);
        $request->validate(['verification_note' => 'required|string|max:1000'], [
            'verification_note.required' => __('Say why, so the student knows what to do.'),
        ]);

        $result = $task->reject($type, $id, $request->verification_note);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /* ---- Students: send a payment receipt ------------------------------ */

    public function studentReceipt(SendReceipt $task)
    {
        $student = Auth::guard('student')->user();
        abort_unless($student, 403);

        return response()->json($task->setup($student));
    }

    public function studentReceiptSend(Request $request, SendReceipt $task)
    {
        $student = Auth::guard('student')->user();
        abort_unless($student, 403);
        $result = $task->send($student, $request);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
