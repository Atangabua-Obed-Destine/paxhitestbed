<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarksheetSetting;
use Illuminate\Http\Request;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\Program;
use App\Models\Faculty;
use App\Models\Session;
use App\Models\Batch;
use App\Models\Grade;
use App\Models\Setting;
use App\Models\TranscriptRecord;
use App\Services\TranscriptPdf;
use App\Services\TranscriptWord;
use App\Services\TranscriptSnapshotService;
use App\Services\Academic\TransferCredits;
use Flasher\Laravel\Facade\Flasher;

class MarksheetController extends Controller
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
        $this->title = trans_choice('module_marksheet_total', 1);
        $this->route = 'admin.marksheet';
        $this->view = 'admin.marksheet';
        $this->path = 'marksheet-setting';
        $this->access = 'marksheet';


        $this->middleware('permission:'.$this->access.'-view|'.$this->access.'-print|'.$this->access.'-download', ['only' => ['index','show','semester','bulk']]);
        $this->middleware('permission:'.$this->access.'-print', ['only' => ['print','semesterPrint','multiPrint']]);
        $this->middleware('permission:'.$this->access.'-download', ['only' => ['download','semesterDownload','bulkPdf','bulkWord']]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        //
        $data['title']     = $this->title;
        $data['route']     = $this->route;
        $data['path']      = $this->path;
        $data['access']    = $this->access;


        if(!empty($request->batch) || $request->batch != null){
            $data['selected_batch'] = $batch = $request->batch;
        }
        else{
            $data['selected_batch'] = '0';
        }

        if(!empty($request->program) || $request->program != null){
            $data['selected_program'] = $program = $request->program;
        }
        else{
            $data['selected_program'] = '0';
        }

        if(!empty($request->session) || $request->session != null){
            $data['selected_session'] = $session = $request->session;
        }
        else{
            $data['selected_session'] = '0';
        }

        if(!empty($request->student_id) || $request->student_id != null){
            $data['selected_student_id'] = $student_id = $request->student_id;
        }
        else{
            $data['selected_student_id'] = null;
        }


        // Faculty, then programme, several of each. A school that is also a
        // campus of another university prints that university's students
        // together: pick its faculties, then the programmes within them.
        // The old single ?program= still works, so saved links do not break.
        $ids = fn ($v) => collect(is_array($v) ? $v : [$v])->map(fn ($x) => (int) $x)->filter()->unique()->values()->all();
        $data['selected_faculties'] = $facultyIds = $ids($request->input('faculties', []));
        $data['selected_programs'] = $programIds = $ids($request->input('programs', [])) ?: $ids($request->input('program'));

        $data['batchs'] = Batch::where('status', '1')
                        ->orderBy('id', 'desc')->get();
        $data['faculties'] = Faculty::where('status', '1')
                        ->orderBy('title', 'asc')->get();
        $data['programs'] = Program::where('status', '1')
                        ->orderBy('title', 'asc')->get();
        $data['sessions'] = Session::where('status', '1')
                        ->orderBy('id', 'desc')->get();
        $data['print'] = MarksheetSetting::where('status', '1')->first();


        // Student Enrollment List (shows each enrollment separately for multi-enrolled students)
        if(isset($request->batch) || isset($request->program) || $facultyIds || $programIds || isset($request->session) || !empty($request->student_id)){

            $enrollments = StudentEnroll::with(['student', 'program', 'session', 'semester', 'section'])
                ->whereIn('status', [1, 2])
                ->whereHas('student', function($query) {
                    $query->where('status', '1');
                });

            if(!empty($request->batch) && $request->batch != '0'){
                $enrollments->whereHas('student', function($query) use ($batch) {
                    $query->where('batch_id', $batch);
                });
            }
            if($facultyIds){
                $enrollments->whereIn('program_id', Program::whereIn('faculty_id', $facultyIds)->pluck('id'));
            }
            if($programIds){
                $enrollments->whereIn('program_id', $programIds);
            }
            if(!empty($request->session) && $request->session != '0'){
                $enrollments->where('session_id', $session);
            }
            if(!empty($request->student_id)){
                // Search by student_id or matricule
                $enrollments->where(function($query) use ($student_id) {
                    $query->whereHas('student', function($q) use ($student_id) {
                        $q->where('student_id', 'LIKE', '%'.$student_id.'%');
                    })
                    ->orWhere('matricule', 'LIKE', '%'.$student_id.'%');
                });
            }
            
            // Get all matching enrollments, then group by unique matricule
            // For each unique matricule, keep only the latest enrollment (highest id)
            $allEnrollments = $enrollments->orderBy('id', 'desc')->get();
            $uniqueMatricules = $allEnrollments->groupBy('matricule')->map(function($group) {
                // Return the first item (latest enrollment) for each matricule group
                return $group->first();
            })->values();
            
            $data['rows'] = $uniqueMatricules->sortBy('matricule');
        }

        return view($this->view.'.index', $data);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
        $data['title']     = $this->title;
        $data['route']     = $this->route;
        $data['path']      = $this->path;
        $data['access']    = $this->access;

        $student = Student::with([
            'studentEnrolls.session',
            'studentEnrolls.semester', 
            'studentEnrolls.section',
            'studentEnrolls.subjects',
            'studentEnrolls.subjectMarks.subject'
        ])->findOrFail($id);
        app(TransferCredits::class)->attachTo($student); // credits from a transfer student's previous school
        
        $data['row'] = $student;
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();

        // Get selected enrollment from request (for multi-enrollment students)
        $selectedEnrollmentId = request()->get('enrollment_id');
        $selectedProgramId = null;
        if ($selectedEnrollmentId) {
            $selectedEnrollment = $student->studentEnrolls->firstWhere('id', $selectedEnrollmentId);
            $selectedProgramId = $selectedEnrollment ? $selectedEnrollment->program_id : null;
        }
        
        // If no enrollment selected, use the first enrollment's program
        if (!$selectedProgramId && $student->studentEnrolls->isNotEmpty()) {
            $latestEnrollment = $student->studentEnrolls->sortByDesc('id')->first();
            $selectedProgramId = $latestEnrollment->program_id;
        }

        // Prepare GPA trend data for selected program only
        $data['gpa_trend'] = $this->prepareGPATrendData($student, $data['grades'], $selectedProgramId);

        return view($this->view.'.show', $data);
    }

    /**
     * Prepare GPA trend data for Chart.js visualization
     */
    private function prepareGPATrendData($student, $grades, $programId = null)
    {
        $trend_data = [];
        $cumulative_quality_points = 0;
        $cumulative_credits = 0;

        // Filter enrollments by program if specified.
        //
        // The trend accumulates as it walks this list, so unlike the transcript
        // -- whose cumulative GPA is summed in a pass of its own -- the order
        // here moves the numbers, not just the sequence of points. It has to be
        // the order the transcript beside it prints in.
        $enrollments = app(\App\Services\Academic\TranscriptSemesterOrder::class)->sort(
            $programId
                ? $student->studentEnrolls->where('program_id', $programId)
                : $student->studentEnrolls
        );

        // Get unique semester combinations
        $semester_items = [];
        $semester_keys = [];

        foreach ($enrollments as $enroll) {
            if (isset($enroll->session) && isset($enroll->semester)) {
                $semester_key = $enroll->session->title . '|' . $enroll->semester->title;
                if (!in_array($semester_key, $semester_keys)) {
                    $semester_items[] = [
                        'session' => $enroll->session->title,
                        'semester' => $enroll->semester->title,
                        'key' => $semester_key
                    ];
                    $semester_keys[] = $semester_key;
                }
            }
        }

        // Calculate GPA for each semester
        foreach ($semester_items as $semester_item) {
            $semester_credits = 0;
            $semester_quality_points = 0;

            foreach ($enrollments as $enroll) {
                if (isset($enroll->semester) && isset($enroll->session) &&
                    $semester_item['semester'] == $enroll->semester->title &&
                    $semester_item['session'] == $enroll->session->title) {

                    if (isset($enroll->subjectMarks)) {
                        foreach ($enroll->subjectMarks as $mark) {
                            // Check if marks are published and visible
                            $publishDate = $mark->publish_date instanceof \Carbon\Carbon ? 
                                          $mark->publish_date->format('Y-m-d') : 
                                          date('Y-m-d', strtotime($mark->publish_date));
                            $publishTime = $mark->publish_time instanceof \Carbon\Carbon ? 
                                          $mark->publish_time->format('H:i:s') : 
                                          date('H:i:s', strtotime($mark->publish_time));
                            $currentDate = date('Y-m-d');
                            $currentTime = date('H:i:s');

                            $isVisible = $mark->is_visible_to_student && 
                                        (($publishDate == $currentDate && $publishTime <= $currentTime) || 
                                         $publishDate < $currentDate);

                            if ($isVisible && isset($mark->subject)) {
                                $marks_per = round($mark->total_marks);
                                $credit_hour = (float) $mark->subject->credit_hour;

                                foreach ($grades as $grade) {
                                    if ($marks_per >= $grade->min_mark && $marks_per <= $grade->max_mark) {
                                        $grade_point = (float) $grade->point;
                                        $quality_points = $grade_point * $credit_hour;

                                        $semester_credits += $credit_hour;
                                        $semester_quality_points += $quality_points;
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Calculate semester GPA
            $semester_gpa = $semester_credits > 0 ? $semester_quality_points / $semester_credits : 0;

            // Update cumulative values
            $cumulative_credits += $semester_credits;
            $cumulative_quality_points += $semester_quality_points;
            $cumulative_gpa = $cumulative_credits > 0 ? $cumulative_quality_points / $cumulative_credits : 0;

            // Store data point (only if semester has credits to avoid empty semesters in chart)
            if ($semester_credits > 0) {
                $trend_data[] = [
                    'label' => $semester_item['session'] . ' - ' . $semester_item['semester'],
                    'semester_gpa' => round($semester_gpa, 2),
                    'cumulative_gpa' => round($cumulative_gpa, 2),
                    'credits' => round($semester_credits, 2),
                    'cumulative_credits' => round($cumulative_credits, 2)
                ];
            }
        }

        return $trend_data;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function print(Request $request, $id)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // View
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();
        $data['row'] = Student::with([
            'studentEnrolls' => function($query) {
                $query->whereNotNull('session_id')
                      ->whereNotNull('semester_id')
                      ->whereNotNull('section_id');
            },
            'studentEnrolls.session',
            'studentEnrolls.semester', 
            'studentEnrolls.section',
            'studentEnrolls.subjects',
            'studentEnrolls.subjectMarks.subject'
        ])->findOrFail($id);
        app(TransferCredits::class)->attachTo($data['row']); // credits from a transfer student's previous school

        // Get enrollment selection from query parameter
        $enrollmentId = $request->get('enrollment_id');
        if ($enrollmentId) {
            $data['currentEnroll'] = StudentEnroll::with('program')->find($enrollmentId);
            $data['selectedProgramId'] = $data['currentEnroll'] ? $data['currentEnroll']->program_id : $data['row']->program_id;
        } else {
            // Fallback to latest enrollment
            $data['selectedProgramId'] = $data['row']->program_id;
        }

        // Same record as the downloaded copy: printing and downloading the same
        // transcript must not mint two verification codes for one document.
        $data['transcriptRecord'] = app(TranscriptSnapshotService::class)
            ->record($data['row'], $data['currentEnroll'] ?? null);

        return view($this->view.'.print', $data);
    }

    /**
     * Every selected transcript in one document, ready for the printer.
     *
     * Takes enrolment ids rather than student ids: a student who has moved
     * programme has more than one transcript, and the row the operator ticked
     * on the list is the one they mean.
     *
     * Each is recorded as issued exactly as a single download is, so a
     * transcript printed in a batch of eighty carries the same verifiable code
     * as one printed on its own.
     */
    public function bulk(Request $request)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;

        $ids = collect(explode(',', (string) $request->students))
            ->map(fn ($id) => (int) trim($id))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            Flasher::addError(__('Select at least one student first.'), __('msg_error'));

            return redirect()->route($this->route . '.index');
        }

        $data['setting'] = Setting::first() ?? (object) ['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();

        $enrollments = StudentEnroll::with(['program', 'session', 'semester', 'section'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $snapshots = app(TranscriptSnapshotService::class);

        $transcripts = [];
        $skipped = [];

        // Ordered as the operator selected them, so the printed stack matches
        // the list they were working from.
        foreach ($ids as $id) {
            $enroll = $enrollments->get($id);

            if (!$enroll) {
                $skipped[] = __('enrolment') . ' #' . $id;
                continue;
            }

            // Loaded per student rather than in one query: the transcript needs
            // every enrolment this student has on the programme, not just the
            // one that was ticked.
            $student = Student::with([
                'studentEnrolls' => function ($query) {
                    $query->whereNotNull('session_id')
                        ->whereNotNull('semester_id')
                        ->whereNotNull('section_id');
                },
                'studentEnrolls.session',
                'studentEnrolls.semester',
                'studentEnrolls.section',
                'studentEnrolls.subjects',
                'studentEnrolls.subjectMarks.subject',
            ])->find($enroll->student_id);
            if ($student) { app(TransferCredits::class)->attachTo($student); }

            if (!$student) {
                $skipped[] = __('enrolment') . ' #' . $id;
                continue;
            }

            $transcripts[] = [
                'student' => $student,
                'enroll' => $enroll,
                'program_id' => $enroll->program_id,
                'record' => $snapshots->record($student, $enroll),
            ];
        }

        $data['transcripts'] = $transcripts;
        $data['skipped'] = $skipped;

        return view($this->view . '.bulk', $data);
    }

    /**
     * The bulk print screen, saved straight to a PDF file.
     *
     * The same page, with the same switches (published only, no letterhead,
     * shrink to one page), rendered by headless Chrome on the server, so the
     * file is exactly what the printer would produce -- without going through
     * the browser's print dialog and choosing "Save as PDF".
     */
    public function bulkPdf(Request $request, TranscriptPdf $pdf)
    {
        if (!$pdf->available()) {
            abort(503, __('PDF download is not set up on this server. Use Print and choose "Save as PDF".'));
        }

        $view = $this->bulk($request);
        if (!$view instanceof \Illuminate\View\View) {
            return $view;
        }

        $transcripts = $view->getData()['transcripts'] ?? [];
        if (count($transcripts) === 0) {
            Flasher::addError(__('Select at least one student first.'), __('msg_error'));

            return redirect()->route($this->route . '.index');
        }

        $bytes = $pdf->render($view->render());

        $name = count($transcripts) === 1
            ? 'Transcript-' . ($transcripts[0]['enroll']->matricule ?: $transcripts[0]['student']->student_id)
            : 'Transcripts-' . count($transcripts) . '-students-' . date('Y-m-d');
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) . '.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The bulk print screen as a Word document, with editable tables. Built
     * from the same rendered page as the printout and the PDF, so the figures
     * are the page's own (see App\Services\TranscriptWord).
     */
    public function bulkWord(Request $request, TranscriptWord $word)
    {
        if (!$word->available()) {
            abort(503, __('Word download is not set up on this server.'));
        }

        $view = $this->bulk($request);
        if (!$view instanceof \Illuminate\View\View) {
            return $view;
        }

        $data = $view->getData();
        $transcripts = $data['transcripts'] ?? [];
        if (count($transcripts) === 0) {
            Flasher::addError(__('Select at least one student first.'), __('msg_error'));

            return redirect()->route($this->route . '.index');
        }

        $bytes = $word->render($view->render(), (bool) optional($data['marksheet'] ?? null)->landscape, $request->boolean('shrink'));

        $name = count($transcripts) === 1
            ? 'Transcript-' . ($transcripts[0]['enroll']->matricule ?: $transcripts[0]['student']->student_id)
            : 'Transcripts-' . count($transcripts) . '-students-' . date('Y-m-d');
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) . '.docx';

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * The public page a transcript's QR code leads to.
     *
     * Deliberately outside the permission middleware above: an employer
     * checking a transcript has no account here. It shows the figures as they
     * were issued, so a document altered after printing fails to match.
     */
    public function verify($code)
    {
        $record = TranscriptRecord::with(['student', 'enrollment.program.faculty'])
            ->where('verification_code', $code)
            ->first();

        return view('verify-transcript', [
            'title' => __('Verify Transcript'),
            'found' => $record !== null,
            'record' => $record,
            'code' => $code,
            'setting' => Setting::first(),
        ]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function download(Request $request, $id)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // View
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();
        $data['row'] = Student::with([
            'studentEnrolls' => function($query) {
                $query->whereNotNull('session_id')
                      ->whereNotNull('semester_id')
                      ->whereNotNull('section_id');
            },
            'studentEnrolls.session',
            'studentEnrolls.semester', 
            'studentEnrolls.section',
            'studentEnrolls.subjects',
            'studentEnrolls.subjectMarks.subject'
        ])->findOrFail($id);
        app(TransferCredits::class)->attachTo($data['row']); // credits from a transfer student's previous school

        // Get enrollment selection from query parameter
        $enrollmentId = $request->get('enrollment_id');
        if ($enrollmentId) {
            $data['currentEnroll'] = StudentEnroll::with('program')->find($enrollmentId);
            $data['selectedProgramId'] = $data['currentEnroll'] ? $data['currentEnroll']->program_id : $data['row']->program_id;
        } else {
            // Fallback to latest enrollment
            $data['selectedProgramId'] = $data['row']->program_id;
        }

        // Recorded as issued, so the QR code can be checked against the marks
        // that were printed rather than against whatever the record says later.
        $data['transcriptRecord'] = app(TranscriptSnapshotService::class)
            ->record($data['row'], $data['currentEnroll'] ?? null);

        return view($this->view.'.download', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function semester(Request $request)
    {
        //
        $data['title']     = trans_choice('module_marksheet_semester', 1);
        $data['route']     = $this->route;
        $data['path']      = $this->path;
        $data['access']    = $this->access;


        if(!empty($request->program) || $request->program != null){
            $data['selected_program'] = $program = $request->program;
        }
        else{
            $data['selected_program'] = '0';
        }

        if(!empty($request->session) || $request->session != null){
            $data['selected_session'] = $session = $request->session;
        }
        else{
            $data['selected_session'] = '0';
        }

        if(!empty($request->student_id) || $request->student_id != null){
            $data['selected_student_id'] = $student_id = $request->student_id;
        }
        else{
            $data['selected_student_id'] = null;
        }


        // Search Filter
        $data['programs'] = Program::where('status', '1')
                        ->orderBy('title', 'asc')->get();
        $data['print'] = MarksheetSetting::where('status', '1')->first();


        if(!empty($request->program) && $request->program != '0'){
        $sessions = Session::where('status', 1);
        $sessions->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['sessions'] = $sessions->orderBy('id', 'desc')->get();}


        // Student Enrollment List (shows each enrollment separately for multi-enrolled students)
        if(isset($request->program) || isset($request->session) || !empty($request->student_id)){

            $enrollments = StudentEnroll::with(['student', 'program', 'session', 'semester', 'section'])
                ->whereIn('status', [1, 2])
                ->whereHas('student', function($query) {
                    $query->where('status', '1');
                });

            if(!empty($request->program) && $request->program != '0'){
                $enrollments->where('program_id', $program);
            }
            if(!empty($request->session) && $request->session != '0'){
                $enrollments->where('session_id', $session);
            }
            if(!empty($request->student_id)){
                // Search by student_id or matricule
                $enrollments->where(function($query) use ($student_id) {
                    $query->whereHas('student', function($q) use ($student_id) {
                        $q->where('student_id', 'LIKE', '%'.$student_id.'%');
                    })
                    ->orWhere('matricule', 'LIKE', '%'.$student_id.'%');
                });
            }
            
            // Get all matching enrollments, then group by unique matricule
            // For each unique matricule, keep only the latest enrollment (highest id)
            $allEnrollments = $enrollments->orderBy('id', 'desc')->get();
            $uniqueMatricules = $allEnrollments->groupBy('matricule')->map(function($group) {
                // Return the first item (latest enrollment) for each matricule group
                return $group->first();
            })->values();
            
            $data['rows'] = $uniqueMatricules->sortBy('matricule');
        }

        return view($this->view.'.semester', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function semesterPrint(Request $request, $id, $session)
    {
        //
        $data['title'] = trans_choice('module_marksheet_semester', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // View
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();
        $data['row'] = Student::findOrFail($id);
        $data['session'] = $session;

        // Get enrollment selection from query parameter
        $enrollmentId = $request->get('enrollment_id');
        if ($enrollmentId) {
            $data['currentEnroll'] = StudentEnroll::with('program')->find($enrollmentId);
            $data['selectedProgramId'] = $data['currentEnroll'] ? $data['currentEnroll']->program_id : $data['row']->program_id;
        } else {
            // Fallback to latest enrollment
            $data['selectedProgramId'] = $data['row']->program_id;
        }

        return view($this->view.'.session-print', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function semesterDownload(Request $request, $id, $session)
    {
        //
        $data['title'] = trans_choice('module_marksheet_semester', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // View
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();
        $data['row'] = Student::findOrFail($id);
        $data['session'] = $session;

        // Get enrollment selection from query parameter
        $enrollmentId = $request->get('enrollment_id');
        if ($enrollmentId) {
            $data['currentEnroll'] = StudentEnroll::with('program')->find($enrollmentId);
            $data['selectedProgramId'] = $data['currentEnroll'] ? $data['currentEnroll']->program_id : $data['row']->program_id;
        } else {
            // Fallback to latest enrollment
            $data['selectedProgramId'] = $data['row']->program_id;
        }

        return view($this->view.'.session-download', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function multiPrint(Request $request)
    {
        //
        $data['title'] = trans_choice('module_marksheet_semester', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        $students = explode(",",$request->students);

        // View
        $data['setting'] = Setting::first() ?? (object)['title' => 'School Name', 'date_format' => 'd-m-Y'];
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $data['marksheet'] = MarksheetSetting::where('status', '1')->firstOrFail();
        $data['rows'] = Student::whereIn('id', $students)->orderBy('id', 'asc')->get();
        $data['session'] = $request->session;

        return view($this->view.'.multi-print', $data);
    }
}
