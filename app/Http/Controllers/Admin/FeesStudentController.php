<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Support\Facades\DB;
use App\Models\StudentEnroll;
use Illuminate\Http\Request;
use App\Services\FeePaymentRecorder;
use App\Services\FeePaymentDistribution;
use App\Models\PrintSetting;
use App\Models\FeesCategory;
use App\Models\Transaction;
use Illuminate\Support\Str;
use App\Models\Semester;
use App\Models\Faculty;
use App\Services\StaffAssignmentService;
use App\Models\Session;
use App\Models\Program;
use App\Models\Section;
use App\Models\Fee;
use Carbon\Carbon;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\PaymentReceipt;
use App\Models\SubjectMarking;
use App\Exports\FeeReportExport;
use App\Services\FeeReport;
use App\Services\LetterheadService;
use App\Support\FeeReportFilter;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

class FeesStudentController extends Controller
{
    protected $title, $route, $view, $path, $access;
    
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title = trans_choice('module_fees_due', 1);
        $this->route = 'admin.fees-student';
        $this->view = 'admin.fees-student';
        $this->path = 'student';
        $this->access = 'fees-student';


        $this->middleware('permission:'.$this->access.'-due', ['only' => ['index']]);
        $this->middleware('permission:'.$this->access.'-quick-assign', ['only' => ['quickAssign','quickAssignStore']]);
        $this->middleware('permission:'.$this->access.'-quick-received', ['only' => ['quickReceived','quickReceivedStore']]);
        $this->middleware('permission:'.$this->access.'-action', ['only' => ['index','pay','unpay','cancel','splitPreview']]);
        $this->middleware('permission:'.$this->access.'-report', ['only' => ['report', 'reportPdf', 'reportExcel']]);
        // The two exports are granted exactly as the screen is -- report AND
        // print, both. Granting them on '-report' alone would let somebody who
        // cannot open the screen download the whole register from it.
        $this->middleware('permission:'.$this->access.'-print', ['only' => ['report','print','multiPrint','reportPdf','reportExcel']]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        if(!empty($request->faculty) || $request->faculty != null){
            $data['selected_faculty'] = $faculty = $request->faculty;
        }
        else{
            $data['selected_faculty'] = $faculty = '0';
        }

        if(!empty($request->program) || $request->program != null){
            $data['selected_program'] = $program = $request->program;
        }
        else{
            $data['selected_program'] = $program = '0';
        }

        if(!empty($request->session) || $request->session != null){
            $data['selected_session'] = $session = $request->session;
        }
        else{
            $data['selected_session'] = $session = '0';
        }

        if(!empty($request->semester) || $request->semester != null){
            $data['selected_semester'] = $semester = $request->semester;
        }
        else{
            $data['selected_semester'] = $semester = '0';
        }

        if(!empty($request->section) || $request->section != null){
            $data['selected_section'] = $section = $request->section;
        }
        else{
            $data['selected_section'] = $section = '0';
        }

        if(!empty($request->category) || $request->category != null){
            $data['selected_category'] = $category = $request->category;
        }
        else{
            $data['selected_category'] = $category = '0';
        }

        if(!empty($request->student_id) || $request->student_id != null){
            $data['selected_student_id'] = $student_id = $request->student_id;
        }
        else{
            $data['selected_student_id'] = $student_id = null;
        }

        if(!empty($request->payment_status) || $request->payment_status != null){
            $data['selected_payment_status'] = $payment_status = $request->payment_status;
        }
        else{
            $data['selected_payment_status'] = $payment_status = 'all';
        }


        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['categories'] = FeesCategory::where('status', '1')->orderBy('title', 'asc')->get();
        $data['print'] = PrintSetting::where('slug', 'fees-receipt')->first();


        // Filter Search
        if(!empty($request->faculty) && $request->faculty != '0'){
        $data['programs'] = Program::where('faculty_id', $faculty)->where('status', '1')->orderBy('title', 'asc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $sessions = Session::where('status', 1);
        $sessions->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['sessions'] = $sessions->orderBy('id', 'desc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $semesters = Semester::where('status', 1);
        $semesters->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['semesters'] = $semesters->orderBy('id', 'asc')->get();}

        if(!empty($request->program) && $request->program != '0' && !empty($request->semester) && $request->semester != '0'){
        $sections = Section::where('status', 1);
        $sections->with('semesterPrograms')->whereHas('semesterPrograms', function ($query) use ($program, $semester){
            $query->where('program_id', $program);
            $query->where('semester_id', $semester);
        });
        $data['sections'] = $sections->orderBy('title', 'asc')->get();}



        if(isset($request->faculty) || isset($request->program) || isset($request->session) || isset($request->semester) || isset($request->section) || isset($request->category) || isset($request->student_id)){
            // Filter Fees - Include unpaid and partially paid
            $fees = Fee::with(['studentEnroll.student', 'studentEnroll.session', 'studentEnroll.semester', 'studentEnroll.program', 'category', 'approvedReceipts', 'paymentPlan']);
            
            // Payment status filter
            if($payment_status == '0'){
                $fees->where('status', 0); // Unpaid only
            } elseif($payment_status == '2'){
                $fees->where('status', 2); // Partially paid only
            } else {
                $fees->whereIn('status', [0, 2]); // All fees due (unpaid + partially paid)
            }

            if(!empty($request->faculty) || !empty($request->program) || !empty($request->session) || !empty($request->semester) || !empty($request->section)){
                $fees->whereHas('studentEnroll.program', function ($query) use ($faculty){
                    if($faculty != 0){
                    $query->where('faculty_id', $faculty);
                    }
                });

                $fees->whereHas('studentEnroll', function ($query) use ($program, $session, $semester, $section){
                    if($program != 0){
                    $query->where('program_id', $program);
                    }
                    if($session != 0){
                    $query->where('session_id', $session);
                    }
                    if($semester != 0){
                    $query->where('semester_id', $semester);
                    }
                    if($section != 0){
                    $query->where('section_id', $section);
                    }
                });
            }
            if($category != 0){
                $fees->where('category_id', $category);
            }
            if(!empty($request->student_id)){
                $fees->whereHas('studentEnroll', function ($query) use ($student_id){
                    if($student_id != 0){
                        $query->where('matricule', 'LIKE', '%'.$student_id.'%')
                              ->orWhereHas('student', function($q) use ($student_id) {
                                  $q->where('student_id', 'LIKE', '%'.$student_id.'%');
                              });
                    }
                });
            }

            $fees->whereHas('studentEnroll.student', function ($query){
                $query->orderBy('matricule', 'asc');
            });

            $rows = $fees->orderBy('due_date', 'asc')->orderBy('id', 'desc')->get();
            $data['rows'] = $rows->sortBy(function($row){
                return $row->studentEnroll->matricule ?? $row->studentEnroll->student->student_id;
            });
            
            // Calculate statistics
            $all_due_fees = clone $fees;
            $all_due_fees = $all_due_fees->get();
            
            $data['stats'] = [
                'total_fees' => $all_due_fees->count(),
                'unpaid_count' => $all_due_fees->where('status', 0)->count(),
                'partially_paid_count' => $all_due_fees->where('status', 2)->count(),
                'total_amount_due' => $all_due_fees->sum(function($fee) {
                    return $fee->total_amount;
                }),
                // Cap per-fee paid at total_amount so overpayments (extracted as
                // StudentCredits) are not double-counted in the per-student summary.
                'total_paid' => $all_due_fees->sum(function($fee) {
                    return min((float) $fee->paid_amount, (float) $fee->total_amount);
                }),
                'total_remaining' => $all_due_fees->sum(function($fee) {
                    return max(0, (float) $fee->remaining_balance);
                }),
            ];
        }


        return view($this->view.'.index', $data);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function pay(Request $request)
    {
        // Field Validation
        $request->validate([
            'pay_date' => 'required|date|before_or_equal:today',
            'payment_method' => 'required',
            'paid_amount' => 'required|numeric|min:0.01',
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
        ]);


        $fee = Fee::find($request->fee_id);

        if (!$fee) {
            Flasher::addError(__('fee_not_found'));
            return redirect()->back();
        }

        // A fee held by a payment plan agreement is paid through its plan —
        // and while the agreement awaits approval, not at all.
        if ($fee->hasPendingPaymentPlan()) {
            Flasher::addError(__('This fee is on a payment plan agreement that is awaiting the Vice Chancellor\'s approval. No payment can be taken on it until it is approved or rejected.'));
            return redirect()->back();
        }

        if ($fee->hasActivePaymentPlan()) {
            Flasher::addError('This fee is currently under an active payment plan. Direct payment is not allowed. Please use the payment plan to make installment payments.');
            return redirect()->back();
        }

        // Resit fees require full payment - no partial payments allowed
        $fee->load('resitRequest');
        if ($fee->resitRequest) {
            $remainingBalance = $fee->remaining_balance;
            if ($request->paid_amount < $remainingBalance) {
                Flasher::addError(__('Partial payment is not allowed for resit fees. You must pay the full remaining balance.'));
                return redirect()->back();
            }
        }

        // The discount, the fine and the write itself all live in
        // FeePaymentRecorder now. They were lifted out of here unchanged so that
        // a payment spread across a student's instalments records each leg
        // EXACTLY as an ordinary payment is recorded - two copies of this
        // sequence would drift, and a leg recorded almost-like a payment is the
        // kind of fault only an audit finds.
        $recorder = app(FeePaymentRecorder::class);

        $discount_amount = $recorder->discountFor($fee);
        $fine_amount = $recorder->fineFor($fee);
        $net_amount = $recorder->netAmount($fee, $discount_amount, $fine_amount);

        DB::beginTransaction();

        try {
            $current_paid = $fee->paid_amount ?? 0;
            $new_payment = $request->paid_amount;
            $total_paid = $current_paid + $new_payment;

            // Whether money beyond this fee's balance may be taken at all, and
            // what becomes of it, stays here: it is policy, and it differs
            // between a single payment and a distributed one.
            $overpayment_amount = 0;
            $allow_overpayment = $request->allow_overpayment == '1';

            if ($total_paid > $net_amount) {
                if (!$allow_overpayment) {
                    DB::rollBack();
                    Flasher::addError(__('overpayment_not_allowed'));
                    return redirect()->back();
                }

            }

            // Where the money actually goes.
            //
            // Students here pay toward the year, not toward an instalment, so
            // more than this fee's balance is the ordinary case rather than a
            // mistake. Rather than booking the excess as credit for somebody to
            // apply by hand later - which is what overstated the ledger - it is
            // carried onto the student's other instalments now.
            $distributor = app(FeePaymentDistribution::class);

            if ($request->filled('allocation')) {
                // The bursar moved money between the instalments themselves.
                // Taken as submitted, then checked again below - never trusted.
                $legs = collect($request->input('allocation'))
                    ->map(fn ($leg) => [
                        'fee_id' => (int) ($leg['fee_id'] ?? 0),
                        'applied' => round((float) ($leg['applied'] ?? 0), 2),
                    ])
                    ->filter(fn ($leg) => $leg['applied'] > 0.005)
                    ->values()
                    ->all();

                $leftover = round($new_payment - collect($legs)->sum('applied'), 2);
            } else {
                $proposal = $distributor->propose($fee, (float) $new_payment);
                $legs = $proposal['legs'];
                $leftover = $proposal['leftover'];
            }

            $refusals = $distributor->blockers($fee, $legs, (float) $new_payment);

            if ($refusals !== []) {
                DB::rollBack();
                Flasher::addError(implode(' ', $refusals));
                return redirect()->back();
            }

            // Money beyond every instalment the student owes is a genuine
            // prepayment. It still becomes credit, as it always did, but never
            // by accident: the bursar has to say so deliberately.
            if ($leftover > 0.005 && $request->allow_leftover_credit != '1') {
                DB::rollBack();
                Flasher::addError(__('leftover_needs_confirmation', [
                    'amount' => number_format($leftover, 2),
                ]));
                return redirect()->back();
            }

            // One handover, several receipts. The group ties them together so a
            // receipt can show every instalment this payment settled.
            $paymentGroup = count($legs) > 1 ? (string) Str::uuid() : null;

            $paymentData = [
                'pay_date' => $request->pay_date,
                'payment_method' => $request->payment_method,
                'payment_account_id' => $request->payment_account_id,
                'note' => $request->note,
                'user_id' => Auth::guard('web')->user()->id,
                'payment_group' => $paymentGroup,
            ];

            $applied = [];

            foreach ($legs as $leg) {
                // Re-read each one inside the transaction: the figures the
                // browser had are not the figures money is moved against.
                $target = $leg['fee_id'] === $fee->id
                    ? $fee
                    : Fee::with(['category', 'studentEnroll.student'])->findOrFail($leg['fee_id']);

                $recorder->record($target, (float) $leg['applied'], $paymentData);

                $applied[] = ($target->category->title ?? __('field_fees')) . ' '
                    . number_format($leg['applied'], 2);
            }

            if (count($legs) > 1) {
                Flasher::addSuccess(__('Payment split across :count fees: :detail', [
                    'count' => count($legs),
                    'detail' => implode(', ', $applied),
                ]), __('msg_success'));
            }

            // Only what is left once every instalment is settled becomes credit.
            $overpayment_amount = $leftover > 0.005 ? round($leftover, 2) : 0;

            // Handle overpayment - create student credit
            if ($overpayment_amount > 0) {
                $creditService = app(\App\Services\StudentCreditService::class);
                // Beyond every instalment: never added to a fee's paid amount,
                // so it is cash received in advance, posted as such (419).
                $credit = $creditService->createPrepayment(
                    $fee,
                    $overpayment_amount,
                    [
                        'pay_date' => $request->pay_date,
                        'payment_method' => $request->payment_method,
                        'payment_account_id' => $request->payment_account_id,
                    ],
                    Auth::guard('web')->user()->id
                );

                // Add note about credit created
                $fee->note = ($fee->note ? $fee->note . ' | ' : '') .
                    "Overpayment of " . number_format($overpayment_amount, 2) . " credited (Credit ID: {$credit->id})";
                $fee->save();

                Flasher::addInfo(__('overpayment_credit_created', ['amount' => number_format($overpayment_amount, 2)]));
            }

            DB::commit();

            Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

            /*
             * Straight to the receipt, the way the admission walk-in payment
             * already does it.
             *
             * This used to redirect back and flash a `receipt` id, which the
             * LIST then turned into PopupWin() — window.open() from a
             * page-load script. Browsers only allow that from inside a user
             * gesture, so it was blocked and nothing opened; and the REPORT
             * never carried the block at all, so paying from there flashed an
             * id that nothing read. Either way the Bursar recorded money and
             * got no receipt.
             *
             * A redirect cannot be blocked. The receipt's own Back link runs
             * off url()->previous(), which is the filtered screen the payment
             * was made from, so their place is kept.
             */
            if (in_array((int) $fee->status, [1, 2], true) || $fee->payment_plan_id) {
                return redirect()->route($this->route . '.print', ['id' => $fee->id]);
            }

            return redirect()->back();
            
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Fee payment error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            Flasher::addError(__('msg_updated_error'), __('msg_error'));
            return redirect()->back();
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function unpay(Request $request, $id)
    {
        try{

            DB::beginTransaction();
            // Update Data
            $fee = Fee::findOrFail($id);
            $fee->pay_date = null;
            $fee->payment_method = null;
            $fee->note = $request->note;
            $fee->status = '0';
            $fee->updated_by = Auth::guard('web')->user()->id;
            $fee->save();


            // Transaction
            $transaction = new Transaction;
            $transaction->transaction_id = Str::random(16);
            $transaction->amount = $fee->paid_amount;
            $transaction->type = '2';
            $transaction->created_by = Auth::guard('web')->user()->id;
            $fee->studentEnroll->student->transactions()->save($transaction);
            DB::commit();


            Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

            return redirect()->back();
        }
        catch(\Exception $e){

            Flasher::addError(__('msg_updated_error'), __('msg_error'));

            return redirect()->back();
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function cancel(Request $request, $id)
    {
        /*
         * Cancelling used to set status 2 ("partially paid") and clear the pay
         * date. An unpaid fee then stayed owed, so the cancel did nothing; a
         * part-paid one kept its paid amount while the cleared date made the
         * ledger reverse its cash. A cancelled fee is status 3: it bills
         * nothing (FeeAccrual reverses its billing) and owes nothing.
         *
         * A fee holding money is not cancelled: its payment has to be reversed
         * first, so the cash is taken off the books deliberately, not as a side
         * effect.
         */
        $fee = Fee::findOrFail($id);

        if ((int) $fee->status === 3) {
            Flasher::addError(__('This fee is already cancelled.'), __('msg_error'));

            return redirect()->back();
        }
        $creditIn = (float) DB::table('credit_applications')->where('fee_id', $fee->id)->sum('amount_applied');
        if ((float) $fee->paid_amount > 0.005 || $creditIn > 0.005) {
            Flasher::addError(__('This fee has :amount paid on it. Reverse the payment first, then cancel the fee.', [
                'amount' => number_format(max((float) $fee->paid_amount, $creditIn), 2),
            ]), __('msg_error'));

            return redirect()->back();
        }
        if ($fee->payment_plan_id) {
            Flasher::addError(__('This fee is on a payment plan. Cancel the plan first.'), __('msg_error'));

            return redirect()->back();
        }

        $fee->status = '3';
        $note = trim((string) $request->note);
        $fee->note = trim(($fee->note ? $fee->note . ' ' : '') . 'Cancelled by ' . trim(Auth::guard('web')->user()->first_name . ' ' . Auth::guard('web')->user()->last_name) . ' on ' . now()->format('Y-m-d') . ($note !== '' ? ': ' . $note : '.'));
        $fee->updated_by = Auth::guard('web')->user()->id;
        $fee->save();

        Flasher::addSuccess(__('Fee cancelled. It no longer counts as owed.'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function report(Request $request)
    {
        //
        $data['title'] = trans_choice('module_fees_report', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        // One answer to "which fees match this form?", shared with the report
        // screen, the PDF and the workbook. See App\Support\FeeReportFilter:
        // written three times, the three would drift apart the first time
        // somebody added a filter to one of them.
        $filter = FeeReportFilter::fromRequest($request);
        $data = array_merge($data, $filter->selected);

        // The dropdowns below still read these.
        $faculty = $filter->selected['selected_faculty'];
        $program = $filter->selected['selected_program'];
        $semester = $filter->selected['selected_semester'];



        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['categories'] = FeesCategory::where('status', '1')->orderBy('title', 'asc')->get();
        $data['print'] = PrintSetting::where('slug', 'fees-receipt')->first();


        // Filter Search
        if(!empty($request->faculty) && $request->faculty != '0'){
        $data['programs'] = Program::where('faculty_id', $faculty)->where('status', '1')->orderBy('title', 'asc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $sessions = Session::where('status', 1);
        $sessions->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['sessions'] = $sessions->orderBy('id', 'desc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $semesters = Semester::where('status', 1);
        $semesters->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['semesters'] = $semesters->orderBy('id', 'asc')->get();}

        if(!empty($request->program) && $request->program != '0' && !empty($request->semester) && $request->semester != '0'){
        $sections = Section::where('status', 1);
        $sections->with('semesterPrograms')->whereHas('semesterPrograms', function ($query) use ($program, $semester){
            $query->where('program_id', $program);
            $query->where('semester_id', $semester);
        });
        $data['sections'] = $sections->orderBy('title', 'asc')->get();}


        if($filter->isSearching()){
            $rows = $filter->rows();

            $data['rows'] = $rows;
            $data['resitMarkings'] = $this->resitMarkingsFor($rows);

            // A fee on an active plan is paid from here through the plan's own
            // modal, which shows the schedule. Loaded once for the page rather
            // than once per row.
            $rows->loadMissing('paymentPlan.installments.payments');
            $data['payment_accounts'] = \App\Models\PaymentAccount::where('status', 1)->orderBy('title')->get();

            // The band's figures, from the rows on the page. Shared with both
            // exports (App\Services\FeeReport), so the headline on a printed
            // copy is the same computation as the band on the screen rather
            // than a second one that agrees today.
            $data['stats'] = app(FeeReport::class)->stats($rows);
        }


        return view($this->view.'.report', $data);
    }

    /**
     * The report as a document, for printing and filing.
     *
     * Covers exactly the fees the filters select, because it reads them
     * through the same FeeReportFilter the screen does.
     */
    public function reportPdf(Request $request)
    {
        $report = $this->reportData($request);
        $letterhead = app(LetterheadService::class);

        // Rendered for PDF: filesystem image paths, which dompdf can read,
        // rather than URLs, which it cannot fetch. Font subsetting embeds only
        // the characters the report uses -- without it dompdf embeds both
        // DejaVu faces whole, which on a long register is megabytes of font.
        $pdf = Pdf::loadView('admin.fees-student.report.pdf', [
            'report' => $report,
            'letterhead' => $letterhead->render(true),
            'letterheadStyles' => $letterhead->styles(),
        ])
            ->setPaper('a4', 'landscape')
            ->setOption('isRemoteEnabled', true)
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isFontSubsettingEnabled', true);

        return $pdf->download($this->reportFilename() . '.pdf');
    }

    /** The same figures as a workbook, for anyone who wants to work with them. */
    public function reportExcel(Request $request)
    {
        return Excel::download(
            new FeeReportExport($this->reportData($request)),
            $this->reportFilename() . '.xlsx'
        );
    }

    /** Everything both documents are built from. */
    protected function reportData(Request $request): array
    {
        $filter = FeeReportFilter::fromRequest($request);

        return app(FeeReport::class)->build($filter->rows(), $filter);
    }

    protected function reportFilename(): string
    {
        return 'fees-report-' . now()->format('Y-m-d');
    }

    /**
     * The resit markings for whichever of these fees are resits, in one query.
     *
     * Screen only: the report table shows them, and without this it asked once
     * per resit row.
     */
    protected function resitMarkingsFor($rows)
    {
        $resitFees = $rows->filter(fn ($fee) => $fee->resitRequest !== null);

        if ($resitFees->isEmpty()) {
            return collect();
        }

        $markingKeys = $resitFees->map(fn ($fee) => [
            'student_enroll_id' => $fee->resitRequest->student_enroll_id,
            'subject_id'        => $fee->resitRequest->subject_id,
        ]);

        return SubjectMarking::where(function ($q) use ($markingKeys) {
            foreach ($markingKeys as $key) {
                $q->orWhere(function ($sub) use ($key) {
                    $sub->where('student_enroll_id', $key['student_enroll_id'])
                        ->where('subject_id', $key['subject_id']);
                });
            }
        })->get()->keyBy(fn ($m) => $m->student_enroll_id . '-' . $m->subject_id);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    /**
     * AJAX: how a given amount would be spread across this student's instalments.
     *
     * Answered by the server rather than worked out in the browser, so the
     * figures the bursar is shown are the figures the money will actually move
     * against - a second copy of the arithmetic in JavaScript is how the modal
     * and the till end up disagreeing.
     */
    public function splitPreview(Request $request, $id)
    {
        $fee = Fee::with(['category', 'studentEnroll.student', 'paymentPlan', 'resitRequest'])
            ->findOrFail($id);

        $amount = round((float) $request->input('amount', 0), 2);
        $distributor = app(FeePaymentDistribution::class);
        $proposal = $distributor->propose($fee, $amount);

        return response()->json([
            'fee_id' => $fee->id,
            'amount' => $amount,
            'legs' => $proposal['legs'],
            'leftover' => $proposal['leftover'],
            // What this fee alone could take, so the modal can tell "a part
            // payment" from "this spills onto the next instalment".
            'outstanding' => app(FeePaymentRecorder::class)->outstanding($fee),
            'currency' => optional(\App\Models\Setting::first())->currency_symbol,
        ]);
    }

    /**
     * Publicly verify a fee receipt, no login required.
     *
     * The same scheme the admission receipt uses, so a scanner needs to know
     * only one. The code is an HMAC over the receipt's stable attributes, so a
     * printed sheet whose figures were altered will not verify.
     */
    public function publicVerify(Request $request, \App\Models\PaymentReceipt $receipt)
    {
        abort_unless($receipt->student_id || optional($receipt->fee)->student_enroll_id, 404);

        $receipt->load(['fee.category', 'fee.studentEnroll.student', 'fee.studentEnroll.program', 'verifier']);

        $service = app(\App\Services\FeeReceipt::class);
        $expected = $service->verificationCodeFor($receipt);
        $supplied = strtoupper(trim((string) $request->query('code', '')));

        return view('admin.fees-student.verify', [
            'receipt' => $receipt,
            'student' => optional(optional($receipt->fee)->studentEnroll)->student,
            'setting' => \App\Models\Setting::first(),
            'currency' => $service->currency(),
            'verificationCode' => $expected,
            'codeProvided' => $supplied !== '',
            'isValid' => $supplied !== '' && hash_equals($expected, $supplied),
        ]);
    }

    public function print($id)
    {
        // Allow printing for status 1 (paid), 2 (partial), or fees on a payment
        // plan regardless of status.
        $fee = Fee::where('id', $id)
            ->where(function ($query) {
                $query->whereIn('status', ['1', '2'])
                      ->orWhereNotNull('payment_plan_id');
            })
            ->firstOrFail();

        // Everything the receipt says is assembled by one service, which the
        // student's own portal also uses - the two used to pass this view
        // different data, so the sheet a bursar printed and the one a student
        // downloaded were not the same document.
        return view($this->view . '.print', array_merge(
            app(\App\Services\FeeReceipt::class)->for($fee),
            ['title' => trans_choice('module_fees_report', 1), 'route' => $this->route, 'view' => $this->view]
        ));
    }

    /**
     * Publicly verify a handover: a payment that settled several lines, or
     * money paid through a payment plan.
     *
     * Reached from the QR on such a receipt. The handover is rebuilt from the
     * row named in the address, so the code only matches if every line, the
     * total and the date are what the school recorded.
     */
    public function publicVerifyHandover(Request $request, string $kind, int $id)
    {
        $service = app(\App\Services\FeeReceipt::class);

        if ($kind === 'plan') {
            $payment = \App\Models\PaymentPlanPayment::active()->findOrFail($id);
            $handover = $service->handoverFromPlanPayment($payment);
            $fee = optional(optional($payment->installment)->paymentPlan)->fee;
        } else {
            $receipt = \App\Models\PaymentReceipt::where('verification_status', 'approved')->findOrFail($id);
            $handover = $service->handoverFromReceipt($receipt);
            $fee = $receipt->fee;
        }

        abort_unless($fee && $fee->studentEnroll, 404);

        $supplied = strtoupper(trim((string) $request->query('code', '')));

        // The page reads a receipt; a handover is given the same shape, with
        // the whole handover's total and its first line's purpose.
        $summary = (object) [
            'payment_reference' => $handover['reference'],
            'fee' => $fee,
            'amount' => $handover['total'],
            'payment_date' => $handover['date'],
        ];

        return view('admin.fees-student.verify', [
            'receipt' => $summary,
            'legs' => $handover['legs'],
            'student' => $fee->studentEnroll->student,
            'setting' => \App\Models\Setting::first(),
            'currency' => $service->currency(),
            'verificationCode' => $handover['code'],
            'codeProvided' => $supplied !== '',
            'isValid' => $supplied !== '' && hash_equals($handover['code'], $supplied),
        ]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function multiPrint(Request $request)
    {
        //
        $data['title'] = trans_choice('module_fees_report', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = 'print-setting';

        $fees = explode(",",$request->fees);

        // View
        $data['print'] = PrintSetting::where('slug', 'fees-receipt')->firstOrFail();
        $data['rows'] = Fee::whereIn('id', $fees)->orderBy('id', 'asc')->get();

        return view($this->view.'.multi-print', $data);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function quickAssign()
    {
        //
        $data['title'] = trans_choice('module_fees_quick_assign', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        $data['categories'] = FeesCategory::where('status', '1')->orderBy('title', 'asc')->get();

        // Filter Student
        $students = StudentEnroll::where('status', '1');
        $students->with('student')->whereHas('student', function ($query){
            $query->where('status', '1');
            $query->orderBy('matricule', 'asc');
        });

        $data['students'] = $students->get()->sortBy(function($enroll) {
            return $enroll->matricule ?? $enroll->student->student_id;
        });


        return view($this->view.'.quick-assign', $data);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function quickAssignStore(Request $request)
    {
        // Field Validation
        $request->validate([
            'student' => 'required',
            'category' => 'required',
            'amount' => 'required|numeric',
            'type' => 'required|numeric',
            'assign_date' => 'required|date|after_or_equal:today',
            'due_date' => 'required|date|after_or_equal:assign_date',
        ]);


        $total_credits = 0;

        if($request->type == 1){
            $fee_amount = $request->amount;
        }
        else {
            $enroll = StudentEnroll::find($request->student);
            foreach($enroll->subjects as $subject){
                $total_credits = $total_credits + $subject->credit_hour;
            }

            $fee_amount = $total_credits * $request->amount;
        }

        // Assign Fees
        $fees = new Fee;
        $fees->student_enroll_id = $request->student;
        $fees->category_id = $request->category;
        $fees->fee_amount = $fee_amount;
        $fees->assign_date = $request->assign_date;
        $fees->due_date = $request->due_date;
        $fees->created_by = Auth::guard('web')->user()->id;
        $fees->save();

        // Money the student already paid ahead (credit) settles the new fee
        // at once, as the bulk assignment does. This is the common case of a
        // student who paid both instalments before the second was assigned.
        $applied = app(\App\Services\StudentCreditService::class)->autoApplyCreditsToNewFee($fees, Auth::guard('web')->user()->id);
        if (($applied['total_applied'] ?? 0) > 0) {
            Flasher::addInfo(__('Credit of :amount already paid by the student was applied to this fee.', ['amount' => format_amount($applied['total_applied'])]));
        }

        Flasher::addSuccess(__('msg_created_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function quickReceived()
    {
        //
        $data['title'] = trans_choice('module_fees_quick_received', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        $data['categories'] = FeesCategory::where('status', '1')->orderBy('title', 'asc')->get();

        // Filter Student
        $students = StudentEnroll::where('status', '1');
        $students->with('student')->whereHas('student', function ($query){
            $query->where('status', '1');
            $query->orderBy('matricule', 'asc');
        });

        $data['students'] = $students->get()->sortBy(function($enroll) {
            return $enroll->matricule ?? $enroll->student->student_id;
        });


        return view($this->view.'.quick-received', $data);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function quickReceivedStore(Request $request)
    {
        // Field Validation
        $request->validate([
            'student' => 'required',
            'category' => 'required',
            'fee_amount' => 'required|numeric',
            'discount_amount' => 'required|numeric',
            'fine_amount' => 'required|numeric',
            'paid_amount' => 'required|numeric|gt:0',
            'payment_method' => 'required',
            'due_date' => 'required|date',
            'pay_date' => 'required|date|before_or_equal:today',
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
        ]);

        /*
         * Quick Received used to create a NEW fee every time. A student whose
         * instalment had already been assigned (as every admitted student's is)
         * then had two: the original, still unpaid and still counted as owed,
         * and a paid copy beside it. Recorded again later on the Pay screen,
         * the same money was booked twice. On 18 Nov 2026 that left 63
         * students wrong in the fees report.
         *
         * So: an unpaid or part-paid fee of the same type is paid, exactly as
         * the Pay screen pays it. A fee is created only when the student has
         * none of that type to pay. And the same amount on the same day against
         * a fee of that type already paid is refused as a double entry.
         */
        $userId = Auth::guard('web')->user()->id;
        $amount = round((float) $request->paid_amount, 2);
        $payment = [
            'pay_date' => $request->pay_date,
            'payment_method' => $request->payment_method,
            'payment_account_id' => $request->payment_account_id,
            'note' => $request->note,
            'user_id' => $userId,
        ];
        $recorder = app(FeePaymentRecorder::class);

        try {
            DB::beginTransaction();

            $existing = Fee::where('student_enroll_id', $request->student)
                ->where('category_id', $request->category)
                ->whereIn('status', ['0', '2'])
                ->orderBy('due_date')->orderBy('id')
                ->lockForUpdate()->first();

            if ($existing) {
                $owed = $recorder->outstanding($existing);
                if ($amount > $owed + 0.005) {
                    DB::rollBack();
                    Flasher::addError(__('This student\'s :fee (#:id) still owes :owed, and :amount is more than that. Record it on the Pay screen, which can carry the rest to the next fee.', [
                        'fee' => optional($existing->category)->title, 'id' => $existing->id,
                        'owed' => number_format($owed, 2), 'amount' => number_format($amount, 2),
                    ]), __('msg_error'));

                    return redirect()->back()->withInput();
                }

                $result = $recorder->record($existing, $amount, $payment);
                DB::commit();

                Flasher::addSuccess(__('Recorded against the student\'s :fee (#:id), which is now :state. No new fee was created.', [
                    'fee' => optional($existing->category)->title, 'id' => $existing->id,
                    'state' => $result['status'] === '1' ? __('fully paid') : __('part paid'),
                ]), __('msg_success'));

                return redirect()->back();
            }

            $twin = Fee::where('student_enroll_id', $request->student)
                ->where('category_id', $request->category)
                ->where('status', '1')
                ->whereDate('pay_date', $request->pay_date)
                ->where('paid_amount', $amount)
                ->first();
            if ($twin) {
                DB::rollBack();
                Flasher::addError(__('Already recorded: this student\'s :fee (#:id) was paid :amount on :date. Nothing was added.', [
                    'fee' => optional($twin->category)->title, 'id' => $twin->id,
                    'amount' => number_format($amount, 2), 'date' => Carbon::parse($twin->pay_date)->format('d M Y'),
                ]), __('msg_error'));

                return redirect()->back()->withInput();
            }

            // A new fee on an enrolment of a past academic year files this year's
            // money under last year: how six 2026/2027 payments ended up on
            // 2025/2026 enrolments before their students had progressed. (Paying
            // an unpaid fee of an earlier year, above, is still allowed.)
            $enrolment = StudentEnroll::with('session')->find($request->student);
            $current = Session::where('current', 1)->where('status', 1)->first();
            if ($enrolment && $current && (int) $enrolment->session_id !== (int) $current->id) {
                DB::rollBack();
                Flasher::addError(__('This enrolment is for :then, but the current academic year is :now, so a new fee would be filed under :then. If the student has moved up, progress them first, then record the payment against this year\'s fees.', [
                    'then' => optional($enrolment->session)->title, 'now' => $current->title,
                ]), __('msg_error'));

                return redirect()->back()->withInput();
            }

            // No fee of this type to pay: create it with the amounts entered,
            // then record the payment with its receipt like any other.
            $fee = new Fee;
            $fee->student_enroll_id = $request->student;
            $fee->category_id = $request->category;
            $fee->fee_amount = $request->fee_amount;
            $fee->discount_amount = $request->discount_amount;
            $fee->fine_amount = $request->fine_amount;
            $fee->paid_amount = $amount;
            $fee->assign_date = Carbon::today();
            $fee->due_date = $request->due_date;
            $fee->pay_date = $request->pay_date;
            $fee->payment_method = \App\Support\FeesPaymentMethod::normalize($request->payment_method);
            $fee->payment_account_id = $request->payment_account_id;
            $fee->note = $request->note;
            $net = ((float) $request->fee_amount - (float) $request->discount_amount) + (float) $request->fine_amount;
            $fee->status = $amount + 0.005 >= $net ? '1' : '2';
            $fee->created_by = $userId;
            $fee->updated_by = $userId;
            $fee->save();

            // Student ledger
            $transaction = new Transaction;
            $transaction->transaction_id = Str::random(16);
            $transaction->amount = $amount;
            $transaction->type = '1';
            $transaction->created_by = $userId;
            $fee->studentEnroll->student->transactions()->save($transaction);

            // A receipt, so the payment is evidenced like every other.
            PaymentReceipt::create([
                'fee_id' => $fee->id,
                'student_id' => $fee->studentEnroll->student_id,
                'payment_reference' => 'QUICK-' . date('Ymd') . '-' . $fee->id . '-' . Str::random(4),
                'payment_date' => $request->pay_date,
                'amount' => $amount,
                'payment_method' => $fee->payment_method,
                'verification_status' => 'approved',
                'verified_by' => $userId,
                'verified_at' => now(),
                'payment_account_id' => $request->payment_account_id,
                'student_note' => 'Quick Received by admin',
                'verification_note' => 'Admin quick received',
            ]);

            if ($request->payment_account_id) {
                $payment_account = PaymentAccount::findOrFail($request->payment_account_id);
                $new_balance = $payment_account->current_balance + $amount;

                $account_transaction = new PaymentAccountTransaction;
                $account_transaction->payment_account_id = $request->payment_account_id;
                $account_transaction->transaction_type = 'credit'; // Money coming IN
                $account_transaction->amount = $amount;
                $account_transaction->transaction_date = $request->pay_date;
                $account_transaction->title = 'Fee Payment - Quick Received';
                $account_transaction->description = 'Quick fee payment';
                $account_transaction->payment_method = $fee->payment_method;
                $account_transaction->reference_type = 'fees';
                $account_transaction->reference_id = $fee->id;
                $account_transaction->balance_after = $new_balance;
                $account_transaction->created_by = $userId;
                $account_transaction->save();

                $payment_account->current_balance = $new_balance;
                $payment_account->save();
            }

            DB::commit();

            Flasher::addSuccess(__('msg_created_successfully'), __('msg_success'));

            return redirect()->back();
        }
        catch(\Exception $e){
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error('Quick received failed', ['error' => $e->getMessage()]);

            Flasher::addError(__('msg_created_error'), __('msg_error'));

            return redirect()->back()->withInput();
        }
    }

    /**
     * Public verification page for fee receipt (no authentication required)
     *
     * @param  string  $receipt_number
     * @return \Illuminate\Http\Response
     */
    public function verify($receipt_number)
    {
        //
        $data['title'] = __('verify_receipt');
        
        // Find receipt by ID or receipt number
        $fee = Fee::where('id', $receipt_number)
            ->orWhere(function($query) use ($receipt_number) {
                // If receipt has a specific format, handle it here
                $query->whereRaw('CONCAT(?, LPAD(id, 6, "0")) = ?', [
                    PrintSetting::where('slug', 'fees-receipt')->value('prefix') ?? '',
                    $receipt_number
                ]);
            })
            ->with(['studentEnroll.student', 'studentEnroll.program', 'studentEnroll.session', 
                    'studentEnroll.semester', 'studentEnroll.section', 'category', 
                    'paymentPlan.installments.payments',
                    'resitRequest.subject', 'resitRequest.session',
                    'resitRequest.resitSession', 'resitRequest.resitSemester'])
            ->first();

        if (!$fee) {
            $data['receipt_found'] = false;
            $data['receipt_number'] = $receipt_number;
        } else {
            $data['receipt_found'] = true;
            $data['row'] = $fee;
            $data['print'] = PrintSetting::where('slug', 'fees-receipt')->first();
        }

        return view('verify-receipt', $data);
    }
}
