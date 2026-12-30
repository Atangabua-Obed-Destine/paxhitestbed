<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use App\Models\ExamType;
use App\Models\Semester;
use App\Models\Faculty;
use App\Services\StaffAssignmentService;
use App\Models\Program;
use App\Models\Session;
use App\Models\Section;
use App\Models\Subject;
use App\Models\Grade;
use App\Models\Exam;
use App\Models\ExamMarkDraft;
use App\Models\ClassRoutine;
use App\Models\StudentEnroll;
use App\Models\StudentAttendance;
use App\User;

class ExamMarkingController extends Controller
{
    protected $title, $route, $view, $path, $access;

    /** Count of assigned courses before the published-filter is applied (for the "Show all" toggle). */
    protected $myAssignedUnfilteredCount = 0;
    
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title = trans_choice('module_exam_marking', 1);
        $this->route = 'admin.exam-marking';
        $this->view = 'admin.exam';
        $this->path = 'exam';
        $this->access = 'exam';

        $this->middleware('permission:'.$this->access.'-marking', ['only' => ['index','store','draft','attendanceMigration','checkStatus']]);
        $this->middleware('permission:'.$this->access.'-result', ['only' => ['result']]);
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

        // Get current session and teacher's assigned courses for quick access.
        // "Show all" toggle reveals published (otherwise-hidden) courses too.
        $showAssignedAll = $request->boolean('show_assigned_all');
        $data['show_assigned_all'] = $showAssignedAll;
        $data['myAssignedCourses'] = $this->getMyAssignedCourses($showAssignedAll);
        $data['assignedUnfilteredCount'] = $this->myAssignedUnfilteredCount;
        $data['examTypes'] = ExamType::where('status', '1')->orderBy('title', 'asc')->get();
        $data['currentSession'] = Session::where('status', '1')->where('current', '1')->first();

        // Cross-programme toggle
        $data['cross_program'] = $request->boolean('cross_program', false);

        if(!empty($request->faculty) || $request->faculty != null){
            $data['selected_faculty'] = $faculty = $request->faculty;
        }
        else{
            $data['selected_faculty'] = null;
        }

        if(!empty($request->program) || $request->program != null){
            $data['selected_program'] = $program = $request->program;
        }
        else{
            $data['selected_program'] = null;
        }

        if(!empty($request->session) || $request->session != null){
            $data['selected_session'] = $session = $request->session;
        }
        else{
            $data['selected_session'] = null;
        }

        if(!empty($request->semester) || $request->semester != null){
            $data['selected_semester'] = $semester = $request->semester;
        }
        else{
            $data['selected_semester'] = null;
        }

        if(!empty($request->section) || $request->section != null){
            $data['selected_section'] = $section = $request->section;
        }
        else{
            $data['selected_section'] = null;
        }

        if(!empty($request->subject) || $request->subject != null){
            $data['selected_subject'] = $subject = $request->subject;
        }
        else{
            $data['selected_subject'] = null;
        }

        if(!empty($request->type) || $request->type != null){
            $data['selected_type'] = $type = $request->type;
        }
        else{
            $data['selected_type'] = null;
        }


        // Filter Search
        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['types'] = ExamType::where('status', '1')->orderBy('title', 'asc')->get();
        $data['selected_exam_type'] = null;
        if (!empty($request->type) && $request->type != '0') {
            $data['selected_exam_type'] = ExamType::where('status', '1')->find($request->type);
        }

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

        if(!empty($request->program) && $request->program != '0' && !empty($request->session) && $request->session != '0'){
            // Access Data
            $authUser = Auth::guard('web')->user();
            $teacher_id = $authUser->id;
            $superAdmin = $authUser->hasRole('Super Admin');
            
            // Check if user has staff assignments
            $hasAssignments = \App\Models\StaffAssignment::where('user_id', $teacher_id)->exists();

            // Filter Subject
            $subjects = Subject::where('status', '1');
            $subjects->with('classes')->whereHas('classes', function ($query) use ($teacher_id, $session, $superAdmin, $hasAssignments){
                if(isset($session)){
                    $query->where('session_id', $session);
                }
                // Only filter by teacher_id if user is NOT super admin AND has NO staff assignments:
                // their own courses, and those whose marks they type for others (records office)
                if(!$superAdmin && !$hasAssignments){
                    \App\Services\Academic\StaffDuties::constrainClasses($query, $teacher_id, \App\Services\Academic\StaffDuties::MARKS);
                }
            });
            $subjects->with('programs')->whereHas('programs', function ($query) use ($program){
                $query->where('program_id', $program);
            });
            
            // Apply staff assignment filter
            $subjects = StaffAssignmentService::filterCourses($subjects);
            
            $subjectsList = $subjects->orderBy('code', 'asc')->get();
            
            // Ensure selected subject is included in the list (for quick access feature)
            if (!empty($request->subject) && $request->subject != '0') {
                $selectedSubjectExists = $subjectsList->contains('id', (int)$request->subject);
                if (!$selectedSubjectExists) {
                    $selectedSubjectObj = Subject::where('id', $request->subject)->where('status', '1')->first();
                    if ($selectedSubjectObj) {
                        $subjectsList->push($selectedSubjectObj);
                        $subjectsList = $subjectsList->sortBy('code')->values();
                    }
                }
            }
            
            $data['subjects'] = $subjectsList;
        }


        // Exam Marking
        if(!empty($request->program) && !empty($request->session) && !empty($request->subject) && !empty($request->type)){

            // Check Subject Access
            $subject_check = Subject::where('id', $subject);
            // Whoever manages the marks deadlines may open any course's sheet: they
            // enter marks for a lecturer once the deadline has passed.
            $managesMarks = Auth::guard('web')->user()->can(\App\Services\Academic\MarksDeadlines::PERMISSION);
            $subject_check->with('classes')->whereHas('classes', function ($query) use ($teacher_id, $session, $superAdmin, $hasAssignments, $managesMarks){
                if(isset($session)){
                    $query->where('session_id', $session);
                }
                // Only filter by teacher_id if user is NOT super admin AND has NO staff assignments
                // (a records-office duty adds the courses it reaches)
                if(!$superAdmin && !$hasAssignments && !$managesMarks){
                    \App\Services\Academic\StaffDuties::constrainClasses($query, $teacher_id, \App\Services\Academic\StaffDuties::MARKS);
                }
            })->firstOrFail();

            // ── Find all programmes that share this subject ──
            // With a course group, "this subject" is every course of the group:
            // each programme takes it under its own code (AGE118H, MGT1101H),
            // and one sheet lists them all. Each mark is still saved on the
            // student's own course, so credits and transcripts stay per programme.
            $memberIds = \App\Services\Academic\CourseGroups::memberIds((int) $subject);
            $data['group_member_ids'] = $memberIds;
            $data['group_courses'] = count($memberIds) > 1
                ? Subject::whereIn('id', $memberIds)->orderBy('code')->get(['id', 'code', 'title'])
                : collect();
            $data['sharing_programs'] = Program::with('faculty')->where('status', '1')
                ->whereHas('subjects', fn ($q) => $q->whereIn('subjects.id', $memberIds))
                ->orderBy('title')->get();

            $crossProgram = $data['cross_program'];

            // Is this a final exam type? (CA / non-final does not require exam-attendance)
            $isFinal = (bool) optional($data['selected_exam_type'])->is_final;

            // For CA (non-final): exam-attendance is NOT a prerequisite. Ensure every enrolled
            // student has a present exam row so they appear and their marks count in the grade.
            if (!$isFinal) {
                $sharingProgramIds = $crossProgram ? $data['sharing_programs']->pluck('id')->toArray() : [];
                // Each course of a group gets its own rows: a student is only
                // ever enrolled for their programme's code, so the enrolment
                // filter inside picks the right students for each.
                foreach ($crossProgram ? $memberIds : [(int) $subject] as $courseId) {
                    $this->ensureCaExamRows($courseId, $type, $data['selected_exam_type'], [
                        'cross_program'      => $crossProgram,
                        'program'            => $program,
                        'session'            => $session,
                        'semester'           => $semester,
                        'section'            => $section,
                        'sharingProgramIds'  => $sharingProgramIds,
                    ], $teacher_id);
                }
            }

            // Exams — CA shows all rows (attendance not required); finals still require present
            $exams = Exam::whereIn('subject_id', $crossProgram ? $memberIds : [(int) $subject])
                ->where('exam_type_id', $type);
            if ($isFinal) {
                $exams->where('attendance', '1');
            }

            if ($crossProgram) {
                // Cross-programme mode: only filter by session (skip program/semester/section)
                $sharingProgramIds = $data['sharing_programs']->pluck('id')->toArray();
                $exams->whereHas('studentEnroll', function ($query) use ($session, $sharingProgramIds) {
                    // Live enrolments only. Status 0 is a superseded enrolment
                    // (programme change, or moved on to the next semester) or a
                    // conversion placeholder; its exam rows are leftovers whose
                    // live twin carries the marks, so showing them puts ghost
                    // students on the roll. Resit enrolments are status 2 and
                    // stay. Matches checkStatus() and every other exam screen.
                    $query->whereIn('status', [1, 2]);
                    $query->where('session_id', $session);
                    if (!empty($sharingProgramIds)) {
                        $query->whereIn('program_id', $sharingProgramIds);
                    }
                });
            } else {
                // Normal mode: filter by all criteria
                $exams->whereHas('studentEnroll', function ($query) use ($program, $session, $semester, $section) {
                    // Live enrolments only - same rule as the cross-programme
                    // branch above.
                    $query->whereIn('status', [1, 2]);
                    if ($program != '0') {
                        $query->where('program_id', $program);
                    }
                    if ($session != '0') {
                        $query->where('session_id', $session);
                    }
                    if ($semester != '0') {
                        $query->where('semester_id', $semester);
                    }
                    if ($section != '0') {
                        $query->where('section_id', $section);
                    }
                });
            }

            $exams->with([
                'studentEnroll.student',
                'studentEnroll.program.faculty',
                'studentEnroll.semester',
                'studentEnroll.section',
                'scriptCode',
                'type',
                'subject',
            ])->whereHas('studentEnroll.student');

                $rows = $exams->get();

                // Group by unique matricule - keep only latest exam per matricule
                $uniqueMatricules = $rows->groupBy(function($item) {
                    return $item->studentEnroll->matricule;
                })->map(function($group) {
                    return $group->sortByDesc('id')->first();
                })->values();

                if ($crossProgram) {
                    // Cross-programme: sort by programme name, then matricule
                    $data['rows'] = $uniqueMatricules->sortBy(function ($exam) {
                        $enroll = $exam->studentEnroll;
                        return ($enroll->program->title ?? '') . '_' . ($enroll->matricule ?? optional($enroll->student)->student_id ?? '');
                    })->values()->all();
                } else {
                    // Normal: sort by matricule
                    $data['rows'] = $uniqueMatricules->sortBy(function ($query) {
                        return $query->studentEnroll->matricule;
                    })->values()->all();
                }
                
                // Fetch Submission Logs for the selected exams
                $examIdsForLog = $uniqueMatricules->pluck('id')->toArray();
                if (!empty($examIdsForLog)) {
                    $logs = \App\Models\AuditLog::with(['user', 'auditable.studentEnroll.student'])
                        ->where('auditable_type', 'App\Models\Exam')
                        ->whereIn('auditable_id', $examIdsForLog)
                        ->where('event', 'updated')
                        ->where('new_values', 'like', '%achieve_marks%')
                        ->orderBy('created_at', 'desc')
                        ->get();

                    // Group logs by user and time (minute) to form "Submission Sessions"
                    $data['submissionLogs'] = $logs->groupBy(function($log) {
                        return $log->user_id . '_' . $log->created_at->format('Y-m-d H:i');
                    });
                } else {
                    $data['submissionLogs'] = collect();
                }
        }

        // The marks deadline over this sheet, the rows it closes for this
        // person, and what was typed here and not submitted yet.
        $sheet = collect($data['rows'] ?? []);
        $marksRules = app(\App\Services\Academic\MarksDeadlines::class);
        $marksUser = Auth::guard('web')->user();
        $data['marks_deadlines'] = $marksRules->onSheet($sheet, $marksUser);
        $data['closed_exams'] = collect($data['marks_deadlines'])->contains('closed', true)
            ? $marksRules->closedExams($sheet->pluck('id'), $marksUser) : [];
        // Courses whose marks the records office types: read only for their lecturer.
        $data['office_only'] = [];
        $data['office_typist'] = null;
        foreach ($sheet as $r) {
            $programId = (int) optional($r->studentEnroll)->program_id;
            if (!\App\Services\Academic\StaffDuties::mayTypeMarks($marksUser, (int) $r->subject_id, $programId)) {
                $data['office_only'][$r->id] = true;
                $data['office_typist'] ??= \App\Services\Academic\StaffDuties::marksLockedBy((int) $r->subject_id, $programId);
            }
        }
        $data['drafts'] = $sheet->isEmpty() ? collect()
            : ExamMarkDraft::with('saver')->whereIn('exam_id', $sheet->reject(fn ($r) => $r->marks_locked)->pluck('id'))->get()->keyBy('exam_id');

        // Attendance weight (from result-contribution) for the inline attendance-migration panel.
        $data['attendance_weight'] = 0;
        if (!empty($request->subject) && $request->subject != '0') {
            $contrib = \App\Services\ResultContributionService::getSubjectContributions($request->subject, $request->program ?: null, $request->session ?: null);
            $data['attendance_weight'] = (float) ($contrib['attendance'] ?? 0);
        }

        // Pre-fill the attendance-migration panel after a save (keep dates/total and show saved absences)
        $data['mig_start_date']    = $request->start_date;
        $data['mig_end_date']      = $request->end_date;
        $data['mig_total_classes'] = $request->total_classes;
        $data['mig_absences']      = [];
        $data['mig_presents']      = []; // what the sheet shows: classes attended
        $data['attendance_counts'] = []; // [weight, students, programmes]: who gets marks for attendance
        $data['mig_weights']       = []; // each student's own attendance weight (programme + year)
        $data['mig_actual_marks']  = []; // true attendance mark across ALL dates for the subject
        $data['attendance_unrecorded'] = []; // students with no attendance at all on a course that weighs it
        $migRows = $data['rows'] ?? [];
        if (!empty($migRows)) {
            $enrollIds = collect($migRows)->map(fn($r) => $r->student_enroll_id)->filter()->unique()->all();

            // In-range absences (to pre-fill the input after a save)
            if (!empty($request->start_date) && !empty($request->end_date)) {
                $data['mig_absences'] = StudentAttendance::whereIn('subject_id', $data['group_member_ids'] ?? [(int) $request->subject])
                    ->whereIn('student_enroll_id', $enrollIds)
                    ->whereBetween('date', [$request->start_date, $request->end_date])
                    ->where('attendance', 2) // 2 = absent
                    ->selectRaw('student_enroll_id, COUNT(*) as cnt')
                    ->groupBy('student_enroll_id')
                    ->pluck('cnt', 'student_enroll_id')
                    ->toArray();
            }

            // Actual attendance mark = weight x (present+leave)/(present+leave+absent) over ALL dates
            // (mirrors ExamMarksSyncService so it equals the graded attendance component)
            // On a group sheet each student's attendance is on their own
            // course, weighted by that course's own distribution.
            $weight = (float) $data['attendance_weight'];
            $courseOf = collect($migRows)->mapWithKeys(fn ($r) => [$r->student_enroll_id => (int) $r->subject_id])->all();
            // each student's own course, programme and year
            $enrolOf = \App\Models\StudentEnroll::whereIn('id', $enrollIds)->get(['id', 'program_id', 'session_id'])->keyBy('id');
            $weightOf = [];
            $byRule = [];
            foreach ($enrollIds as $eid) {
                $e = $enrolOf[$eid] ?? null;
                $cid = $courseOf[$eid] ?? (int) $request->subject;
                $weightOf[$eid] = $byRule[$cid . ':' . ($e->program_id ?? '') . ':' . ($e->session_id ?? '')] ??= (float) (\App\Services\ResultContributionService::forEnrollment($e ?? $eid, $cid)['attendance'] ?? 0);
            }
            $grouped = StudentAttendance::whereIn('subject_id', $data['group_member_ids'] ?? [(int) $request->subject])
                ->whereIn('student_enroll_id', $enrollIds)
                ->get()
                ->groupBy('student_enroll_id');
            $data['mig_weights'] = $weightOf;
            // does attendance count toward the mark? said per programme, as each has its own distribution
            $titles = \App\Models\Program::whereIn('id', $enrolOf->pluck('program_id')->unique())->pluck('title', 'id');
            $data['attendance_counts'] = collect($weightOf)->map(fn ($w, $eid) => ['w' => round((float) $w, 2) + 0, 'p' => optional($enrolOf[$eid] ?? null)->program_id])
                ->groupBy('w')->map(fn ($g, $w) => ['weight' => (float) $w, 'students' => $g->count(),
                    'programs' => $g->pluck('p')->unique()->map(fn ($p) => $titles[$p] ?? null)->filter()->sort()->values()->all()])
                ->sortByDesc('weight')->values()->all();
            foreach ($enrollIds as $eid) {
                $weight  = $weightOf[$eid] ?? (float) $data['attendance_weight'];
                $recs    = $grouped->get($eid)?->where('subject_id', $courseOf[$eid] ?? (int) $request->subject) ?? collect();
                $present = $recs->whereIn('attendance', [1, 3])->count(); // present + leave
                $absent  = $recs->where('attendance', 2)->count();
                $total   = $present + $absent;
                $data['mig_actual_marks'][$eid] = $total > 0 ? round($weight * $present / $total, 2) : 0;
                // attendance counts for this course, yet nothing was ever recorded: the student gets 0 of it
                if ($weight > 0 && $total === 0) {
                    $data['attendance_unrecorded'][] = $eid;
                }
            }
        }

        // Absences typed and kept as a draft come back with their dates.
        $draftAttendance = $data['drafts']->pluck('attendance')->filter();
        if ($draftAttendance->isNotEmpty() && empty($request->start_date)) {
            $dates = $draftAttendance->first();
            $data['mig_start_date'] = $dates['start'] ?? null;
            $data['mig_end_date'] = $dates['end'] ?? null;
            $data['mig_total_classes'] = $dates['total'] ?? null;
            foreach ($sheet as $row) {
                $typed = optional($data['drafts']->get($row->id))->attendance;
                if ($typed) {
                    $data['mig_absences'][$row->student_enroll_id] = $typed['absences'];
                }
            }
        }

        // the sheet asks for classes attended: total classes - absences
        $T = (int) ($data['mig_total_classes'] ?? 0);
        if ($T > 0) {
            foreach ($data['mig_absences'] as $eid => $absent) {
                $data['mig_presents'][$eid] = max(0, $T - (int) $absent);
            }
        }
        if (!empty($request->start_date) && !empty($request->end_date) && $T > 0 && !empty($migRows)) {
            // students recorded in the range with no absence attended every class
            $inRange = StudentAttendance::whereIn('subject_id', $data['group_member_ids'] ?? [(int) $request->subject])
                ->whereIn('student_enroll_id', collect($migRows)->pluck('student_enroll_id')->unique()->all())
                ->whereBetween('date', [$request->start_date, $request->end_date])
                ->distinct()->pluck('student_enroll_id');
            foreach ($inRange as $eid) {
                $data['mig_presents'][$eid] ??= $T;
            }
        }
        $w = collect($data['mig_weights'])->map(fn ($v) => round((float) $v, 2) + 0)->unique()->sort()->values();
        $data['attendance_weight_label'] = $w->count() > 1 ? $w->implode(' ' . __('or') . ' ') : null;

        return view($this->view.'.marking', $data);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if ($why = $this->presentsToAbsences($request)) {
            Flasher::addError($why, __('msg_error'));

            return redirect()->back()->withInput();
        }
        $validated = $request->validate([
            'marks'         => 'nullable|array',
            // A mark had no rule on its VALUE at all, only on the array
            // around it. The per-exam ceiling cannot live here because it
            // belongs to the exam type, so it is checked below — this is the
            // cheap half that catches text and negatives before anything is
            // loaded.
            'marks.*'       => 'nullable|numeric|min:0',
            'notes'         => 'nullable|array',
            'subject'       => 'nullable|integer',
            'start_date'    => 'nullable|date',
            'end_date'      => 'nullable|date|after_or_equal:start_date',
            'total_classes' => 'nullable|integer|min:1',
            'absences'      => 'nullable|array',
            'absences.*'    => 'nullable|integer|min:0',
        ]);

        $marks = $validated['marks'] ?? [];
        $notes = $validated['notes'] ?? [];

        // Past the marks deadline, for this person and these students? Those rows
        // are dropped whatever the page showed: a sheet opened before the
        // deadline can still be sent after it.
        $closedNote = $this->dropClosed($request, $marks, $notes);
        $officeNote = $this->dropOfficeOnly($marks, $notes);
        if ($officeNote !== null) {
            $closedNote = $closedNote === null ? $officeNote : $closedNote . ' ' . $officeNote;
        }

        $examIds = collect([$marks, $notes])->flatMap(function ($items) {
            return is_array($items) ? array_keys($items) : [];
        })->unique()->filter()->values();

        if ($closedNote !== null) {
            $anythingLeft = $examIds->isNotEmpty() || collect($request->absences)->contains(fn ($v) => $v !== null && $v !== '');
            if (!$anythingLeft) {
                Flasher::addError($closedNote, __('msg_error'));

                return redirect()->back()->withInput();
            }
            Flasher::addWarning($closedNote, __('msg_warning'));
        }

        // Is an attendance migration bundled into this same Save?
        $migReady = $request->filled('start_date') && $request->filled('end_date')
            && $request->filled('total_classes')
            && is_array($request->absences)
            && collect($request->absences)->contains(fn($v) => $v !== null && $v !== '');

        if ($examIds->isEmpty() && !$migReady) {
            return redirect()->back();
        }

        $migSubjectId = $request->filled('subject') ? (int) $request->subject : null;

        // Block submission if mark distribution is not configured for a course
        // on the sheet. A course-group sheet carries several courses (each
        // student's own code), and every one of them needs its distribution.
        // Each student is checked against their own programme's distribution for the year.
        $checkPairs = $examIds->isNotEmpty()
            ? Exam::whereIn('exams.id', $examIds)->join('student_enrolls as se', 'se.id', '=', 'exams.student_enroll_id')
                ->distinct()->get(['exams.subject_id', 'se.program_id', 'se.session_id'])
                ->map(fn ($r) => [(int) $r->subject_id, (int) $r->program_id, (int) $r->session_id])->all()
            : array_map(fn ($id) => [$id, (int) $request->program ?: null, (int) $request->session ?: null], array_filter([$migSubjectId]));
        $unconfigured = array_values(array_unique(array_map(fn ($p) => $p[0], array_filter($checkPairs,
            fn ($p) => !\App\Services\ResultContributionService::isConfigured($p[0], $p[1], $p[2])))));
        if ($unconfigured) {
            $codes = Subject::whereIn('id', $unconfigured)->pluck('code')->implode(', ');
            Flasher::addError(__('Mark distribution has not been configured for :codes. Please configure it before submitting.', ['codes' => $codes]), 'Error');

            return redirect()->back()->withInput();
        }

        // Pre-validate the attendance migration BEFORE saving marks, so a bad date
        // range never leaves marks saved with the attendance half failing.
        $classDates = null;
        $T = 0;
        if ($migReady) {
            $startC = \Carbon\Carbon::parse($request->start_date);
            $endC   = \Carbon\Carbon::parse($request->end_date);
            $T      = (int) $request->total_classes;
            if ($startC->diffInDays($endC) > 31) {
                Flasher::addError(__('Date range cannot exceed 31 days.'), __('msg_error'));

                return redirect()->back()->withInput();
            }
            $classDates = $this->resolveClassDates($migSubjectId, $request->session, $request->program, $request->semester, $request->section, $startC, $endC, $T);
            if (count($classDates) < $T) {
                Flasher::addError(__('The selected date range only provides :n class day(s) but :t were entered. Widen the date range or reduce total classes.', ['n' => count($classDates), 't' => $T]), __('msg_error'));

                return redirect()->back()->withInput();
            }
            $classDates = array_slice($classDates, 0, $T);
        }

        // ── Eager-load ALL exams in one query to eliminate N+1 ──
        $allExams = Exam::with(['type', 'scriptCode', 'studentEnroll', 'studentEnroll.student'])
            ->whereIn('id', $examIds)
            ->get()
            ->keyBy('id');

        $blocked = [];
        $updatedCount = 0;
        $submittedCount = 0; // marks given; a student left blank is not one
        $currentUserId = Auth::guard('web')->id();
        $syncPairs = collect();

        // Would any of these marks contradict a resit that is already decided?
        //
        // Nothing in this system re-decides a resit once it is completed, so a
        // mark that disagrees with one leaves the record arguing with itself for
        // ever. The proposed marks are applied inside a transaction that is
        // always rolled back, purely to learn what the totals would become -
        // that uses the real sync service rather than a second copy of the
        // weighted sum, and it means a refusal lands before anything is written.
        $markGuard = app(\App\Services\Assessment\MarkChangeGuard::class);
        $markRefusals = [];

        /*
         * Is each mark one a marker could have meant?
         *
         * Before the dry run, because a mark above its exam type's maximum is
         * refused on its own terms and there is no point asking the guard what
         * the totals would become from a figure that cannot stand. The ceiling
         * belongs to the exam type — Final 60, CA 30 — so it is read per exam
         * rather than taken from the request.
         *
         * These join $markRefusals so they travel the path this screen already
         * has, and the marker is told which student and which figure.
         */
        foreach ($examIds as $examId) {
            $exam = $allExams->get($examId);

            if (!$exam || $exam->marks_locked) {
                continue;
            }

            $refusal = \App\Support\ExamMark::refusal(
                $marks[$examId] ?? null,
                $exam->outOf()
            );

            if ($refusal === null) {
                continue;
            }

            $who = trim(optional($exam->studentEnroll?->student)->first_name . ' '
                . optional($exam->studentEnroll?->student)->last_name)
                ?: ($exam->studentEnroll?->matricule ?? ('#' . $examId));

            $markRefusals[] = $who . ': ' . $refusal;
        }

        if ($markRefusals !== []) {
            Flasher::addError(implode(' ', array_slice(array_unique($markRefusals), 0, 3)), __('msg_error'));

            // withInput, or a refused save costs the marker a column of up to
            // 88 figures they have just typed.
            return redirect()->back()->withInput();
        }

        \Illuminate\Support\Facades\DB::beginTransaction();

        try {
            $touched = [];

            foreach ($allExams as $dryExam) {
                if (!array_key_exists($dryExam->id, $marks)) {
                    continue;
                }

                // Skip exactly what the save loop below skips. Asking about a
                // mark that would never be written means refusing a sheet over
                // a row the lecturer was not changing.
                if ($dryExam->marks_locked) {
                    continue;
                }

                if (($dryExam->type->is_final ?? false) && !$dryExam->scriptCode) {
                    continue;
                }

                // The same cast as the real save below: the guard has to be
                // asked about the figures that will actually be written.
                $dryExam->achieve_marks = \App\Support\ExamMark::toStore($marks[$dryExam->id]);
                $dryExam->save();
                $touched[$dryExam->student_enroll_id . '-' . $dryExam->subject_id] =
                    ['enroll' => $dryExam->student_enroll_id, 'subject' => $dryExam->subject_id];
            }

            foreach ($touched as $pair) {
                \App\Services\ExamMarksSyncService::sync((int) $pair['enroll'], (int) $pair['subject']);

                $peek = \App\Models\SubjectMarking::with(['studentEnroll.semester', 'studentEnroll.student', 'subject'])
                    ->where('student_enroll_id', $pair['enroll'])
                    ->where('subject_id', $pair['subject'])
                    ->first();

                if (!$peek || !$peek->studentEnroll) {
                    continue;
                }

                foreach ($markGuard->blockers($peek->studentEnroll, $peek->subject, (float) $peek->total_marks) as $reason) {
                    $markRefusals[] = trim(optional($peek->studentEnroll->student)->first_name . ' '
                        . optional($peek->studentEnroll->student)->last_name) . ': ' . $reason;
                }
            }
        } finally {
            // Always. This transaction exists only to ask the question.
            \Illuminate\Support\Facades\DB::rollBack();
        }

        if ($markRefusals !== []) {
            Flasher::addError(implode(' ', array_slice(array_unique($markRefusals), 0, 3)), __('msg_error'));

            return redirect()->back()->withInput();
        }

        // The dry run mutated these in memory; reload before the real save.
        //
        // keyBy('id') must be rebuilt: the save loop below looks each exam up by
        // id, so reindexing this collection stops every mark being written -
        // silently, with the screen still reporting success.
        $allExams = $allExams->map(fn ($exam) => $exam->fresh())->filter()->keyBy('id');

        // ── Wrap in a DB transaction for atomicity ──
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            foreach ($examIds as $examId) {
                $markValue = $marks[$examId] ?? null;
                $noteValue = $notes[$examId] ?? null;

                $exam = $allExams->get($examId);

                if (!$exam) {
                    continue;
                }

                // Check lock status
                if ($exam->marks_locked) {
                    continue;
                }

                if (($exam->type->is_final ?? false) && !$exam->scriptCode) {
                    $blocked[] = $exam->studentEnroll?->matricule ?? $exam->studentEnroll?->student?->student_id;
                    continue;
                }

                // Cast in one place rather than at the assignment, so the
                // column never sees a raw request value.
                $exam->achieve_marks = \App\Support\ExamMark::toStore($markValue);
                // A submitted mark locks. A student left blank does not: their
                // box stays open so the lecturer can still give the mark.
                $exam->marks_locked = $exam->achieve_marks === null ? 0 : 1;
                $exam->note = $noteValue;
                $exam->updated_by = $currentUserId;

                // Auto-set contribution if missing or zero
                if (empty($exam->contribution) || $exam->contribution == 0) {
                    $contribution = \App\Services\ResultContributionService::getExamTypeContribution(
                        $exam->subject_id,
                        $exam->exam_type_id,
                        optional($exam->studentEnroll)->program_id,
                        optional($exam->studentEnroll)->session_id
                    );
                    if ($contribution > 0) {
                        // the mark was typed against the "out of" shown, which follows the weight from now on: keep its percentage
                        $shown = $exam->outOf();
                        if ($exam->achieve_marks !== null && $shown > 0 && abs($shown - (float) $contribution) > 0.005) {
                            $exam->achieve_marks = min((float) $contribution, round((float) $exam->achieve_marks * (float) $contribution / $shown, 2));
                        }
                        $exam->contribution = $contribution;
                    }
                }

                $changed = $exam->isDirty(['achieve_marks', 'note']);

                if ($changed) {
                    $exam->updated_by = $currentUserId;
                }

                $exam->save();

                if ($changed) {
                    $updatedCount++;
                    $submittedCount += $exam->achieve_marks === null ? 0 : 1;
                }

                // Collect sync pairs from the already-loaded exam (no extra query)
                $key = $exam->student_enroll_id . '-' . $exam->subject_id;
                if (!$syncPairs->has($key)) {
                    $syncPairs->put($key, ['enroll' => $exam->student_enroll_id, 'subject' => $exam->subject_id]);
                }
            }

            // What was submitted is no longer a draft.
            ExamMarkDraft::whereIn('exam_id', $examIds->all())->delete();

            \Illuminate\Support\Facades\DB::commit();
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            Flasher::addError('An error occurred while saving marks. Please try again. (' . class_basename($e) . ')', 'Error');

            return redirect()->back()->withInput();
        }

        // marks that had been sent back are in again
        \App\Services\Academic\MarksReturn::submitted($examIds->all(), (int) $currentUserId);

        if (!empty($blocked)) {
            $blockedList = collect($blocked)->filter()->unique()->implode(', ');
            Flasher::addWarning(__('Student exam IDs are missing for some records. Please contact the administrator to configure them before submitting marks.'), __('msg_warning'));

            if (!empty($blockedList)) {
                Flasher::addWarning(__('Affected student IDs: :list', ['list' => $blockedList]), __('msg_warning'));
            }
        }

        if ($updatedCount > 0) {
            Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

            // Flash detailed success data so the view can show a prominent success modal
            $firstExamModel = $allExams->first();
            session()->flash('marks_saved', [
                'count'   => $submittedCount,
                'subject' => ($firstExamModel->subject->code ?? '') . ' - ' . ($firstExamModel->subject->title ?? ''),
                'type'    => $firstExamModel->type->title ?? '',
                'blocked' => count($blocked),
                'open'    => $allExams->filter(fn ($e) => !$e->marks_locked && $e->achieve_marks === null)->count() - count($blocked),
            ]);
        }

        // ── Apply the bundled attendance migration (same Save) ──
        $attendanceEnrolls = [];
        if ($migReady && $classDates) {
            \Illuminate\Support\Facades\DB::beginTransaction();
            try {
                // On a course-group sheet each student's attendance goes on the
                // course they are enrolled for (AGE118H or MGT1101H), never on
                // the course the sheet was opened with.
                $attendanceCourse = $this->attendanceCourses($migSubjectId, array_keys((array) $request->absences));
                foreach ($attendanceCourse as $courseId => $enrollIds) {
                    $subset = array_intersect_key($request->absences, array_flip($enrollIds));
                    foreach ($this->applyAttendanceMigration($courseId, $classDates, $subset, $T, $currentUserId) as $eid) {
                        $attendanceEnrolls[$eid] = $courseId;
                    }
                }
                \Illuminate\Support\Facades\DB::commit();
                if (!empty($attendanceEnrolls)) {
                    Flasher::addSuccess(__(':n student attendance record-set(s) saved, :t class(es) each.', ['n' => count($attendanceEnrolls), 't' => $T]), __('msg_success'));
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\DB::rollBack();
                Flasher::addError(__('An error occurred while saving attendance.') . ' (' . class_basename($e) . ')', __('msg_error'));
            }
        }

        // Sync marks- and attendance-affected students once each
        $syncPairs = $syncPairs->keyBy(fn($p) => $p['enroll'] . '-' . $p['subject']);
        foreach ($attendanceEnrolls as $eid => $courseId) {
            $syncPairs->put($eid . '-' . $courseId, ['enroll' => $eid, 'subject' => $courseId]);
        }
        foreach ($syncPairs as $pair) {
            \App\Services\ExamMarksSyncService::sync((int) $pair['enroll'], (int) $pair['subject']);
        }

        // Keep the same filtered screen and (if used) the attendance panel populated
        if ($request->filled('subject')) {
            $params = [
                'faculty'  => $request->faculty,  'program'  => $request->program,
                'session'  => $request->session,  'semester' => $request->semester,
                'section'  => $request->section,  'subject'  => $request->subject,
                'type'     => $request->type ?? $request->exam_type,
            ];
            if ($request->boolean('cross_program')) {
                $params['cross_program'] = 1;
            }
            if ($migReady) {
                $params['start_date']    = $request->start_date;
                $params['end_date']      = $request->end_date;
                $params['total_classes'] = $T;
            }
            return redirect()->route('admin.exam-marking.index', $params);
        }

        return redirect()->back();
    }

    /**
     * Keep what is typed on the sheet without submitting it, so the lecturer
     * can stop and carry on later. Nothing reaches the results: drafts live in
     * their own table and only the sheet reads them. Saving a draft again
     * replaces it.
     */
    public function draft(Request $request)
    {
        if ($why = $this->presentsToAbsences($request)) {
            return response()->json(['ok' => false, 'message' => $why], 422);
        }
        $data = $request->validate([
            'marks' => 'nullable|array',
            'notes' => 'nullable|array',
            'notes.*' => 'nullable|string|max:1000',
            'absences' => 'nullable|array',
            'absences.*' => 'nullable|integer|min:0',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'total_classes' => 'nullable|integer|min:1',
        ]);
        $marks = $data['marks'] ?? [];
        $notes = $data['notes'] ?? [];
        $closedNote = $this->dropClosed($request, $marks, $notes);
        $officeNote = $this->dropOfficeOnly($marks, $notes);
        if ($officeNote !== null) {
            $closedNote = $closedNote === null ? $officeNote : $closedNote . ' ' . $officeNote;
        }
        $absences = (array) $request->absences;

        $exams = Exam::with(['type', 'scriptCode', 'studentEnroll.student'])
            ->whereIn('id', array_unique(array_merge(array_keys($marks), array_keys($notes))))
            ->where(fn ($q) => $q->whereNull('marks_locked')->orWhere('marks_locked', 0))->get();

        $kept = 0;
        $refused = [];
        $userId = Auth::guard('web')->id();

        \Illuminate\Support\Facades\DB::transaction(function () use ($exams, $marks, $notes, $absences, $data, $userId, &$kept, &$refused) {
            foreach ($exams as $exam) {
                if (optional($exam->type)->is_final && !$exam->scriptCode) {
                    continue;
                }
                $typed = $marks[$exam->id] ?? null;
                $why = \App\Support\ExamMark::refusal($typed, $exam->outOf());
                if ($why !== null) {
                    // a final sheet is anonymous: its students are known by their script code only
                    $who = optional($exam->type)->is_final ? $exam->scriptCode->anonymous_code
                        : trim(optional(optional($exam->studentEnroll)->student)->first_name . ' ' . optional(optional($exam->studentEnroll)->student)->last_name);
                    $refused[] = $who . ': ' . $why;
                    continue;
                }
                $mark = \App\Support\ExamMark::toStore($typed);
                $note = trim((string) ($notes[$exam->id] ?? '')) ?: null;
                $absent = $absences[$exam->student_enroll_id] ?? null;
                $attendance = $absent === null || $absent === '' ? null : [
                    'absences' => (int) $absent, 'start' => $data['start_date'] ?? null,
                    'end' => $data['end_date'] ?? null, 'total' => $data['total_classes'] ?? null,
                ];

                $saved = $exam->achieve_marks === null ? null : (float) $exam->achieve_marks;
                if ($mark === $saved && $note === (trim((string) $exam->note) ?: null) && $attendance === null) {
                    ExamMarkDraft::where('exam_id', $exam->id)->delete();
                    continue;
                }
                ExamMarkDraft::updateOrCreate(['exam_id' => $exam->id],
                    ['mark' => $mark, 'note' => $note, 'attendance' => $attendance, 'saved_by' => $userId]);
                $kept += $mark === null ? 0 : 1;
            }
        });

        if ($closedNote !== null && $exams->isEmpty()) {
            return response()->json(['ok' => false, 'message' => $closedNote], 422);
        }

        return response()->json([
            'ok' => true,
            'saved' => $kept,
            'message' => trans_choice('{0} Draft saved at :time.|{1} Draft saved at :time: 1 mark, not submitted yet.|[2,*] Draft saved at :time: :count marks, not submitted yet.', $kept, ['count' => $kept, 'time' => now()->format('H:i')]),
            'refused' => $refused,
            'closed' => $closedNote,
        ]);
    }

    /**
     * The CA sheet asks for the classes each student ATTENDED (what a register
     * counts). The attendance is still recorded as present/absent per class, so
     * it is turned into absences here, once, for every save: absences = total
     * classes - classes attended. Returns an error to show, or null.
     */
    protected function presentsToAbsences(Request $request): ?string
    {
        if (!is_array($request->presents)) {
            return null;
        }
        $typed = array_filter($request->presents, fn ($v) => $v !== null && $v !== '');
        if (!$typed) {
            $request->merge(['absences' => []]);

            return null;
        }
        $T = (int) $request->total_classes;
        if ($T < 1) {
            return __('Set the total classes held before typing the classes each student attended.');
        }
        $absences = [];
        $tooMany = [];
        foreach ($typed as $enrollId => $present) {
            if (!is_numeric($present) || (int) $present != $present || (int) $present < 0) {
                return __('Classes attended must be a whole number, 0 or more.');
            }
            if ((int) $present > $T) {
                $tooMany[] = (int) $enrollId;
                continue;
            }
            $absences[(int) $enrollId] = $T - (int) $present;
        }
        if ($tooMany) {
            $names = \App\Models\StudentEnroll::with('student')->whereIn('id', $tooMany)->get()
                ->map(fn ($e) => trim(optional($e->student)->first_name . ' ' . optional($e->student)->last_name))->filter()->implode(', ');

            return __('A student cannot attend more classes than were held (:total): :names.', ['total' => $T, 'names' => $names ?: count($tooMany)]);
        }
        $request->merge(['absences' => $absences]);

        return null;
    }

    /**
     * Take out of a save the marks this person may not type: a course whose
     * marks the records office types (a marks duty with the lecturer's entry
     * switched off) is read-only for its own lecturer. Returns a note, or null.
     */
    protected function dropOfficeOnly(array &$marks, array &$notes): ?string
    {
        $ids = array_unique(array_merge(array_keys($marks), array_keys($notes)));
        if (!$ids) {
            return null;
        }
        $user = Auth::guard('web')->user();
        $rows = \Illuminate\Support\Facades\DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')
            ->whereIn('x.id', $ids)->get(['x.id', 'x.subject_id', 'e.program_id']);
        $who = null;
        foreach ($rows as $r) {
            if (!\App\Services\Academic\StaffDuties::mayTypeMarks($user, (int) $r->subject_id, (int) $r->program_id)) {
                $who ??= \App\Services\Academic\StaffDuties::marksLockedBy((int) $r->subject_id, (int) $r->program_id);
                unset($marks[$r->id], $notes[$r->id]);
            }
        }

        return $who ? __('The marks of this course are typed by the records office (:who). What you typed was not saved.', ['who' => $who->name ?? trim($who->first_name . ' ' . $who->last_name)]) : null;
    }

    /**
     * Take out of a save the rows whose marks deadline is over for this person,
     * and say so. The absences typed on a CA sheet close with its marks.
     */
    protected function dropClosed(Request $request, array &$marks, array &$notes): ?string
    {
        $user = Auth::guard('web')->user();
        $rules = app(\App\Services\Academic\MarksDeadlines::class);

        $closed = $rules->closedExams(array_merge(array_keys($marks), array_keys($notes)), $user);
        $marks = array_diff_key($marks, $closed);
        $notes = array_diff_key($notes, $closed);

        $absences = array_filter((array) $request->absences, fn ($v) => $v !== null && $v !== '');
        $closedEnrols = [];
        if ($absences) {
            $type = (int) ($request->type ?? $request->exam_type) ?: null;
            $closedEnrols = $rules->closedEnrolments(array_keys($absences), (int) $request->subject ?: null, $type, $user);
            $request->merge(['absences' => array_diff_key((array) $request->absences, $closedEnrols)]);
        }

        $deadline = reset($closed) ?: reset($closedEnrols);

        return $deadline ? $deadline->closedNote() : null;
    }

    /**
     * Unlock marks for a student exam.
     */
    public function unlock(Request $request)
    {
        $request->validate([
            'exam_id' => 'required|integer',
        ]);

        if (!Auth::user()->can('subject-marking-unlock')) {
            return response()->json(['message' => 'Permission denied'], 403);
        }

        $exam = Exam::find($request->exam_id);

        if ($exam) {
            // Check if the marking is published and not unpublished
            $subjectMarking = \App\Models\SubjectMarking::where('student_enroll_id', $exam->student_enroll_id)
                ->where('subject_id', $exam->subject_id)
                ->first();

            if ($subjectMarking && 
                $subjectMarking->workflow_state === \App\Models\SubjectMarking::STATE_PUBLISHED && 
                $subjectMarking->is_published_override !== false) {
                return response()->json(['message' => 'Cannot unlock marks for a published result. Please unpublish first.'], 403);
            }

            $exam->marks_locked = 0;
            $exam->save();
            return response()->json(['message' => 'Unlocked successfully', 'status' => 'success']);
        }

        return response()->json(['message' => 'Record not found'], 404);
    }

    /**
     * Bulk unlock marks for student exams.
     */
    public function bulkUnlock(Request $request)
    {
        $request->validate([
            'exam_ids' => 'required|array',
        ]);

        if (!Auth::user()->can('subject-marking-unlock')) {
            return response()->json(['message' => 'Permission denied'], 403);
        }

        $exams = Exam::whereIn('id', $request->exam_ids)->get();
        $unlockedCount = 0;
        $skippedCount = 0;

        foreach ($exams as $exam) {
            $subjectMarking = \App\Models\SubjectMarking::where('student_enroll_id', $exam->student_enroll_id)
                ->where('subject_id', $exam->subject_id)
                ->first();

            if ($subjectMarking && 
                $subjectMarking->workflow_state === \App\Models\SubjectMarking::STATE_PUBLISHED && 
                $subjectMarking->is_published_override !== false) {
                $skippedCount++;
                continue;
            }

            $exam->marks_locked = 0;
            $exam->save();
            $unlockedCount++;
        }

        if ($unlockedCount > 0) {
            $message = "$unlockedCount records unlocked successfully.";
            if ($skippedCount > 0) {
                $message .= " $skippedCount records were skipped because their results are published.";
            }
            return response()->json(['message' => $message, 'status' => 'success']);
        }

        if ($skippedCount > 0) {
            return response()->json(['message' => 'Cannot unlock marks for published results. Please unpublish first.'], 403);
        }

        return response()->json(['message' => 'Records not found or already unlocked'], 404);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function result(Request $request)
    {
        //
        $data['title'] = trans_choice('module_exam_result', 1);
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;


        if(!empty($request->faculty) || $request->faculty != null){
            $data['selected_faculty'] = $faculty = $request->faculty;
        }
        else{
            $data['selected_faculty'] = '0';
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

        if(!empty($request->semester) || $request->semester != null){
            $data['selected_semester'] = $semester = $request->semester;
        }
        else{
            $data['selected_semester'] = '0';
        }

        if(!empty($request->section) || $request->section != null){
            $data['selected_section'] = $section = $request->section;
        }
        else{
            $data['selected_section'] = '0';
        }

        if(!empty($request->subject) || $request->subject != null){
            $data['selected_subject'] = $subject = $request->subject;
        }
        else{
            $data['selected_subject'] = '0';
        }

        if(!empty($request->type) || $request->type != null){
            $data['selected_type'] = $type = $request->type;
        }
        else{
            $data['selected_type'] = '0';
        }


        // Filter Search
        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['types'] = ExamType::where('status', '1')->orderBy('title', 'asc')->get();
        $data['grades'] = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();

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

        if(!empty($request->program) && $request->program != '0' && !empty($request->session) && $request->session != '0'){
            // Access Data
            $authUser = Auth::guard('web')->user();
            $teacher_id = $authUser->id;
            $superAdmin = $authUser->hasRole('Super Admin');

            // Filter Subject
            $subjects = Subject::where('status', '1');
            $subjects->with('classes')->whereHas('classes', function ($query) use ($teacher_id, $session, $superAdmin){
                if(isset($session)){
                    $query->where('session_id', $session);
                }
                if(!$superAdmin){
                    \App\Services\Academic\StaffDuties::constrainClasses($query, $teacher_id, \App\Services\Academic\StaffDuties::MARKS);
                }
            });
            $subjects->with('programs')->whereHas('programs', function ($query) use ($program){
                $query->where('program_id', $program);
            });
            $data['subjects'] = $subjects->orderBy('code', 'asc')->get();
        }


        // Exam Result
        if(!empty($request->program) && !empty($request->session) && !empty($request->subject) && !empty($request->type)){

            // Check Subject Access
            $subject_check = Subject::where('id', $subject);
            $subject_check->with('classes')->whereHas('classes', function ($query) use ($teacher_id, $session, $superAdmin){
                if(isset($session)){
                    $query->where('session_id', $session);
                }
                if(!$superAdmin){
                    \App\Services\Academic\StaffDuties::constrainClasses($query, $teacher_id, \App\Services\Academic\StaffDuties::MARKS);
                }
            })->firstOrFail();


            // Exams
            $exams = Exam::where('id', '!=', null);

            if(!empty($request->program) && !empty($request->session)){

                $exams->with('studentEnroll')->whereHas('studentEnroll', function ($query) use ($program, $session, $semester, $section){
                    // Live enrolments only - status 0 is a superseded
                    // enrolment or a placeholder, and its exam rows are
                    // leftovers. Same rule as index() and checkStatus().
                    $query->whereIn('status', [1, 2]);
                    if($program != '0'){
                        $query->where('program_id', $program);
                    }
                    if($session != '0'){
                        $query->where('session_id', $session);
                    }
                    if($semester != '0'){
                        $query->where('semester_id', $semester);
                    }
                    if($section != '0'){
                        $query->where('section_id', $section);
                    }
                });
            }
            if(!empty($request->subject) && $request->subject != '0'){
                $exams->where('subject_id', $subject);
            }
            if(!empty($request->type) && $request->type != '0'){
                $exams->where('exam_type_id', $type);
            }
            $exams->with('studentEnroll.student')->whereHas('studentEnroll.student', function ($query){
                $query->orderBy('matricule', 'asc');
            });

            $rows = $exams->get();

            // Group by unique matricule - keep only latest exam per matricule
            $uniqueMatricules = $rows->groupBy(function($item) {
                return $item->studentEnroll->matricule;
            })->map(function($group) {
                return $group->sortByDesc('id')->first();
            })->values();

            // Array Sorting
            $data['rows'] = $uniqueMatricules->sortBy(function($query){

               return $query->studentEnroll->matricule ?? $query->studentEnroll->student->student_id;

            })->all();
        }


        return view($this->view.'.result', $data);
    }

    /**
     * Get courses assigned to the current lecturer via ClassRoutine for the current session.
     * Groups courses by program and year for easy navigation.
     *
     * @return \Illuminate\Support\Collection
     */
    /**
     * The courses this lecturer teaches in the current session.
     *
     * The gathering is Academic\AssignedCourses - this was a local copy of it.
     * What stays here is particular to this screen: courses whose results are
     * already fully published are dropped, so the quick list shows what still
     * needs doing. They remain reachable through the filters below, and the
     * "Show all" toggle brings them back.
     */
    protected function getMyAssignedCourses($showAll = false)
    {
        $currentSession = \App\Services\Academic\AssignedCourses::currentSession();
        $grouped = \App\Services\Academic\AssignedCourses::forUser(
            \Illuminate\Support\Facades\Auth::guard('web')->id(), \App\Services\Academic\StaffDuties::MARKS
        );

        // Drives the "Show all" toggle and the empty state.
        $this->myAssignedUnfilteredCount = \App\Services\Academic\AssignedCourses::countCourses($grouped);

        if ($showAll || !$currentSession) {
            return $grouped;
        }

        $sessionId = $currentSession->id;

        return $grouped
            ->map(function ($program) use ($sessionId) {
                $program['subjects'] = $program['subjects']
                    ->reject(fn ($subject) => $this->isCourseFullyPublished($program['program_id'], $sessionId, $subject))
                    ->values();

                return $program;
            })
            ->filter(fn ($program) => $program['subjects']->isNotEmpty())
            ->values();
    }

    /**
     * Whether a "My Assigned Courses" subject entry is fully published — i.e. every configured
     * exam type is published (ExamPublishingState) for every regular semester + section the
     * course is taught in this session. Unconfigured courses are never "fully published".
     */
    private function isCourseFullyPublished($programId, $sessionId, array $subjectData): bool
    {
        $examTypeIds = array_keys(\App\Services\ResultContributionService::getSubjectContributions($subjectData['subject_id'], $programId, $sessionId)['exam_types']);
        if (empty($examTypeIds)) {
            return false; // not configured -> keep visible
        }

        $semesterIds = collect($subjectData['semesters'] ?? [])
            ->reject(fn($s) => (bool) ($s->is_resit ?? false))
            ->pluck('id')->filter()->unique()->values()->all();
        if (empty($semesterIds)) {
            return false;
        }

        $sectionIds = collect($subjectData['sections'] ?? [])->pluck('id')->filter()->unique()->values()->all();
        if (empty($sectionIds)) {
            $sectionIds = [null]; // course has no section -> single bucket
        }

        $published = \App\Models\ExamPublishingState::where('program_id', $programId)
            ->where('session_id', $sessionId)
            ->where('subject_id', $subjectData['subject_id'])
            ->where('workflow_state', \App\Models\ExamPublishingState::STATE_PUBLISHED)
            ->get(['semester_id', 'section_id', 'exam_type_id']);
        if ($published->isEmpty()) {
            return false;
        }

        // Every (semester × section × exam type) triple must have a matching published row.
        // A published row with section_id null/0 counts as "all sections".
        foreach ($semesterIds as $sem) {
            foreach ($sectionIds as $sec) {
                foreach ($examTypeIds as $et) {
                    $covered = $published->first(function ($row) use ($sem, $sec, $et) {
                        return (int) $row->semester_id === (int) $sem
                            && (int) $row->exam_type_id === (int) $et
                            && ($row->section_id === null || (int) $row->section_id === 0 || (int) $row->section_id === (int) $sec);
                    });
                    if (!$covered) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Check marking status for a specific subject/semester/section/exam type combination
     */
    public function checkStatus(Request $request)
    {
        $subjectId = $request->subject_id;
        $semesterId = $request->semester_id;
        $sectionId = $request->section_id;
        $examTypeId = $request->exam_type_id;
        $sessionId = $request->session_id;
        
        if (!$subjectId || !$semesterId || !$examTypeId) {
            return response()->json([
                'status' => 'incomplete',
                'message' => 'Please complete all selections'
            ]);
        }
        
        // Get enrolled students for this combination
        $enrollQuery = StudentEnroll::whereIn('status', [1, 2])
            ->whereHas('program', function($q) use ($semesterId) {
                $q->whereHas('semesters', function($sq) use ($semesterId) {
                    $sq->where('semester_id', $semesterId);
                });
            });
        
        if ($sessionId) {
            $enrollQuery->where('session_id', $sessionId);
        }
        
        if ($sectionId && $sectionId != '0') {
            $enrollQuery->where('section_id', $sectionId);
        }
        
        // Get student enrolls that have this subject
        $enrollQuery->whereHas('subjects', function($q) use ($subjectId) {
            $q->where('subject_id', $subjectId);
        });
        
        $totalStudents = $enrollQuery->count();
        
        if ($totalStudents == 0) {
            return response()->json([
                'status' => 'no_students',
                'message' => 'No students enrolled',
                'icon' => 'fas fa-user-slash',
                'color' => 'secondary',
                'total' => 0,
                'marked' => 0,
                'pending' => 0
            ]);
        }
        
        // Get exam records for this combination
        $studentEnrollIds = $enrollQuery->pluck('id');
        
        $examRecords = Exam::where('subject_id', $subjectId)
            ->where('exam_type_id', $examTypeId)
            ->whereIn('student_enroll_id', $studentEnrollIds)
            ->get();
        
        $marksEntered = $examRecords->whereNotNull('achieve_marks')->count();
        $drafted = ExamMarkDraft::whereIn('exam_id', $examRecords->whereNull('achieve_marks')->pluck('id'))->whereNotNull('mark')->count();
        $inDraft = $drafted ? ' · ' . __(':n in draft', ['n' => $drafted]) : '';
        $lockedCount = $examRecords->where('marks_locked', 1)->count();
        $pendingCount = $totalStudents - $marksEntered;
        
        // Calculate average if marks exist
        $avgMarks = null;
        if ($marksEntered > 0) {
            $totalMarks = $examRecords->whereNotNull('achieve_marks')->sum('achieve_marks');
            $avgMarks = round($totalMarks / $marksEntered, 1);
        }
        
        // Determine status
        if ($marksEntered == 0) {
            return response()->json([
                'status' => 'not_taken',
                'message' => $drafted ? __('Not submitted yet') . $inDraft : 'Marks not entered yet',
                'icon' => 'fas fa-clock',
                'color' => 'warning',
                'total' => $totalStudents,
                'marked' => 0,
                'pending' => $totalStudents,
                'locked' => 0,
                'avg' => null
            ]);
        } elseif ($pendingCount > 0) {
            return response()->json([
                'status' => 'partial',
                'message' => $marksEntered . '/' . $totalStudents . ' entered' . $inDraft,
                'icon' => 'fas fa-user-clock',
                'color' => 'info',
                'total' => $totalStudents,
                'marked' => $marksEntered,
                'pending' => $pendingCount,
                'locked' => $lockedCount,
                'avg' => $avgMarks
            ]);
        } else {
            $isLocked = $lockedCount == $totalStudents;
            return response()->json([
                'status' => 'completed',
                'message' => $isLocked ? 'Completed & Locked' : 'All entered',
                'icon' => $isLocked ? 'fas fa-lock' : 'fas fa-check-circle',
                'color' => 'success',
                'total' => $totalStudents,
                'marked' => $marksEntered,
                'pending' => 0,
                'locked' => $lockedCount,
                'avg' => $avgMarks
            ]);
        }
    }

    /**
     * Inline attendance migration (CA / non-final only).
     *
     * The lecturer supplies a date range, the total number of classes held (T),
     * and per-student absence counts (A). The system places T real
     * StudentAttendance rows per student on actual class days (from the
     * lecturer's ClassRoutine timetable when available, else weekdays in the
     * range): A absent (2) + (T-A) present (1). Re-running clears the subject's
     * rows in the range first (idempotent). Each student is then re-synced so
     * the attendance component of the grade reflects the records.
     */
    public function attendanceMigration(Request $request)
    {
        if ($why = $this->presentsToAbsences($request)) {
            Flasher::addError($why, __('msg_error'));

            return redirect()->back()->withInput();
        }
        $request->validate([
            'subject'       => 'required|exists:subjects,id',
            'exam_type'     => 'required|exists:exam_types,id',
            'start_date'    => 'required|date',
            'end_date'      => 'required|date|after_or_equal:start_date',
            'total_classes' => 'required|integer|min:1',
            'absences'      => 'required|array',
            'absences.*'    => 'nullable|integer|min:0',
        ]);

        // It belongs to the CA, so it closes with the CA marks deadline.
        $noMarks = [];
        $noNotes = [];
        $closedNote = $this->dropClosed($request, $noMarks, $noNotes);
        if ($closedNote !== null) {
            Flasher::addWarning($closedNote, __('msg_warning'));
            if (!collect($request->absences)->contains(fn ($v) => $v !== null && $v !== '')) {
                return redirect()->back();
            }
        }

        $subjectId = (int) $request->subject;
        $T         = (int) $request->total_classes;
        $start     = $request->start_date;
        $end       = $request->end_date;

        // Attendance only applies to continuous assessment (non-final) exam types
        $examType = ExamType::find($request->exam_type);
        if ($examType && $examType->is_final) {
            Flasher::addError(__('Attendance migration is only available for continuous assessment (non-final) exam types.'), __('msg_error'));
            return redirect()->back();
        }

        // Require mark distribution configured (consistent with marking/attendance guards)
        if (!\App\Services\ResultContributionService::isConfigured($subjectId, (int) $request->program ?: null, (int) $request->session ?: null)) {
            Flasher::addError('Mark distribution has not been configured for this course. Please configure it before migrating attendance.', 'Error');
            return redirect()->back();
        }

        $startCarbon = \Carbon\Carbon::parse($start);
        $endCarbon   = \Carbon\Carbon::parse($end);

        // 31-day guard (same as bulk migration)
        if ($startCarbon->diffInDays($endCarbon) > 31) {
            Flasher::addError(__('Date range cannot exceed 31 days.'), __('msg_error'));
            return redirect()->back();
        }

        // Resolve the class dates (shared by all students)
        $classDates = $this->resolveClassDates(
            $subjectId,
            $request->session,
            $request->program,
            $request->semester,
            $request->section,
            $startCarbon,
            $endCarbon,
            $T
        );

        if (count($classDates) < $T) {
            Flasher::addError(
                __('The selected date range only provides :n class day(s) but :t were entered. Widen the date range or reduce total classes.', ['n' => count($classDates), 't' => $T]),
                __('msg_error')
            );
            return redirect()->back();
        }

        $classDates = array_slice($classDates, 0, $T);

        $created_by = Auth::guard('web')->id();

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $processedEnrolls = $this->applyAttendanceMigration($subjectId, $classDates, $request->absences, $T, $created_by);
            \Illuminate\Support\Facades\DB::commit();
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            Flasher::addError(__('An error occurred while migrating attendance.') . ' (' . class_basename($e) . ')', __('msg_error'));
            return redirect()->back();
        }

        // Sync each processed student's attendance component into subject_markings
        foreach ($processedEnrolls as $enrollId) {
            \App\Services\ExamMarksSyncService::sync((int) $enrollId, $subjectId);
        }

        Flasher::addSuccess(
            __(':n student record-set(s) migrated, :t class(es) each.', ['n' => count($processedEnrolls), 't' => $T]),
            __('msg_success')
        );

        // Redirect back to the marking screen keeping all filters + the migration
        // inputs, so the panel stays populated and the saved absences/scores show.
        return redirect()->route('admin.exam-marking.index', [
            'faculty'       => $request->faculty,
            'program'       => $request->program,
            'session'       => $request->session,
            'semester'      => $request->semester,
            'section'       => $request->section,
            'subject'       => $request->subject,
            'type'          => $request->exam_type,
            'start_date'    => $start,
            'end_date'      => $end,
            'total_classes' => $T,
        ]);
    }

    /**
     * For CA (non-final) exam types, ensure every enrolled student has a "present"
     * exam row for the subject + type, so the marking screen can list them and
     * their marks count toward the grade WITHOUT requiring the exam-attendance
     * step first. Missing rows are created present; existing rows that were marked
     * absent are flipped to present. Idempotent; failures are logged, not fatal.
     */
    private function ensureCaExamRows($subjectId, $type, $examType, array $scope, $teacherId): void
    {
        try {
            $maxMarks     = (float) ($examType->marks ?? 0);

            // Live enrolments, which here means active AND completed - the same
            // [1, 2] the marking roll itself admits. A resit sitting is filed as
            // completed (status 2), so narrowing this to '1' left those students
            // with no CA exam row, and with no row the only way onto the CA
            // screen was to take exam attendance, which CA does not require.
            $enrolls = StudentEnroll::whereIn('status', [1, 2])
                ->whereHas('subjects', fn($q) => $q->where('subject_id', $subjectId))
                ->whereHas('student', fn($q) => $q->where('status', '1'));

            if (!empty($scope['cross_program'])) {
                $enrolls->where('session_id', $scope['session']);
                if (!empty($scope['sharingProgramIds'])) {
                    $enrolls->whereIn('program_id', $scope['sharingProgramIds']);
                }
            } else {
                if (!empty($scope['program'])  && $scope['program']  != '0') { $enrolls->where('program_id', $scope['program']); }
                if (!empty($scope['session'])  && $scope['session']  != '0') { $enrolls->where('session_id', $scope['session']); }
                if (!empty($scope['semester']) && $scope['semester'] != '0') { $enrolls->where('semester_id', $scope['semester']); }
                if (!empty($scope['section'])  && $scope['section']  != '0') { $enrolls->where('section_id', $scope['section']); }
            }

            $weights = [];
            foreach ($enrolls->get(['id', 'program_id', 'session_id']) as $enroll) {
                $eid = $enroll->id;
                // the weight of the student's own programme, for this year
                $weightKey = $enroll->program_id . ':' . $enroll->session_id;
                $contribution = $weights[$weightKey] ??= \App\Services\ResultContributionService::getExamTypeContribution($subjectId, $type, $enroll->program_id, $enroll->session_id);
                $exam = Exam::firstOrCreate(
                    ['student_enroll_id' => $eid, 'subject_id' => $subjectId, 'exam_type_id' => $type],
                    ['marks' => $contribution > 0 ? (float) $contribution : $maxMarks, 'contribution' => $contribution, 'attendance' => 1, 'status' => 1, 'created_by' => $teacherId]
                );
                if (!$exam->wasRecentlyCreated && (int) $exam->attendance !== 1) {
                    $exam->attendance = 1;
                    $exam->save();
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ensureCaExamRows failed: ' . $e->getMessage());
        }
    }

    /**
     * Apply the attendance migration for a set of students: for each student with
     * an entered absences value, clear ALL of their attendance for the subject
     * (so the panel is authoritative), then create T records — A absent (2) and
     * the rest present (1) — randomly distributed across the given class dates.
     * Students with a blank value are skipped. Returns the processed enroll ids.
     * Caller is responsible for the surrounding transaction and the sync.
     */
    /**
     * Which course each student's attendance belongs to: the sheet's course,
     * or on a course-group sheet the group's course the student is enrolled
     * for. Returns course id => enrolment ids.
     */
    private function attendanceCourses(?int $subjectId, array $enrollIds): array
    {
        $enrollIds = array_map('intval', $enrollIds);
        $members = \App\Services\Academic\CourseGroups::memberIds($subjectId);
        if (count($members) < 2 || !$enrollIds) {
            return $subjectId ? [$subjectId => $enrollIds] : [];
        }
        $own = \Illuminate\Support\Facades\DB::table('student_enroll_subject')
            ->whereIn('student_enroll_id', $enrollIds)->whereIn('subject_id', $members)
            ->pluck('subject_id', 'student_enroll_id');
        $out = [];
        foreach ($enrollIds as $eid) {
            $out[(int) ($own[$eid] ?? $subjectId)][] = $eid;
        }

        return $out;
    }

    private function applyAttendanceMigration(int $subjectId, array $classDates, array $absences, int $T, $userId): array
    {
        $processed = [];
        foreach ($absences as $enrollId => $absenceCount) {
            if ($absenceCount === null || $absenceCount === '') { continue; } // untouched

            $enrollId = (int) $enrollId;
            $A = (int) $absenceCount;
            if ($A > $T) { $A = $T; } // clamp defensively

            StudentAttendance::where('subject_id', $subjectId)
                ->where('student_enroll_id', $enrollId)
                ->delete();

            $shuffled = $classDates;
            shuffle($shuffled);
            $absentDates = array_slice($shuffled, 0, $A);

            foreach ($classDates as $d) {
                StudentAttendance::updateOrCreate(
                    ['student_enroll_id' => $enrollId, 'subject_id' => $subjectId, 'date' => $d],
                    ['attendance' => in_array($d, $absentDates, true) ? 2 : 1, 'created_by' => $userId]
                );
            }
            $processed[] = $enrollId;
        }
        return $processed;
    }

    /**
     * Resolve actual class dates within a range. Prefers the lecturer's
     * timetable (ClassRoutine.day, stored as a Saturday-based number:
     * 1=Sat,2=Sun,3=Mon,4=Tue,5=Wed,6=Thu,7=Fri). Falls back to non-Sunday
     * days, then tops up with any remaining days, so at least T distinct real
     * dates can be returned when the range allows. Returns chronological Y-m-d.
     */
    private function resolveClassDates($subjectId, $session, $program, $semester, $section, $startCarbon, $endCarbon, $T)
    {
        // Map Carbon weekday name -> this app's day number scheme
        $dayMap = [
            'Saturday' => 1, 'Sunday' => 2, 'Monday' => 3, 'Tuesday' => 4,
            'Wednesday' => 5, 'Thursday' => 6, 'Friday' => 7,
        ];

        $routineQuery = ClassRoutine::where('subject_id', $subjectId);
        if (!empty($session)  && $session  != '0') { $routineQuery->where('session_id', $session); }
        if (!empty($program)  && $program  != '0') { $routineQuery->where('program_id', $program); }
        if (!empty($semester) && $semester != '0') { $routineQuery->where('semester_id', $semester); }
        if (!empty($section)  && $section  != '0') { $routineQuery->where('section_id', $section); }

        $routineDays = $routineQuery->pluck('day')
            ->filter(fn($d) => $d !== null && $d !== '')
            ->map(fn($d) => (int) $d)
            ->unique()
            ->values()
            ->all();

        $candidates = [];

        // Pass 1: timetable days (or non-Sunday fallback when no timetable)
        $cursor = $startCarbon->copy();
        while ($cursor->lte($endCarbon)) {
            $appDay = $dayMap[$cursor->format('l')] ?? null;
            $include = !empty($routineDays)
                ? in_array($appDay, $routineDays, true)
                : ($appDay !== 2); // fallback: everything except Sunday
            if ($include) {
                $candidates[] = $cursor->format('Y-m-d');
            }
            $cursor->addDay();
        }

        // Pass 2: top up with any remaining days (incl. Sunday) until we have T
        if (count($candidates) < $T) {
            $cursor = $startCarbon->copy();
            while ($cursor->lte($endCarbon) && count($candidates) < $T) {
                $dateStr = $cursor->format('Y-m-d');
                if (!in_array($dateStr, $candidates, true)) {
                    $candidates[] = $dateStr;
                }
                $cursor->addDay();
            }
            sort($candidates);
        }

        return $candidates;
    }
}
