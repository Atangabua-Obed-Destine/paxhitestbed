<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use App\Models\ClassSession;
use App\Models\ClassLogbook;
use App\Models\StudentClassAttendance;
use App\Models\AttendanceSetting;
use App\Models\ClassRoutine;
use App\Models\StudentEnroll;
use App\Models\Semester;
use App\Models\Faculty;
use App\Models\Program;
use App\Models\Session;
use App\Models\Section;
use App\Models\Subject;
use App\User;
use App\Models\AcademicDepartment;
use Carbon\Carbon;

class ClassSessionController extends Controller
{
    protected $title, $route, $view, $path, $access;
    
    public function __construct()
    {
        $this->title = 'Class Session Tracking';
        $this->route = 'admin.class-session';
        $this->view = 'admin.class-session';
        $this->path = 'class-session';
        $this->access = 'class-session';

        // Every action that reads or writes a session is listed. Four were
        // missing entirely: approveEarlyClockOut (which can end a class and
        // finalise the whole room's attendance), getActivity (which returns
        // the chat and the questioners' identities), toggleDelegation and
        // sendMessage/answerQuestion.
        //
        // Everything a lecturer does to their own class on the kiosk goes by
        // -create (or -edit, for the offices). The logbook, class rep, chat and
        // answers asked for -edit alone, which no lecturer holds at either
        // school, so every lecturer was refused them. Each of these actions
        // also checks that the class is the caller's own.
        $own = 'permission:'.$this->access.'-create|'.$this->access.'-edit';
        $this->middleware('permission:'.$this->access.'-view', ['only' => ['index', 'show']]);
        $this->middleware($own, ['only' => ['kiosk', 'startSession', 'endSession', 'cancelSession', 'createExtraClass', 'scan', 'scanClockOut', 'approveEarlyClockOut', 'updateLogbook', 'updateClassRep', 'toggleDelegation', 'sendMessage', 'answerQuestion', 'getDetails', 'getStudents', 'getStats', 'getActivity']]);
    }

    /**
     * Display a listing of class sessions (Admin Dashboard).
     */
    public function index(Request $request)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        // Filters
        $data['selected_faculty'] = $faculty = $request->faculty ?? '0';
        $data['selected_program'] = $program = $request->program ?? '0';
        $data['selected_session'] = $session = $request->session ?? '0';
        $data['selected_semester'] = $semester = $request->semester ?? '0';
        $data['selected_section'] = $section = $request->section ?? '0';
        $data['selected_teacher'] = $teacher = $request->teacher ?? '0';
        $data['selected_date_from'] = $dateFrom = $request->date_from ?? date('Y-m-01');
        $data['selected_date_to'] = $dateTo = $request->date_to ?? date('Y-m-d');
        $data['selected_status'] = $status = $request->status ?? '';

        // Filter options
        $data['faculties'] = Faculty::where('status', '1')->orderBy('title', 'asc')->get();
        $data['programs'] = Program::where('status', '1')->orderBy('title', 'asc')->get();
        $data['sessions'] = Session::where('status', '1')->orderBy('id', 'desc')->get();
        // Anybody who has held a class. Only staff paid by the hour used to be
        // listed, so a full-time lecturer's classes could not be filtered.
        $data['teachers'] = User::whereIn('id', ClassSession::query()->distinct()->select('teacher_id'))
            ->orderBy('first_name', 'asc')
            ->get();

        // Build query
        $query = ClassSession::with(['teacher', 'subject', 'program', 'semester', 'section', 'logbook']);

        if (!$this->seesAllClasses()) {
            $query->where('teacher_id', Auth::id());
        }

        if ($program !== '0') {
            $query->where('program_id', $program);
        }
        if ($session !== '0') {
            $query->where('session_id', $session);
        }
        if ($semester !== '0') {
            $query->where('semester_id', $semester);
        }
        if ($section !== '0') {
            $query->where('section_id', $section);
        }
        if ($teacher !== '0') {
            $query->where('teacher_id', $teacher);
        }
        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }
        if ($status) {
            $query->where('status', $status);
        }

        // Summary counts cover everything the filters match, not only the
        // twenty rows on the current page (which is what the cards used to count).
        $data['status_counts'] = (clone $query)->reorder()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $data['rows'] = $query->orderBy('date', 'desc')->orderBy('scheduled_start_time', 'desc')->paginate(20);

        return view($this->view.'.index', $data);
    }

    /**
     * Display details of a specific class session.
     */
    public function show($id)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        $data['session'] = ClassSession::with([
            'teacher', 
            'subject', 
            'program', 
            'semester', 
            'section', 
            'logbook',
            'classRep.student',
            'hod',
            'studentAttendances.studentEnroll.student',
            'messages.student',
            'messages.user',
            'questions.student',
            'alerts.student'
        ])->findOrFail($id);

        // The page carries the class chat and who asked what, so a lecturer
        // opens their own classes only - as on the kiosk.
        abort_unless($this->seesAllClasses() || $data['session']->teacher_id === Auth::id(), 403);

        // Get student notes count for this session
        $data['notesCount'] = \App\Models\StudentClassNote::where('class_session_id', $id)
            ->whereNotNull('content')
            ->count();

        return view($this->view.'.show', $data);
    }

    /**
     * Display the kiosk interface for lecturer.
     */
    public function kiosk(Request $request)
    {
        $data['title'] = 'Class Session Kiosk';
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        $teacherId = Auth::id();
        $data['today'] = $today = date('Y-m-d');
        $data['current_time'] = date('H:i:s');

        // Get teacher info
        $data['teacher'] = User::find($teacherId);

        // Get today's scheduled classes from class_routines
        // Day mapping: 1=Saturday, 2=Sunday, 3=Monday, 4=Tuesday, 5=Wednesday, 6=Thursday, 7=Friday
        $dayMapping = [
            'saturday' => 1,
            'sunday' => 2,
            'monday' => 3,
            'tuesday' => 4,
            'wednesday' => 5,
            'thursday' => 6,
            'friday' => 7,
        ];
        $dayName = strtolower(date('l', strtotime($today)));
        $dayOfWeek = $dayMapping[$dayName] ?? null;
        
        // This year's timetable only. Last year's stays active, and its classes
        // used to be offered here among today's, sometimes joined to them. A
        // class whose programme has nobody in that semester is left out too:
        // that is how the first semester's classes go once the second begins.
        $currentYear = \App\Services\Academic\AssignedCourses::currentSession();

        $scheduledRoutines = collect();
        if ($dayOfWeek && $currentYear) {
            $scheduledRoutines = ClassRoutine::where('teacher_id', $teacherId)
                ->where('session_id', $currentYear->id)
                ->where('day', $dayOfWeek)
                ->where('status', 1)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('student_enrolls')
                    ->where('student_enrolls.status', '1')
                    ->whereColumn('student_enrolls.program_id', 'class_routines.program_id')
                    ->whereColumn('student_enrolls.session_id', 'class_routines.session_id')
                    ->whereColumn('student_enrolls.semester_id', 'class_routines.semester_id'))
                ->with(['subject', 'program', 'semester', 'section', 'session'])
                ->orderBy('start_time', 'asc')
                ->get();
        }

        // Get or create class sessions for today's routines
        $data['scheduled_sessions'] = [];
        $data['joint_sessions'] = []; // Group joint classes by time+subject
        
        foreach ($scheduledRoutines as $routine) {
            $session = ClassSession::firstOrCreate(
                [
                    'class_routine_id' => $routine->id,
                    'date' => $today,
                ],
                [
                    'teacher_id' => $teacherId,
                    'subject_id' => $routine->subject_id,
                    'program_id' => $routine->program_id,
                    'session_id' => $routine->session_id,
                    'semester_id' => $routine->semester_id,
                    'section_id' => $routine->section_id,
                    'scheduled_start_time' => $routine->start_time,
                    'scheduled_end_time' => $routine->end_time,
                    'is_scheduled' => true,
                    'is_extra_class' => false,
                    'status' => ClassSession::STATUS_PENDING,
                ]
            );
            
            // A class moved on the timetable after the kiosk was first opened
            // today takes its new times, until it is started.
            if ($session->status === ClassSession::STATUS_PENDING && !$session->wasRecentlyCreated) {
                $session->update([
                    'scheduled_start_time' => $routine->start_time,
                    'scheduled_end_time' => $routine->end_time,
                ]);
            }

            $session->load(['subject', 'program', 'semester', 'section', 'logbook']);
            $session->registered = $session->rosterEnrolments()->count();
            $data['scheduled_sessions'][] = $session;
            
            // Group by time slot + subject for joint class detection
            $key = $routine->start_time . '_' . \App\Services\Academic\CourseGroups::key((int) $routine->subject_id);
            if (!isset($data['joint_sessions'][$key])) {
                $data['joint_sessions'][$key] = [
                    'subject' => $routine->subject,
                    'start_time' => $routine->start_time,
                    'end_time' => $routine->end_time,
                    'sessions' => [],
                    'programs' => [],
                ];
            }
            $data['joint_sessions'][$key]['sessions'][] = $session;
            $data['joint_sessions'][$key]['programs'][] = $routine->program;
        }
        
        // Get any extra classes added for today
        $data['extra_sessions'] = ClassSession::where('teacher_id', $teacherId)
            ->where('date', $today)
            ->where('is_extra_class', true)
            ->with(['subject', 'program', 'semester', 'section', 'logbook'])
            ->orderBy('scheduled_start_time', 'asc')
            ->get()
            ->each(fn ($s) => $s->registered = $s->rosterEnrolments()->count());

        // Group extra sessions for joint class detection (same subject + start time)
        $data['extra_joint_sessions'] = [];
        foreach ($data['extra_sessions'] as $extraSession) {
            $key = \App\Services\Academic\CourseGroups::key((int) $extraSession->subject_id) . '_' . $extraSession->scheduled_start_time;
            if (!isset($data['extra_joint_sessions'][$key])) {
                $data['extra_joint_sessions'][$key] = [
                    'subject' => $extraSession->subject,
                    'start_time' => $extraSession->scheduled_start_time,
                    'end_time' => $extraSession->scheduled_end_time,
                    'sessions' => [],
                    'programs' => [],
                ];
            }
            $data['extra_joint_sessions'][$key]['sessions'][] = $extraSession;
            $data['extra_joint_sessions'][$key]['programs'][] = $extraSession->program;
        }

        // The class being taken: the one asked for (?class=), or whichever runs.
        $running = ClassSession::where('teacher_id', $teacherId)
            ->where('date', $today)
            ->where('status', ClassSession::STATUS_IN_PROGRESS)
            ->with(['subject', 'program', 'semester', 'section', 'logbook'])
            ->orderBy('scheduled_start_time')->orderBy('id')
            ->get();
        $data['active_session'] = $running->firstWhere('id', (int) $request->query('class')) ?? $running->first();

        // Earlier classes that still want something from the lecturer: never
        // ended, or ended without a topic, which keeps the hour unrecorded.
        $needLogbook = AttendanceSetting::getValue('require_logbook_completion', true);
        $data['unfinished'] = ClassSession::where('teacher_id', $teacherId)
            ->whereBetween('date', [now()->subDays(self::LOGBOOK_DAYS)->toDateString(), now()->subDay()->toDateString()])
            ->where(fn ($q) => $q->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->when($needLogbook, fn ($q) => $q->orWhere(fn ($q) => $q->where('status', ClassSession::STATUS_COMPLETED)
                    ->whereDoesntHave('logbook', fn ($l) => $l->where('is_completed', true)))))
            ->with(['subject', 'program'])
            ->orderByDesc('date')->orderBy('scheduled_start_time')
            ->get()
            ->unique(fn ($s) => $s->getRawOriginal('date') . $s->getRawOriginal('scheduled_start_time')
                . \App\Services\Academic\CourseGroups::key((int) $s->subject_id))
            ->values();

        // Settings
        $data['settings'] = AttendanceSetting::getAllAsArray();
        $data['allow_extra_classes'] = AttendanceSetting::getValue('allow_extra_classes', true);

        // What an extra class can be for: the courses this lecturer teaches
        // this year, with or without a class hour on the timetable.
        $teacherClasses = $this->taughtThisYear($teacherId)
            ->with(['subject', 'program', 'session', 'semester', 'section'])
            ->get();
        $byCourse = $teacherClasses->groupBy('subject_id');

        $data['subjects'] = $teacherClasses->pluck('subject')->filter(fn ($s) => $s && $s->status == 1)
            ->unique('id')->sortBy('code')->values()
            ->each(fn ($subject) => $subject->setRelation('classes', $byCourse->get($subject->id, collect())));
        $data['programs'] = $teacherClasses->pluck('program')->filter()->unique('id')->values();
        $data['academic_sessions'] = $teacherClasses->pluck('session')->filter()->unique('id')->values();
        $data['semesters'] = $teacherClasses->pluck('semester')->filter()->unique('id')->values();
        $data['sections'] = $teacherClasses->pluck('section')->filter()->unique('id')->values();

        return view($this->view.'.kiosk', $data);
    }

    /** Days a lecturer has to finish the logbook of a class. */
    private const LOGBOOK_DAYS = 7;

    /** Minutes in which a class started by mistake can be undone with students in it. */
    public const UNDO_MINUTES = 15;

    /** Offices and heads of department see every class; a lecturer, their own. */
    private function seesAllClasses(): bool
    {
        $user = Auth::user();

        return $user->can($this->access.'-edit') || $user->can($this->access.'-delete');
    }

    /** The classes, timetabled or not, this lecturer teaches this year. */
    private function taughtThisYear(int $teacherId)
    {
        return ClassRoutine::withAssigned()->where('teacher_id', $teacherId)
            ->where('status', 1)
            ->where('session_id', optional(\App\Services\Academic\AssignedCourses::currentSession())->id);
    }

    /** The student's line on the register of any of these classes. */
    private function registerLine(array $sessionIds, string $number): ?StudentClassAttendance
    {
        return StudentClassAttendance::whereIn('class_session_id', $sessionIds)
            ->where(fn ($q) => $q->where('matricule', $number)
                ->orWhereHas('studentEnroll.student', fn ($s) => $s->where('student_id', $number)))
            ->with(['studentEnroll.student', 'classSession.program'])
            ->first();
    }

    /**
     * Start a class session.
     */
    public function startSession(Request $request)
    {
        try {
            $request->validate([
                'session_id' => 'required|exists:class_sessions,id',
            ]);

            $session = ClassSession::findOrFail($request->session_id);

            // Verify teacher owns this session
            if ($session->teacher_id !== Auth::id()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized to start this session.'
                ], 403);
            }

            if ($session->getRawOriginal('date') !== date('Y-m-d')) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Only today's classes can be started."
                ], 400);
            }

            // One class at a time. A second one used to start behind the first,
            // and the kiosk had no way to reach it.
            $open = ClassSession::where('teacher_id', Auth::id())
                ->where('date', $session->getRawOriginal('date'))
                ->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->whereNotIn('id', $session->jointClass()->pluck('id'))
                ->with('subject')->first();

            if ($open) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'End ' . ($open->subject->code ?? 'the running class') . ' first. It is still running.'
                ], 409);
            }

            // Check if already started
            if ($session->status !== ClassSession::STATUS_PENDING) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Session already started or completed.'
            ], 400);
        }

        // Start the session
            // Three writes follow - the status, the logbook, and one
            // attendance row per student. class_logbooks is unique on the
            // session, so a failure there used to leave the class started
            // with nobody on the register and no way to retry, because
            // starting demands status = pending.
            \Illuminate\Support\Facades\DB::beginTransaction();

        $session->start();

        // Create logbook entry
        ClassLogbook::firstOrCreate(['class_session_id' => $session->id], ['created_by' => Auth::id()]);

        $uniqueStudents = $session->rosterEnrolments();

        // Pre-create attendance records for all enrolled students
        foreach ($uniqueStudents as $enroll) {
            StudentClassAttendance::firstOrCreate(
                [
                    'class_session_id' => $session->id,
                    'student_enroll_id' => $enroll->id,
                ],
                [
                    'matricule' => $enroll->matricule,
                    'status' => StudentClassAttendance::STATUS_ABSENT,
                ]
            );
        }

        // Set HOD based on program's academic department
        $hodUserId = null;
        if ($session->program) {
            $department = AcademicDepartment::where('status', 1)
                ->whereHas('programs', function($query) use ($session) {
                    $query->where('id', $session->program_id);
                })
                ->first();
            
            if ($department && $department->head_of_department_id) {
                $hodUserId = $department->head_of_department_id;
                $session->update(['hod_user_id' => $hodUserId]);
            }
        }

        $session->load(['subject', 'program', 'studentAttendances.studentEnroll.student']);

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Class session started successfully!',
                'session' => [
                    'id' => $session->id,
                    'subject' => $session->subject->title ?? 'N/A',
                    'start_time' => $session->actual_start_time->format('H:i:s'),
                    'total_students' => $uniqueStudents->count(),
                    'present_count' => 0,
                ]
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            \Log::error('Start session error: ' . $e->getMessage(), [
                'session_id' => $request->session_id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Could not start the session. Please try again.'
            ], 500);
        }
    }

    /**
     * End a class session (and all joint sessions if applicable).
     */
    public function endSession(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'topic_covered' => 'nullable|string|max:500',
        ]);

        $session = ClassSession::findOrFail($request->session_id);

        // Verify teacher owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to end this session.'
            ], 403);
        }

        // Check if in progress
        if ($session->status !== ClassSession::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Session is not in progress.'
            ], 400);
        }

        $ids = $session->jointClass()->where('status', ClassSession::STATUS_IN_PROGRESS)->pluck('id');

        \Illuminate\Support\Facades\DB::transaction(function () use ($session, $request) {
            // A topic typed as the class is ended goes in the logbook first, so
            // the lecturer's hour is recorded with it.
            if ($request->filled('topic_covered')) {
                $session->fillLogbook(['topic_covered' => $request->topic_covered]);
            }

            // Ends every programme in the room. A class left open on an earlier
            // day closes at its timetabled end, not days long.
            $session->refresh();
            $session->end($session->getRawOriginal('date') < date('Y-m-d') ? $session->scheduled_end_time : now());
        });
        $session->refresh();

        $classes = StudentClassAttendance::whereIn('class_session_id', $ids);
        $count = $ids->count();

        return response()->json([
            'status' => 'success',
            'message' => $count > 1 ? "Joint class ended ({$count} programs)." : 'Class ended.',
            'session' => [
                'id' => $session->id,
                'end_time' => $session->actual_end_time->format('H:i:s'),
                'duration_minutes' => $session->actual_duration_minutes,
                'duration_percentage' => $session->duration_percentage,
                'present_count' => (clone $classes)->whereNotNull('clock_in_time')->count(),
                'total_count' => (clone $classes)->count(),
                'ended_sessions_count' => $count,
                'hour_note' => $session->hourNote(),
            ]
        ]);
    }

    /**
     * Take a class back: 'undo' one that was started by mistake, say that one
     * was 'not_held', or 'reopen' one that was put down as not held.
     *
     * Once students have scanned in, a start can be undone for UNDO_MINUTES
     * only: the wrong class is noticed when the first card is refused, not an
     * hour later. After that the class was held, and can only be ended. Before
     * this there was no way back from a mistaken start but to end the class,
     * which marked the whole room absent.
     */
    public function cancelSession(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'action' => 'nullable|in:undo,not_held,reopen',
            'reason' => 'nullable|string|max:500',
        ]);

        $session = ClassSession::findOrFail($request->session_id);
        $action = $request->action ?? 'not_held';

        // Verify teacher owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to cancel this session.'
            ], 403);
        }

        $refuse = fn (string $why) => response()->json(['status' => 'error', 'message' => $why], 400);

        if ($session->getRawOriginal('date') !== date('Y-m-d')) {
            return $refuse("Only today's classes can be changed.");
        }

        $classes = $session->jointClass()->get();

        if ($action === 'reopen') {
            $classes->where('status', ClassSession::STATUS_CANCELLED)
                ->each(fn ($class) => $class->update(['status' => ClassSession::STATUS_PENDING, 'remarks' => null]));

            return response()->json(['status' => 'success', 'message' => 'The class can be started again.']);
        }

        $justStarted = $action === 'undo' && $classes->contains(fn ($class) => $class->status === ClassSession::STATUS_IN_PROGRESS
            && $class->actual_start_time && $class->actual_start_time->gt(now()->subMinutes(self::UNDO_MINUTES)));

        if (!$justStarted && StudentClassAttendance::whereIn('class_session_id', $classes->pluck('id'))->whereNotNull('clock_in_time')->exists()) {
            return $refuse('Students have scanned in to this class. End it instead.');
        }

        if ($classes->contains(fn ($class) => $class->lecturer_attendance_synced)) {
            return $refuse('Your hour for this class is already recorded, so it cannot be taken back.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($classes, $action, $request) {
            foreach ($classes as $class) {
                if ($class->status !== ClassSession::STATUS_PENDING) {
                    $class->undoStart();
                }

                if ($action === 'not_held') {
                    $class->update([
                        'status' => ClassSession::STATUS_CANCELLED,
                        'remarks' => $request->reason ?: 'Not held',
                    ]);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $action === 'undo' ? 'The class is back to not started. Nothing was recorded.' : 'Put down as not held.'
        ]);
    }

    /**
     * Create an extra/unscheduled class (supports multiple programs for joint classes).
     */
    public function createExtraClass(Request $request)
    {
        $request->validate([
            'subject_id' => 'required|exists:subjects,id',
            'program_id' => 'required_without:program_ids|exists:programs,id',
            'program_ids' => 'required_without:program_id|array|min:1',
            'program_ids.*' => 'exists:programs,id',
            'session_id' => 'required|exists:sessions,id',
            'semester_id' => 'required|exists:semesters,id',
            'section_id' => 'nullable|exists:sections,id',
            'start_time' => 'required',
            'end_time' => 'required|after:start_time',
        ]);

        $today = date('Y-m-d');
        $teacherId = Auth::id();

        // Check if extra classes are allowed
        if (!AttendanceSetting::getValue('allow_extra_classes', true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Extra classes are not allowed.'
            ], 403);
        }

        // Determine program IDs - support both single and multiple
        $programIds = array_unique($request->program_ids ?? [$request->program_id]);

        // Their own courses only, this year. The form lists nothing else, but
        // the register, and the lecturer's hour, hang on what is posted here.
        $taught = $this->taughtThisYear($teacherId)
            ->where('subject_id', $request->subject_id)
            ->where('semester_id', $request->semester_id)
            ->pluck('program_id')->map(fn ($id) => (int) $id)->all();

        if ((int) $request->session_id !== (int) optional(\App\Services\Academic\AssignedCourses::currentSession())->id
            || array_diff(array_map('intval', $programIds), $taught)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not teach this course to that programme and semester this year.'
            ], 403);
        }

        // The same class twice, or one already on today's list.
        $clash = ClassSession::where('teacher_id', $teacherId)->where('date', $today)
            ->where('subject_id', $request->subject_id)->whereIn('program_id', $programIds)
            ->whereTime('scheduled_start_time', $request->start_time)->exists();

        if ($clash) {
            return response()->json([
                'status' => 'error',
                'message' => "This class is already on today's list at that time."
            ], 422);
        }
        $createdSessions = [];

        // Create a session for each program (joint class support)
        foreach ($programIds as $programId) {
            $session = ClassSession::create([
                'teacher_id' => $teacherId,
                'subject_id' => $request->subject_id,
                'program_id' => $programId,
                'session_id' => $request->session_id,
                'semester_id' => $request->semester_id,
                'section_id' => $request->section_id,
                'date' => $today,
                'scheduled_start_time' => $request->start_time,
                'scheduled_end_time' => $request->end_time,
                'is_scheduled' => false,
                'is_extra_class' => true,
                'status' => ClassSession::STATUS_PENDING,
            ]);

            $session->load(['subject', 'program', 'semester', 'section']);
            $createdSessions[] = $session;
        }

        $sessionCount = count($createdSessions);
        $message = $sessionCount > 1 
            ? "Joint class created for {$sessionCount} programs!" 
            : 'Extra class created successfully!';

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'sessions_created' => $sessionCount,
            'session' => $createdSessions[0], // Return first session for compatibility
            'sessions' => $createdSessions
        ]);
    }

    /**
     * Process student scan (clock in/out).
     */
    public function scan(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'student_id' => 'required|string',
        ]);

        $session = ClassSession::findOrFail($request->session_id);

        // Only the lecturer taking the class may register attendance for
        // it. Status was the only gate, so any holder of the permission -
        // which is every lecturer - could scan students into a colleague's
        // class, and because clock-in writes straight through to the real
        // register it was recorded against the colleague's name.
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to scan for this session.'
            ], 403);
        }

        // Check if session is in progress
        if ($session->status !== ClassSession::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Class session is not active.'
            ], 400);
        }

        $studentIdentifier = ClassSession::studentNumber($request->student_id);

        // For joint classes, find all sessions with same subject/time that are in progress
        $jointSessionIds = [$session->id];
        $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
            ->where('date', $session->getRawOriginal('date'))
            ->sameCourseAs($session->subject_id)
            ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
            ->where('status', ClassSession::STATUS_IN_PROGRESS)
            ->pluck('id')
            ->toArray();
        
        if (count($jointSessions) > 1) {
            $jointSessionIds = $jointSessions;
        }

        $attendance = $this->registerLine($jointSessionIds, $studentIdentifier);

        // Registered for the course since the class was started: add them now.
        if (!$attendance) {
            foreach (ClassSession::whereIn('id', $jointSessionIds)->get() as $class) {
                $enrol = $class->rosterEnrolments()->first(fn ($e) => strcasecmp((string) $e->matricule, $studentIdentifier) === 0
                    || strcasecmp((string) optional($e->student)->student_id, $studentIdentifier) === 0);

                if ($enrol) {
                    StudentClassAttendance::firstOrCreate(
                        ['class_session_id' => $class->id, 'student_enroll_id' => $enrol->id],
                        ['matricule' => $enrol->matricule, 'status' => StudentClassAttendance::STATUS_ABSENT]
                    );
                    $attendance = $this->registerLine([$class->id], $studentIdentifier);
                    break;
                }
            }
        }

        if (!$attendance) {
            $enrol = StudentEnroll::where('matricule', $studentIdentifier)
                ->orWhereHas('student', fn ($q) => $q->where('student_id', $studentIdentifier))
                ->with('student')->latest('id')->first();
            $student = optional($enrol)->student;

            return response()->json([
                'status' => 'error',
                'message' => $student
                    ? $student->first_name . ' ' . $student->last_name . ' is not registered for '
                        . ($session->subject->code ?? 'this course') . '. Send them to the registry.'
                    : 'No student has the number "' . \Illuminate\Support\Str::limit($studentIdentifier, 40) . '".'
            ], 404);
        }

        // Use the session from the found attendance (important for joint classes)
        $attendanceSession = $attendance->classSession ?? $session;

        // How it came in: the records tell a card from a number typed by hand
        // (a handheld scanner types too).
        $device = ($request->how === 'typed' ? 'Typed - ' : 'Camera - ') . ($request->header('User-Agent') ?? 'Unknown');
        $ip = $request->ip();

        // Toggle scan
        $result = $attendance->toggleScan($device, $ip);

        // Handle early clock-out pending (needs lecturer approval)
        if (!$result['success'] && $result['action'] === 'early_clock_out_pending') {
            // Get student info for the confirmation dialog
            $studentName = 'Unknown';
            if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
                $student = $attendance->studentEnroll->student;
                $studentName = $student->first_name . ' ' . $student->last_name;
            }
            
            return response()->json([
                'status' => 'pending_approval',
                'message' => $result['message'],
                'action' => $result['action'],
                'student' => $studentName,
                'matricule' => $result['matricule'],
                'attendance_id' => $result['attendance_id'],
                'remaining_minutes' => $result['remaining_minutes'],
                'scheduled_end_time' => $result['scheduled_end_time'],
                'session_id' => $session->id,
            ]);
        }

        if (!$result['success']) {
            return response()->json([
                'status' => 'warning',
                'message' => $result['message'],
                'action' => $result['action'],
            ]);
        }

        // Get student info
        $studentName = 'Unknown';
        $programName = '';
        if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
            $student = $attendance->studentEnroll->student;
            $studentName = $student->first_name . ' ' . $student->last_name;
        }
        if ($attendanceSession && $attendanceSession->program) {
            $programName = $attendanceSession->program->short_form ?? $attendanceSession->program->title ?? '';
        }

        // Get updated stats - count across all joint sessions
        $presentCount = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)
            ->whereNotNull('clock_in_time')->count();
        $clockedOutCount = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)
            ->where('has_clocked_out', true)->count();
        $totalCount = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->count();

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'action' => $result['action'],
            'time' => $result['time'],
            'student' => $studentName,
            'matricule' => $attendance->matricule,
            'program' => $programName,
            'is_late' => $attendance->is_late,
            'is_joint_class' => count($jointSessionIds) > 1,
            // Scanning out after the timetabled end can end the class for all.
            'session_ended' => $session->fresh()->status === ClassSession::STATUS_COMPLETED,
            'stats' => [
                'present' => $presentCount,
                'late' => StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->where('is_late', true)->count(),
                'clocked_out' => $clockedOutCount,
                'total' => $totalCount,
            ]
        ]);
    }

    /**
     * Approve early clock-out with lecturer decision.
     */
    public function approveEarlyClockOut(Request $request)
    {
        $request->validate([
            'attendance_id' => 'required|exists:student_class_attendances,id',
            'approval_type' => 'required|in:leave_permission,end_class',
        ]);

        $attendance = StudentClassAttendance::with(['classSession', 'studentEnroll.student'])->findOrFail($request->attendance_id);
        $session = $attendance->classSession;

        // This endpoint can end a class and finalise the whole room's
        // attendance, and it carried no permission and no ownership check
        // at all - only that the attendance id existed. That id is a plain
        // auto-increment, so any signed-in staff account could walk it and
        // close somebody else's class.
        if (!$session || $session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to approve a clock-out for this session.'
            ], 403);
        }
        
        // Ensure session is still in progress
        if ($session->status !== ClassSession::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Session is no longer in progress.'
            ], 400);
        }

        // Get device info
        $device = $request->header('User-Agent') ?? 'Unknown';
        $ip = $request->ip();
        
        // Perform the approved clock-out
        $result = $attendance->toggleScan($device, $ip, true, $request->approval_type);

        if (!$result['success']) {
            return response()->json([
                'status' => 'error',
                'message' => $result['message']
            ], 400);
        }

        // Get student info
        $studentName = 'Unknown';
        if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
            $student = $attendance->studentEnroll->student;
            $studentName = $student->first_name . ' ' . $student->last_name;
        }

        // Refresh session to get updated status
        $session->refresh();

        // Get updated stats
        $presentCount = $session->studentAttendances()->whereNotNull('clock_in_time')->count();
        $clockedOutCount = $session->studentAttendances()->where('has_clocked_out', true)->count();

        $message = $request->approval_type === 'end_class' 
            ? "Class ended. {$studentName} clocked out."
            : "{$studentName} left with permission. Class continues.";

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'action' => $result['action'],
            'time' => $result['time'],
            'student' => $studentName,
            'matricule' => $attendance->matricule,
            'approval_type' => $request->approval_type,
            'session_ended' => $session->status === ClassSession::STATUS_COMPLETED,
            'stats' => [
                'present' => $presentCount,
                'clocked_out' => $clockedOutCount,
            ]
        ]);
    }

    /**
     * Update logbook entry (and all joint sessions if applicable).
     */
    public function updateLogbook(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'topic_covered' => 'nullable|string|max:500',
            'content_summary' => 'nullable|string',
            'learning_objectives' => 'nullable|string',
            'teaching_methods' => 'nullable|string',
            'materials_used' => 'nullable|string',
            'assignments_given' => 'nullable|string',
            'remarks' => 'nullable|string',
        ]);

        $session = ClassSession::findOrFail($request->session_id);

        // Verify teacher owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to update this logbook.'
            ], 403);
        }

        if ($session->getRawOriginal('date') < now()->subDays(self::LOGBOOK_DAYS)->toDateString()) {
            return response()->json([
                'status' => 'error',
                'message' => 'The logbook of a class can be filled for ' . self::LOGBOOK_DAYS . ' days. Ask the office.'
            ], 403);
        }

        $count = $session->fillLogbook($request->only(['topic_covered', 'content_summary', 'learning_objectives',
            'teaching_methods', 'materials_used', 'assignments_given', 'remarks']));

        if (!$count) {
            return response()->json([
                'status' => 'error',
                'message' => 'Start the class first.'
            ], 400);
        }

        $session->refresh();
        $complete = (bool) optional($session->logbook)->is_completed;

        return response()->json([
            'status' => 'success',
            'message' => $complete ? 'Logbook saved.' : 'Logbook saved, but it has no topic yet, so it is not complete.',
            'is_completed' => $complete,
            'hour_note' => $session->hourNote(),
            'updated_sessions_count' => $count,
        ]);
    }

    /**
     * Update class representative (and sync to all joint sessions).
     */
    public function updateClassRep(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'class_rep_enroll_id' => 'nullable|exists:student_enrolls,id',
        ]);

        $session = ClassSession::findOrFail($request->session_id);

        // Verify teacher owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to update class representative.'
            ], 403);
        }

        $jointSessions = $session->jointClass()->get();

        // The rep can be handed the register, so it is one of this class.
        if ($request->class_rep_enroll_id && !StudentClassAttendance::whereIn('class_session_id', $jointSessions->pluck('id'))
            ->where('student_enroll_id', $request->class_rep_enroll_id)->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'The class representative must be a student of this class.'
            ], 422);
        }

        // Update all joint sessions
        foreach ($jointSessions as $jointSession) {
            $jointSession->update(['class_rep_enroll_id' => $request->class_rep_enroll_id]);
            
            // If class rep is removed, also remove delegation
            if (!$request->class_rep_enroll_id) {
                $jointSession->update([
                    'logbook_delegated' => false,
                    'attendance_delegated' => false,
                ]);
            }

            // Also update in logbook if exists
            if ($jointSession->logbook) {
                $jointSession->logbook->update([
                    'class_rep_student_id' => $request->class_rep_enroll_id,
                    'updated_by' => Auth::id(),
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Class representative updated!' . (count($jointSessions) > 1 ? ' (Applied to ' . count($jointSessions) . ' programs)' : '')
        ]);
    }

    /**
     * Toggle delegation (logbook or attendance) to class rep (and sync to all joint sessions).
     */
    public function toggleDelegation(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'delegated' => 'required|boolean',
            'type' => 'sometimes|string|in:logbook,attendance',
        ]);

        $session = ClassSession::findOrFail($request->session_id);
        $type = $request->type ?? 'logbook';

        // Verify teacher owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to update delegation.'
            ], 403);
        }

        // Must have a class rep to delegate
        if ($request->delegated && !$session->class_rep_enroll_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Please select a class representative first.'
            ], 400);
        }

        // Find all joint sessions (same teacher, date, subject, start time)
        $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
            ->where('date', $session->getRawOriginal('date'))
            ->sameCourseAs($session->subject_id)
            ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
            ->get();

        $field = $type === 'attendance' ? 'attendance_delegated' : 'logbook_delegated';
        
        // Update all joint sessions
        foreach ($jointSessions as $jointSession) {
            $jointSession->update([
                $field => $request->delegated,
                // Also copy the class_rep_enroll_id if enabling delegation
                'class_rep_enroll_id' => $request->delegated ? $session->class_rep_enroll_id : $jointSession->class_rep_enroll_id,
            ]);
        }

        $typeLabel = ucfirst($type);
        $programCount = count($jointSessions);
        $message = $request->delegated ? "{$typeLabel} delegated to class rep!" : 'Delegation removed.';
        if ($programCount > 1) {
            $message .= " (Applied to {$programCount} programs)";
        }
        
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'delegated' => $request->delegated,
            'type' => $type
        ]);
    }

    /**
     * Get students list for a session (AJAX).
     */
    public function getStudents($sessionId)
    {
        $session = ClassSession::with(['studentAttendances.studentEnroll.student', 'program'])
            ->findOrFail($sessionId);

        // Resolved once per request, not once per student.
        $feeGateOn = \App\Http\Middleware\ClassHubFeeGate::enabled();
        $feeAccess = app(\App\Services\PlatformFeeAccess::class);

        // Scoped to the lecturer whose class it is. Only the kiosk calls
        // this, and only ever about its own sessions.
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to view this session.'
            ], 403);
        }

        // For joint classes, get all sessions with same subject/time that are in progress
        $jointSessionIds = [$session->id];
        if ($session->status === ClassSession::STATUS_IN_PROGRESS) {
            $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
                ->where('date', $session->getRawOriginal('date'))
                ->sameCourseAs($session->subject_id)
                ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
                ->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->with(['studentAttendances.studentEnroll.student', 'program'])
                ->get();
            
            if ($jointSessions->count() > 1) {
                $jointSessionIds = $jointSessions->pluck('id')->toArray();
                
                // Collect students from all joint sessions
                $allStudents = collect();
                foreach ($jointSessions as $jSession) {
                    foreach ($jSession->studentAttendances as $attendance) {
                        $allStudents->push([
                            'id' => $attendance->id,
                            'enroll_id' => $attendance->student_enroll_id,
                            'matricule' => $attendance->matricule,
                            'name' => $attendance->studentEnroll && $attendance->studentEnroll->student 
                                ? $attendance->studentEnroll->student->first_name . ' ' . $attendance->studentEnroll->student->last_name 
                                : 'Unknown',
                            'program' => $jSession->program->short_form ?? $jSession->program->title ?? '',
                            'program_id' => $jSession->program_id,
                            'clock_in_time' => $attendance->clock_in_time ? $attendance->clock_in_time->format('H:i:s') : null,
                            'clock_out_time' => $attendance->clock_out_time ? $attendance->clock_out_time->format('H:i:s') : null,
                            'status' => $attendance->status,
                            'status_label' => $attendance->status_label,
                            'is_late' => $attendance->is_late,
                            'has_clocked_out' => $attendance->has_clocked_out,
                            // Whether the portal's fee gate is keeping this
                            // student out of the Class Hub. Shown so that an
                            // absence is never a mystery; it has no bearing
                            // on whether they can be marked present here.
                            'portal_blocked_by_fees' => $feeGateOn
                                && optional($attendance->studentEnroll)->student
                                && !$feeAccess->grantsAccess($attendance->studentEnroll->student),
                        ]);
                    }
                }
                
                return response()->json([
                    'status' => 'success',
                    'students' => $allStudents,
                    'is_joint_class' => true,
                    'program_count' => $jointSessions->count(),
                    'class_rep_enroll_id' => $session->class_rep_enroll_id,
                    'logbook_delegated' => $session->logbook_delegated,
                    'attendance_delegated' => $session->attendance_delegated,
                ]);
            }
        }

        // Single session - original logic
        $students = $session->studentAttendances->map(function($attendance) use ($session) {
            return [
                'id' => $attendance->id,
                'enroll_id' => $attendance->student_enroll_id,
                'matricule' => $attendance->matricule,
                'name' => $attendance->studentEnroll && $attendance->studentEnroll->student 
                    ? $attendance->studentEnroll->student->first_name . ' ' . $attendance->studentEnroll->student->last_name 
                    : 'Unknown',
                'program' => $session->program->short_form ?? $session->program->title ?? '',
                'program_id' => $session->program_id,
                'clock_in_time' => $attendance->clock_in_time ? $attendance->clock_in_time->format('H:i:s') : null,
                'clock_out_time' => $attendance->clock_out_time ? $attendance->clock_out_time->format('H:i:s') : null,
                'status' => $attendance->status,
                'status_label' => $attendance->status_label,
                'is_late' => $attendance->is_late,
                'has_clocked_out' => $attendance->has_clocked_out,
                // Whether the portal's fee gate is keeping this student out of
                // the Class Hub. Shown so an absence is never a mystery; it has
                // no bearing on whether they can be marked present here.
                'portal_blocked_by_fees' => $feeGateOn
                    && optional($attendance->studentEnroll)->student
                    && !$feeAccess->grantsAccess($attendance->studentEnroll->student),
            ];
        });

        return response()->json([
            'status' => 'success',
            'students' => $students,
            'is_joint_class' => false,
            'class_rep_enroll_id' => $session->class_rep_enroll_id,
            'logbook_delegated' => $session->logbook_delegated,
            'attendance_delegated' => $session->attendance_delegated,
        ]);
    }

    /**
     * Get session statistics (AJAX).
     */
    public function getStats($sessionId)
    {
        $session = ClassSession::with('studentAttendances')->findOrFail($sessionId);

        // Scoped to the lecturer whose class it is. Only the kiosk calls
        // this, and only ever about its own sessions.
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to view this session.'
            ], 403);
        }

        // For joint classes, get combined stats from all sessions
        $jointSessionIds = [$session->id];
        $isJointClass = false;
        
        if ($session->status === ClassSession::STATUS_IN_PROGRESS) {
            $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
                ->where('date', $session->getRawOriginal('date'))
                ->sameCourseAs($session->subject_id)
                ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
                ->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->pluck('id')
                ->toArray();
            
            if (count($jointSessions) > 1) {
                $jointSessionIds = $jointSessions;
                $isJointClass = true;
            }
        }

        // Get stats from all joint sessions
        $total = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->count();
        $present = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->whereNotNull('clock_in_time')->count();
        $clockedOut = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->where('has_clocked_out', true)->count();
        $late = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->where('is_late', true)->count();
        $absent = $total - $present;

        return response()->json([
            'status' => 'success',
            'stats' => [
                'total' => $total,
                'present' => $present,
                'absent' => $absent,
                'late' => $late,
                'clocked_out' => $clockedOut,
                'percentage' => $total > 0 ? round(($present / $total) * 100, 1) : 0,
            ],
            'session_status' => $session->status,
            'is_joint_class' => $isJointClass,
            'program_count' => count($jointSessionIds),
            'actual_start_time' => $session->actual_start_time ? $session->actual_start_time->format('H:i:s') : null,
            'actual_end_time' => $session->actual_end_time ? $session->actual_end_time->format('H:i:s') : null,
            'duration_minutes' => $session->actual_duration_minutes,
        ]);
    }

    /**
     * Get session details for managing completed session (AJAX).
     */
    public function getDetails($sessionId)
    {
        $session = ClassSession::with(['subject', 'program', 'semester', 'section'])
            ->findOrFail($sessionId);
        
        // Check if this is the lecturer's session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to manage this session.'
            ], 403);
        }
        
        // The logbook can be finished for a week; the register is today's only.
        if ($session->getRawOriginal('date') < now()->subDays(self::LOGBOOK_DAYS)->toDateString()) {
            return response()->json([
                'status' => 'error',
                'message' => 'The logbook of a class can be filled for ' . self::LOGBOOK_DAYS . ' days. Ask the office.'
            ], 403);
        }

        // For joint classes, find all sessions with same subject/time
        $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
            ->where('date', $session->getRawOriginal('date'))
            ->sameCourseAs($session->subject_id)
            ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
            ->with(['program', 'studentAttendances.studentEnroll.student'])
            ->get();
        
        $isJointClass = $jointSessions->count() > 1;
        $jointSessionIds = $jointSessions->pluck('id')->toArray();

        // Collect students from all joint sessions
        $allStudents = collect();
        foreach ($jointSessions as $jSession) {
            foreach ($jSession->studentAttendances as $attendance) {
                $studentName = 'Unknown';
                if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
                    $student = $attendance->studentEnroll->student;
                    $studentName = $student->first_name . ' ' . $student->last_name;
                }
                
                $allStudents->push([
                    'id' => $attendance->id,
                    'student_name' => $studentName,
                    'matricule' => $attendance->matricule,
                    'program' => $jSession->program->short_form ?? $jSession->program->title ?? '',
                    'program_id' => $jSession->program_id,
                    'clock_in_time' => $attendance->clock_in_time ? $attendance->clock_in_time->format('H:i:s') : null,
                    'clock_out_time' => $attendance->clock_out_time ? $attendance->clock_out_time->format('H:i:s') : null,
                    'has_clocked_out' => $attendance->has_clocked_out,
                    'status' => $attendance->status,
                    'status_label' => $attendance->status_label,
                ]);
            }
        }
        
        // Get logbook data if exists (prefer logbook data over session data)
        $logbook = $session->logbook;
        
        return response()->json([
            'status' => 'success',
            'session' => [
                'id' => $session->id,
                'subject' => $session->subject,
                'program' => $session->program,
                'actual_start_time' => $session->actual_start_time ? $session->actual_start_time->format('H:i:s') : null,
                'actual_end_time' => $session->actual_end_time ? $session->actual_end_time->format('H:i:s') : null,
                'date' => $session->date->format('D, d M Y'),
                'is_today' => $session->getRawOriginal('date') === date('Y-m-d'),
                'hour_note' => $session->hourNote(),
                'content_summary' => $logbook->content_summary ?? null,
                'assignments_given' => $logbook->assignments_given ?? $session->assignments_given,
                'topic_covered' => $logbook->topic_covered ?? $session->topic_covered,
                'learning_objectives' => $logbook->learning_objectives ?? $session->learning_objectives,
                'teaching_methods' => $logbook->teaching_methods ?? $session->teaching_methods,
                'remarks' => $logbook->remarks ?? $session->remarks,
                'status' => $session->status,
            ],
            'students' => $allStudents,
            'is_joint_class' => $isJointClass,
            'program_count' => $jointSessions->count(),
        ]);
    }

    /**
     * Process student QR scan for clock-out on completed session (same day).
     */
    public function scanClockOut(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'student_id' => 'required|string',
        ]);
        
        $session = ClassSession::findOrFail($request->session_id);
        
        // Check authorization
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to manage this session.'
            ], 403);
        }
        
        // Check if session is from today
        $today = date('Y-m-d');
        if ($session->date->format('Y-m-d') !== $today) {
            return response()->json([
                'status' => 'error',
                'message' => 'This session is locked. You can only clock out on the same day.'
            ], 403);
        }
        
        $studentIdentifier = ClassSession::studentNumber($request->student_id);
        $attendance = $this->registerLine($session->jointClass()->pluck('id')->all(), $studentIdentifier);

        if (!$attendance) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found in this class. Scanned: ' . $studentIdentifier
            ], 404);
        }
        
        // Get student name
        $studentName = 'Unknown';
        if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
            $student = $attendance->studentEnroll->student;
            $studentName = $student->first_name . ' ' . $student->last_name;
        }
        
        // Check if student has clocked in
        if (!$attendance->clock_in_time) {
            return response()->json([
                'status' => 'error',
                'message' => $studentName . ' did not clock in for this class.'
            ], 400);
        }
        
        // Check if already clocked out
        // "Incomplete" is somebody who scanned in, left without scanning out,
        // and was put down as absent when the class ended: the one case this
        // is for. They were marked as clocked out too, so it refused them all.
        if ($attendance->has_clocked_out && $attendance->status !== StudentClassAttendance::STATUS_INCOMPLETE) {
            return response()->json([
                'status' => 'warning',
                'message' => $studentName . ' has already clocked out at ' . $attendance->clock_out_time->format('H:i:s'),
                'student' => $studentName,
                'time' => $attendance->clock_out_time->format('H:i:s'),
            ]);
        }
        
        // Clock out via QR scan
        $clockOutTime = now()->format('H:i:s');
        $attendance->update([
            'clock_out_time' => now(),
            'status' => $attendance->is_late ? StudentClassAttendance::STATUS_LATE : StudentClassAttendance::STATUS_PRESENT,
            'has_clocked_out' => true,
            'clock_out_device' => 'QR Scan - ' . ($request->header('User-Agent') ?? 'Unknown'),
            'clock_out_ip' => $request->ip(),
        ]);
        $attendance->syncToStudentAttendance();
        
        return response()->json([
            'status' => 'success',
            'message' => $studentName . ' clocked out successfully.',
            'student' => $studentName,
            'time' => $clockOutTime,
        ]);
    }

    /**
     * Get student activity for a session (messages, questions, alerts).
     */
    public function getActivity($sessionId)
    {
        $session = ClassSession::findOrFail($sessionId);

        // Scoped to the lecturer whose class it is. Only the kiosk calls
        // this, and only ever about its own sessions.
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to view this session.'
            ], 403);
        }
        
        // For joint classes, get activity from all sessions with same subject/time
        $jointSessionIds = [$session->id];
        if ($session->status === ClassSession::STATUS_IN_PROGRESS) {
            $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
                ->where('date', $session->getRawOriginal('date'))
                ->sameCourseAs($session->subject_id)
                ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
                ->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->pluck('id')
                ->toArray();
            
            if (count($jointSessions) > 1) {
                $jointSessionIds = $jointSessions;
            }
        }
        
        $isJointClass = count($jointSessionIds) > 1;
        
        // Get messages from all joint sessions (including lecturer messages)
        $messages = \App\Models\ClassSessionMessage::whereIn('class_session_id', $jointSessionIds)
            ->with(['student', 'user', 'classSession.program'])
            ->orderBy('created_at', 'desc')
            ->take(100)
            ->get()
            ->map(function($msg) use ($isJointClass) {
                $isLecturer = $msg->sender_type === \App\Models\ClassSessionMessage::SENDER_LECTURER;
                $senderName = 'Unknown';
                $program = '';
                
                if ($isLecturer && $msg->user) {
                    $senderName = $msg->user->first_name . ' ' . $msg->user->last_name;
                } elseif ($msg->student) {
                    $senderName = $msg->student->first_name . ' ' . $msg->student->last_name;
                }
                
                if ($isJointClass && $msg->classSession && $msg->classSession->program) {
                    $program = $msg->classSession->program->short_form ?? $msg->classSession->program->title ?? '';
                }
                
                return [
                    'id' => $msg->id,
                    'message' => $msg->message,
                    'sender_name' => $senderName,
                    'program' => $program,
                    'is_lecturer' => $isLecturer,
                    'formatted_time' => $msg->created_at->format('H:i'),
                    'created_at' => $msg->created_at->toISOString(),
                ];
            });
        
        // Get questions from all joint sessions
        $questions = \App\Models\ClassSessionQuestion::whereIn('class_session_id', $jointSessionIds)
            ->with(['student', 'classSession.program'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function($q) use ($isJointClass) {
                $program = '';
                if ($isJointClass && $q->classSession && $q->classSession->program) {
                    $program = $q->classSession->program->short_form ?? $q->classSession->program->title ?? '';
                }
                
                return [
                    'id' => $q->id,
                    'question' => $q->question,
                    // An anonymous question stays anonymous: the name used to be
                    // sent and only hidden on the screen.
                    'student_name' => $q->is_anonymous ? null
                        : ($q->student ? $q->student->first_name . ' ' . $q->student->last_name : 'Unknown'),
                    'program' => $program,
                    'is_anonymous' => $q->is_anonymous,
                    'is_answered' => $q->is_answered,
                    'answer' => $q->answer,
                    'formatted_time' => $q->created_at->format('H:i'),
                ];
            });
        
        // Get alerts from all joint sessions
        $alerts = \App\Models\ClassSessionAlert::whereIn('class_session_id', $jointSessionIds)
            ->with(['student', 'classSession.program'])
            ->orderBy('upvotes', 'desc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function($a) use ($isJointClass) {
                $program = '';
                if ($isJointClass && $a->classSession && $a->classSession->program) {
                    $program = $a->classSession->program->short_form ?? $a->classSession->program->title ?? '';
                }
                
                return [
                    'id' => $a->id,
                    'title' => $a->title,
                    'content' => $a->content,
                    'alert_type' => $a->alert_type,
                    'program' => $program,
                    'due_date' => $a->due_date ? $a->due_date->format('Y-m-d') : null,
                    'due_time' => $a->due_time,
                    'upvotes' => $a->upvotes,
                    'student_name' => $a->student ? $a->student->first_name . ' ' . $a->student->last_name : 'Unknown',
                    'formatted_time' => $a->created_at->format('H:i'),
                ];
            });
        
        return response()->json([
            'status' => 'success',
            'messages' => $messages,
            'questions' => $questions,
            'alerts' => $alerts,
            'is_joint_class' => $isJointClass,
            'program_count' => count($jointSessionIds),
        ]);
    }

    /**
     * Send message to class as lecturer.
     */
    public function sendMessage(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'message' => 'required|string|max:1000',
        ]);

        $session = ClassSession::findOrFail($request->session_id);
        
        // Verify lecturer owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        // Create a single message - it will be visible to all joint sessions
        // since getActivity fetches from all joint sessions
        $message = \App\Models\ClassSessionMessage::create([
            'class_session_id' => $session->id,
            'student_id' => null, // null indicates lecturer message
            'user_id' => Auth::id(),
            'sender_type' => \App\Models\ClassSessionMessage::SENDER_LECTURER,
            'message' => $request->message,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Message sent successfully',
            'data' => [
                'id' => $message->id,
                'message' => $message->message,
                'formatted_time' => $message->created_at->format('H:i'),
            ]
        ]);
    }

    /**
     * Answer a student question.
     */
    public function answerQuestion(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'question_id' => 'required|exists:class_session_questions,id',
            'answer' => 'required|string|max:2000',
        ]);

        $session = ClassSession::findOrFail($request->session_id);
        
        // Verify lecturer owns this session
        if ($session->teacher_id !== Auth::id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized'
            ], 403);
        }

        // For joint classes, check if question belongs to any joint session
        $jointSessionIds = [$session->id];
        if ($session->status === ClassSession::STATUS_IN_PROGRESS) {
            $jointSessions = ClassSession::where('teacher_id', $session->teacher_id)
                ->where('date', $session->getRawOriginal('date'))
                ->sameCourseAs($session->subject_id)
                ->where('scheduled_start_time', $session->getRawOriginal('scheduled_start_time'))
                ->where('status', ClassSession::STATUS_IN_PROGRESS)
                ->pluck('id')
                ->toArray();
            
            if (count($jointSessions) > 1) {
                $jointSessionIds = $jointSessions;
            }
        }

        $question = \App\Models\ClassSessionQuestion::where('id', $request->question_id)
            ->whereIn('class_session_id', $jointSessionIds)
            ->firstOrFail();

        $question->update([
            'answer' => $request->answer,
            'answered_by' => Auth::id(),
            'answered_at' => now(),
            'is_answered' => true,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Answer submitted successfully',
        ]);
    }
}
