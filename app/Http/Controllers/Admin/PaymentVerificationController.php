<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Flasher\Laravel\Facade\Flasher;
use App\Models\PaymentReceipt;
use App\Models\InstallmentPaymentReceipt;
use Illuminate\Http\Request;
use App\Models\Fee;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\MultiPayment;

class PaymentVerificationController extends Controller
{
    protected $title, $route, $view, $path, $access;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->title = trans_choice('module_payment_verification', 1);
        $this->route = 'admin.payment-verification';
        $this->view = 'admin.payment-verification';
        $this->path = 'payment-receipts';
        $this->access = 'payment-receipt';

        $this->middleware('permission:' . $this->access . '-verify', ['only' => ['index', 'show', 'approve', 'reject', 'reverse']]);
    }

    /**
     * Display a listing of payment receipts.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;

        // Get payment type filter (fee or installment)
        $paymentType = $request->input('payment_type', 'all');
        $data['selected_payment_type'] = $paymentType;

        // Build queries for both types
        $feeReceipts = collect();
        $installmentReceipts = collect();
        $multiPayments = collect();

        // Get Fee Payment Receipts
        if ($paymentType === 'all' || $paymentType === 'fee') {
            $feeQuery = PaymentReceipt::with([
                'student',
                'applicant.program',
                'applicant.session',
                'applicant.degreeType',
                'fee.category',
                'fee.studentEnroll.session',
                'fee.studentEnroll.semester',
                'fee.applicant.program',
                'fee.applicant.session',
                'verifier'
            ])->orderBy('created_at', 'desc');

            // Filter by status
            if ($request->filled('status')) {
                $feeQuery->where('verification_status', $request->status);
            } else {
                $data['selected_status'] = 'pending';
                $feeQuery->where('verification_status', 'pending');
            }

            // Filter by date range
            if ($request->filled('date_from')) {
                $feeQuery->whereDate('created_at', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $feeQuery->whereDate('created_at', '<=', $request->date_to);
            }

            // Search by student name, applicant name/reg, or payment reference.
            if ($request->filled('search')) {
                $search = $request->search;
                $feeQuery->where(function ($q) use ($search) {
                    $q->where('payment_reference', 'like', '%' . $search . '%')
                        ->orWhereHas('student', function ($sq) use ($search) {
                            $sq->where('first_name', 'like', '%' . $search . '%')
                                ->orWhere('last_name', 'like', '%' . $search . '%');
                        })
                        ->orWhereHas('applicant', function ($aq) use ($search) {
                            $aq->where('first_name', 'like', '%' . $search . '%')
                                ->orWhere('last_name', 'like', '%' . $search . '%')
                                ->orWhere('registration_no', 'like', '%' . $search . '%')
                                ->orWhere('email', 'like', '%' . $search . '%');
                        });
                });
            }

            $feeReceipts = $feeQuery->get()->map(function($receipt) {
                $receipt->payment_type = 'fee';
                return $receipt;
            });
        }

        // Get Installment Payment Receipts
        if ($paymentType === 'all' || $paymentType === 'installment') {
            $installmentQuery = InstallmentPaymentReceipt::with([
                'student',
                'installment.paymentPlan.fee.category',
                'installment.paymentPlan.fee.studentEnroll.session',
                'installment.paymentPlan.fee.studentEnroll.semester',
                'verifier'
            ])->orderBy('created_at', 'desc');

            // Filter by status
            if ($request->filled('status')) {
                $installmentQuery->where('status', $request->status);
            } else {
                $installmentQuery->where('status', 'pending');
            }

            // Filter by date range
            if ($request->filled('date_from')) {
                $installmentQuery->whereDate('created_at', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $installmentQuery->whereDate('created_at', '<=', $request->date_to);
            }

            // Search by student name
            if ($request->filled('search')) {
                $search = $request->search;
                $installmentQuery->whereHas('student', function ($sq) use ($search) {
                    $sq->where('first_name', 'like', '%' . $search . '%')
                        ->orWhere('last_name', 'like', '%' . $search . '%');
                });
            }

            $installmentReceipts = $installmentQuery->get()->map(function($receipt) {
                $receipt->payment_type = 'installment';
                return $receipt;
            });
        }

        // Get Multi-Payment Receipts
        if ($paymentType === 'all' || $paymentType === 'multi') {
            $multiQuery = MultiPayment::with([
                'student',
                'distributions.fee.category',
                'distributions.fee.studentEnroll.session',
                'distributions.fee.studentEnroll.semester',
                'distributions.installment',
                'verifiedBy'
            ])->orderBy('created_at', 'desc');

            // Filter by status
            if ($request->filled('status')) {
                $multiQuery->where('status', $request->status);
            } else {
                $multiQuery->where('status', 'pending');
            }

            // Filter by date range
            if ($request->filled('date_from')) {
                $multiQuery->whereDate('created_at', '>=', $request->date_from);
            }
            if ($request->filled('date_to')) {
                $multiQuery->whereDate('created_at', '<=', $request->date_to);
            }

            // Search by student name or transaction ID
            if ($request->filled('search')) {
                $search = $request->search;
                $multiQuery->where(function ($q) use ($search) {
                    $q->where('transaction_id', 'like', '%' . $search . '%')
                        ->orWhereHas('student', function ($sq) use ($search) {
                            $sq->where('first_name', 'like', '%' . $search . '%')
                                ->orWhere('last_name', 'like', '%' . $search . '%');
                        });
                });
            }

            $multiPayments = $multiQuery->get()->map(function($receipt) {
                $receipt->payment_type = 'multi';
                return $receipt;
            });
        }

        // Merge and sort by created_at
        $allReceipts = $feeReceipts->merge($installmentReceipts)->merge($multiPayments)
            ->sortByDesc('created_at')
            ->values();

        // Manually paginate
        $perPage = 25;
        $currentPage = $request->input('page', 1);
        $data['rows'] = new \Illuminate\Pagination\LengthAwarePaginator(
            $allReceipts->forPage($currentPage, $perPage),
            $allReceipts->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        // Get statistics
        $data['stats'] = [
            'pending_fee' => PaymentReceipt::where('verification_status', 'pending')->count(),
            'pending_installment' => InstallmentPaymentReceipt::where('status', 'pending')->count(),
            'pending_multi' => MultiPayment::where('status', 'pending')->count(),
            'approved_fee' => PaymentReceipt::where('verification_status', 'approved')->count(),
            'approved_installment' => InstallmentPaymentReceipt::where('status', 'approved')->count(),
            'approved_multi' => MultiPayment::where('status', 'approved')->count(),
            'rejected_fee' => PaymentReceipt::where('verification_status', 'rejected')->count(),
            'rejected_installment' => InstallmentPaymentReceipt::where('status', 'rejected')->count(),
            'rejected_multi' => MultiPayment::where('status', 'rejected')->count(),
        ];

        $data['stats']['pending'] = $data['stats']['pending_fee'] + $data['stats']['pending_installment'] + $data['stats']['pending_multi'];
        $data['stats']['approved'] = $data['stats']['approved_fee'] + $data['stats']['approved_installment'] + $data['stats']['approved_multi'];
        $data['stats']['rejected'] = $data['stats']['rejected_fee'] + $data['stats']['rejected_installment'] + $data['stats']['rejected_multi'];
        $data['stats']['total'] = $data['stats']['pending'] + $data['stats']['approved'] + $data['stats']['rejected'];

        $data['selected_status'] = $request->status ?? 'pending';

        return view($this->view . '.index', $data);
    }

    /**
     * Display the specified payment receipt.
     *
     * @param  string  $type
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($type, $id)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        if ($type === 'fee') {
            $data['row'] = PaymentReceipt::with([
                'student',
                'applicant.program',
                'applicant.session',
                'applicant.degreeType',
                'fee.category',
                'fee.studentEnroll.session',
                'fee.studentEnroll.semester',
                'fee.studentEnroll.program',
                'fee.studentEnroll.section',
                'fee.applicant.program',
                'fee.applicant.session',
                'fee.applicant.degreeType',
                'verifier'
            ])->findOrFail($id);
            $data['payment_type'] = 'fee';
            $data['path'] = 'payment-receipts';
        } elseif ($type === 'installment') {
            $data['row'] = InstallmentPaymentReceipt::with([
                'student',
                'installment.paymentPlan.fee.category',
                'installment.paymentPlan.fee.studentEnroll.session',
                'installment.paymentPlan.fee.studentEnroll.semester',
                'installment.paymentPlan.fee.studentEnroll.program',
                'installment.paymentPlan',
                'verifier'
            ])->findOrFail($id);
            $data['payment_type'] = 'installment';
            $data['path'] = 'installment-receipts';
        } else {
            $data['row'] = MultiPayment::with([
                'student',
                'distributions.fee.category',
                'distributions.fee.studentEnroll.session',
                'distributions.fee.studentEnroll.semester',
                'distributions.fee.studentEnroll.program',
                'distributions.installment',
                'verifiedBy'
            ])->findOrFail($id);
            $data['payment_type'] = 'multi';
            $data['path'] = 'multi-payments';
            
            // Use dedicated multi-payment view
            return view($this->view . '.show-multi', $data);
        }

        return view($this->view . '.show', $data);
    }

    /**
     * Approve a payment receipt.
     *
     * What approving does, for each of the three kinds, lives in
     * App\Services\PaymentReceiptDecision, which the activity bubble's "Check
     * payment receipts" decides through too.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $type
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function approve(Request $request, $type, $id)
    {
        // The menu badge reads a cached count. Dropping it here means the
        // number answers to what this person just did rather than to a
        // two-minute timer, however this method exits.
        \App\Support\PendingVerifications::forget();

        $request->validate([
            'verification_note' => 'nullable|string|max:1000',
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
        ]);

        return $this->decided(app(\App\Services\PaymentReceiptDecision::class)
            ->approve($this->kind($type), (int) $id, $request->verification_note, $request->payment_account_id), $type, (int) $id);
    }

    /**
     * Undo an approved payment that should not have been recorded.
     *
     * Rejection is for a payment that was never accepted; this is for one that
     * was, and moved money through the fee, the payment account, the ledger and
     * — for an admission fee — the application's own status. All of that is put
     * back together, in one transaction, by PaymentReversalService.
     */
    public function reverse(Request $request, $type, $id)
    {
        $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $receipt = PaymentReceipt::with('fee')->findOrFail($id);
        $service = app(\App\Services\PaymentReversalService::class);

        $result = $service->reverse($receipt, trim($request->input('reason')));

        if (!$result['reversed']) {
            Flasher::addError($result['message'], __('msg_error'));

            return redirect()->back();
        }

        $message = $result['message'];
        if ($result['application']) {
            $message .= ' ' . __('Application :no has been returned to draft.', [
                'no' => $result['application']->registration_no,
            ]);
        }

        Flasher::addSuccess($message, __('msg_success'));

        return redirect()->route($this->route . '.index');
    }

    /**
     * Reject a payment receipt.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $type
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function reject(Request $request, $type, $id)
    {
        // The menu badge reads a cached count. Dropping it here means the
        // number answers to what this person just did rather than to a
        // two-minute timer, however this method exits.
        \App\Support\PendingVerifications::forget();

        $request->validate([
            'verification_note' => 'required|string|max:1000',
        ]);

        return $this->decided(app(\App\Services\PaymentReceiptDecision::class)
            ->reject($this->kind($type), (int) $id, $request->verification_note), $type, (int) $id);
    }

    /** The routes take any word; anything but fee or installment always meant a multi-payment. */
    protected function kind($type): string
    {
        return in_array($type, ['fee', 'installment'], true) ? $type : 'multi';
    }

    /** The decision's message as the screen always showed it: back to the list once done, else where it was. */
    protected function decided(array $result, $type, int $id)
    {
        $flash = ['success' => 'addSuccess', 'info' => 'addInfo', 'warning' => 'addWarning'][$result['flash']] ?? 'addError';
        Flasher::$flash($result['message']);

        if (!$result['ok']) {
            return redirect()->back();
        }

        // Offered on the list that follows; nothing is sent unless they press it.
        return redirect()->route($this->route . '.index')->with('wa_offer', [
            'kind' => 'answer-' . $this->kind($type), 'id' => $id,
        ]);
    }
}
