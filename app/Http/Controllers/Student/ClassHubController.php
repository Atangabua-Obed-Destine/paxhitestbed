<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\ClassRoutine;
use App\Models\ClassSession;
use App\Models\ClassSessionMessage;
use App\Models\ClassSessionAlert;
use App\Models\ClassSessionAlertUpvote;
use App\Models\ClassSessionQuestion;
use App\Models\StudentClassNote;
use App\Models\StudentClassAttendance;
use App\Models\StudentEnroll;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ClassHubController extends Controller
{
    protected $title, $route, $view;

    public function __construct()
    {
        $this->title = 'My Classes';
        $this->route = 'student.class-hub';
        $this->view = 'student.class-hub';
    }

    /**
     * Get current student and enrollment
     */
    /**
     * Is this session one of the student's own classes?
     *
     * The same rule index() uses to build the list: the programme, semester and
     * academic session must match the enrolment, and the class must either be
     * for the whole year group (no section) or for the student's own section.
     *
     * It lives here because seven actions need it and four of them had no
     * check at all - a rule copied seven times is a rule that drifts.
     */
    private function studentMayAccess($session, $enrollment): bool
    {
        if (!$session || !$enrollment) {
            return false;
        }

        if ((int) $session->program_id !== (int) $enrollment->program_id
            || (int) $session->semester_id !== (int) $enrollment->semester_id
            || (int) $session->session_id !== (int) $enrollment->session_id) {
            return false;
        }

        // A class with no section is taught to the whole year group.
        return $session->section_id === null
            || (int) $session->section_id === (int) $enrollment->section_id;
    }

    /**
     * The session named in the URL, once it is established to be the
     * student's own. Returns null when it is not.
     */
    private function ownSessionOrNull($sessionId, $enrollment)
    {
        $session = \App\Models\ClassSession::find($sessionId);

        return $this->studentMayAccess($session, $enrollment) ? $session : null;
    }

    /**
     * The classes sitting in one room: this one, and the other programmes of
     * the same joint class. While it runs, the ones that are running.
     *
     * @return int[]
     */
    private function roomSessionIds(ClassSession $session): array
    {
        $room = $session->jointClass()
            ->when($session->status === ClassSession::STATUS_IN_PROGRESS, fn ($q) => $q->where('status', ClassSession::STATUS_IN_PROGRESS))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge([(int) $session->id], $room)));
    }

    /**
     * The parts of the room that change while the class goes on: whether the
     * student is clocked in, the questions with their answers, and the
     * alerts. The whole room's: a joint class shares them as it shares the
     * chat, and used to show each programme only its own.
     *
     * "stamp" is equal as long as nothing the student sees has changed, so a
     * page asking for news is usually told only that there is none.
     */
    private function roomBoard(array $roomIds, ?StudentClassAttendance $attendance, int $studentId): array
    {
        $questions = ClassSessionQuestion::whereIn('class_session_id', $roomIds)
            ->orderByDesc('upvotes')->orderByDesc('created_at')->orderByDesc('id')->get();
        $alerts = ClassSessionAlert::whereIn('class_session_id', $roomIds)
            ->orderByDesc('upvotes')->orderByDesc('created_at')->orderByDesc('id')->get();
        $upvoted = $alerts->isEmpty() ? [] : ClassSessionAlertUpvote::where('student_id', $studentId)
            ->whereIn('alert_id', $alerts->pluck('id'))->pluck('alert_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $stamp = md5(json_encode([
            $questions->map(fn ($q) => [$q->id, $q->question, $q->status, $q->answer, $q->upvotes]),
            $alerts->map(fn ($a) => [$a->id, $a->title, $a->content, $a->upvotes, $a->is_verified_by_lecturer, optional($a->due_date)->toDateString()]),
            $upvoted,
            optional($attendance?->clock_in_time)->format('H:i:s'),
            (bool) $attendance?->is_late,
        ]));

        return compact('questions', 'alerts', 'upvoted', 'attendance', 'stamp');
    }

    /** May this student take part in what this class's room shares? */
    private function studentInRoom(?ClassSession $session, $enrollment): bool
    {
        if ($this->studentMayAccess($session, $enrollment)) {
            return true;
        }

        return $session && $enrollment && ClassSession::whereIn('id', $this->roomSessionIds($session))->get()
            ->contains(fn ($class) => $this->studentMayAccess($class, $enrollment));
    }

    private function getStudentData()
    {
        $student = Auth::guard('student')->user();
        $enrollmentId = session('selected_enrollment_id');
        $enrollment = null;
        
        if ($enrollmentId) {
            $enrollment = StudentEnroll::with(['program', 'semester', 'section', 'session'])
                            ->where('id', $enrollmentId)
                            ->where('student_id', $student->id)
                            ->first();
        }
        
        return [
            'student' => $student,
            'enrollment' => $enrollment,
        ];
    }

    /**
     * Main class hub - Today's classes
     */
    public function index()
    {
        $data = $this->getStudentData();
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        
        $today = Carbon::today();
        $dayOfWeek = strtolower($today->format('l')); // monday, tuesday, etc.
        
        // Get classes for today where student is enrolled
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            foreach (['todaySessions', 'liveSessions', 'upcomingSessions', 'completedSessions', 'plannedClasses'] as $list) {
                $data[$list] = collect();
            }
            return view($this->view . '.index', $data);
        }

        // Get today's class sessions for this student's program/semester/section
        $todaySessions = ClassSession::with(['subject', 'teacher', 'program', 'section'])
            ->whereDate('date', $today)
            ->where('program_id', $enrollment->program_id)
            ->where('semester_id', $enrollment->semester_id)
            ->where('session_id', $enrollment->session_id)
            ->where(function($q) use ($enrollment) {
                $q->whereNull('section_id')
                  ->orWhere('section_id', $enrollment->section_id);
            })
            ->orderBy('scheduled_start_time')
            ->get();

        // Attach attendance status for each session
        foreach ($todaySessions as $session) {
            $attendance = StudentClassAttendance::where('class_session_id', $session->id)
                ->where('student_enroll_id', $enrollment->id)
                ->first();
            $session->myAttendance = $attendance;
        }

        $data['todaySessions'] = $todaySessions;
        $data['liveSessions'] = $todaySessions->where('status', ClassSession::STATUS_IN_PROGRESS);
        $data['upcomingSessions'] = $todaySessions->where('status', ClassSession::STATUS_PENDING);
        $data['completedSessions'] = $todaySessions->where('status', ClassSession::STATUS_COMPLETED);
        $data['plannedClasses'] = $this->notOpenedToday($enrollment, $todaySessions);

        return view($this->view . '.index', $data);
    }

    /**
     * Today's classes on the timetable that no lecturer has opened yet.
     *
     * A class only exists as a session once its lecturer has been to the
     * kiosk, so this page told students they had no classes today on days
     * when the timetable showed four.
     */
    private function notOpenedToday(StudentEnroll $enrollment, $todaySessions)
    {
        $opened = $todaySessions->pluck('class_routine_id')->filter()->all();

        return ClassRoutine::with(['subject', 'teacher', 'room'])
            ->where('status', '1')
            ->where('session_id', $enrollment->session_id)
            ->where('program_id', $enrollment->program_id)
            ->where('semester_id', $enrollment->semester_id)
            ->where('section_id', $enrollment->section_id)
            ->where('day', (string) ClassRoutineController::todayNumber())
            ->whereNotIn('id', $opened)
            ->orderBy('start_time')
            ->get();
    }

    /**
     * View class history with search/filters
     */
    public function history(Request $request)
    {
        $data = $this->getStudentData();
        $data['title'] = 'Class History';
        $data['route'] = $this->route;
        
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            $data['sessions'] = collect();
            return view($this->view . '.history', $data);
        }

        $query = ClassSession::with(['subject', 'teacher', 'program', 'section', 'logbook'])
            ->where('program_id', $enrollment->program_id)
            ->where('semester_id', $enrollment->semester_id)
            ->where('session_id', $enrollment->session_id)
            ->where(function($q) use ($enrollment) {
                $q->whereNull('section_id')
                  ->orWhere('section_id', $enrollment->section_id);
            });

        // Filters
        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }
        
        if ($request->filled('date_from')) {
            $query->whereDate('date', '>=', $request->date_from);
        }
        
        if ($request->filled('date_to')) {
            $query->whereDate('date', '<=', $request->date_to);
        }
        
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('topic_covered', 'like', "%{$search}%")
                  ->orWhereHas('subject', function($sq) use ($search) {
                      $sq->where('title', 'like', "%{$search}%")
                         ->orWhere('code', 'like', "%{$search}%");
                  });
            });
        }

        $sessions = $query->orderBy('date', 'desc')
                          ->orderBy('scheduled_start_time', 'desc')
                          ->paginate(15);

        // Attach attendance for each
        foreach ($sessions as $session) {
            $attendance = StudentClassAttendance::where('class_session_id', $session->id)
                ->where('student_enroll_id', $enrollment->id)
                ->first();
            $session->myAttendance = $attendance;
        }

        // Get subjects for filter dropdown
        $data['subjects'] = \App\Models\Subject::whereHas('classSessions', function($q) use ($enrollment) {
            $q->where('program_id', $enrollment->program_id)
              ->where('semester_id', $enrollment->semester_id);
        })->orderBy('code')->get();

        $data['sessions'] = $sessions;
        $data['filters'] = $request->only(['subject_id', 'date_from', 'date_to', 'status', 'search']);

        return view($this->view . '.history', $data);
    }

    /**
     * Live class room - main interaction page
     */
    public function liveRoom($sessionId)
    {
        $data = $this->getStudentData();
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            return redirect()->route('student.class-hub.index')
                           ->with('error', 'No enrollment found');
        }

        $session = ClassSession::with([
            'subject', 'teacher', 'program', 'section', 'semester',
            'logbook',
        ])->findOrFail($sessionId);

        // Verify student has access to this session.
        //
        // This used to compare programme, semester and academic session but not
        // the SECTION, so a Section A student could open Section B's room.
        if (!$this->studentMayAccess($session, $enrollment)) {
            return redirect()->route('student.class-hub.index')
                           ->with('error', 'You do not have access to this class');
        }

        // Get student's attendance record
        $attendance = StudentClassAttendance::where('class_session_id', $session->id)
            ->where('student_enroll_id', $enrollment->id)
            ->first();

        // Get or create student's note for this session
        $note = StudentClassNote::getOrCreate($session->id, $data['student']->id, $enrollment->id);

        // For joint classes, get messages from all sessions with same subject/time
        $jointSessionIds = $this->roomSessionIds($session);

        // Get recent messages (last 50) from all joint sessions
        $messages = ClassSessionMessage::with(['student', 'user'])
            ->whereIn('class_session_id', $jointSessionIds)
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        // Get pinned messages from all joint sessions
        $pinnedMessages = ClassSessionMessage::with(['student', 'user'])
            ->whereIn('class_session_id', $jointSessionIds)
            ->where('is_pinned', true)
            ->orderBy('created_at', 'desc')
            ->get();

        // Everybody in the room: the class rep scans every programme of a joint
        // class, and the count only moved for their own.
        $presentCount = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)
            ->whereNotNull('clock_in_time')
            ->count();

        $totalEnrolled = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->count();

        // For joint classes, check delegation across ANY of the joint sessions
        // (delegation is synced across all sessions, but check just in case)
        $isLogbookDelegate = false;
        $isAttendanceDelegate = false;
        
        if (count($jointSessionIds) > 1) {
            // Check any joint session for delegation to this student
            $delegatedSession = ClassSession::whereIn('id', $jointSessionIds)
                ->where('class_rep_enroll_id', $enrollment->id)
                ->first();
            
            if ($delegatedSession) {
                $isLogbookDelegate = $delegatedSession->logbook_delegated;
                $isAttendanceDelegate = $delegatedSession->attendance_delegated;
            }
        } else {
            // Single session - check this session directly
            $isLogbookDelegate = $session->logbook_delegated && 
                                 $session->class_rep_enroll_id == $enrollment->id;
            $isAttendanceDelegate = $session->attendance_delegated && 
                                    $session->class_rep_enroll_id == $enrollment->id;
        }

        $data['title'] = ($session->subject->code ?? 'Class') . ' - Live';
        $data['route'] = $this->route;
        $data['session'] = $session;
        $data['attendance'] = $attendance;
        $data['note'] = $note;
        $data['messages'] = $messages;
        $data['pinnedMessages'] = $pinnedMessages;
        $data['presentCount'] = $presentCount;
        $data['totalEnrolled'] = $totalEnrolled;
        $data['alertTypes'] = ClassSessionAlert::getTypeOptions();
        $data['isLogbookDelegate'] = $isLogbookDelegate;
        $data['isAttendanceDelegate'] = $isAttendanceDelegate;
        $data['jointSessionIds'] = $jointSessionIds;
        $data['board'] = $this->roomBoard($jointSessionIds, $attendance, (int) $data['student']->id);

        return view($this->view . '.live-room', $data);
    }

    /**
     * View session details (for completed sessions)
     */
    public function sessionDetails($sessionId)
    {
        $data = $this->getStudentData();
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            return redirect()->route('student.class-hub.index')
                           ->with('error', 'No enrollment found');
        }

        $session = ClassSession::with([
            'subject', 'teacher', 'program', 'section', 'semester',
            'logbook', 'attendances'
        ])->findOrFail($sessionId);

        // This checked only that the caller HAD an enrolment, never that
        // the session belonged to it - so any student could read any
        // class's roster with clock-in times, its whole chat history, and
        // the names behind its "anonymous" questions.
        if (!$this->studentMayAccess($session, $enrollment)) {
            return redirect()->route('student.class-hub.index')
                           ->with('error', 'You do not have access to this class');
        }

        // Get student's attendance and note
        $attendance = StudentClassAttendance::where('class_session_id', $session->id)
            ->where('student_enroll_id', $enrollment->id)
            ->first();

        $note = StudentClassNote::where('class_session_id', $session->id)
            ->where('student_id', $data['student']->id)
            ->first();

        // For joint classes, get messages from all sessions with same subject/time
        $jointSessionIds = $this->roomSessionIds($session);

        // Get all messages for history from all joint sessions
        $messages = ClassSessionMessage::with(['student', 'user'])
            ->whereIn('class_session_id', $jointSessionIds)
            ->orderBy('created_at')
            ->get();

        $data['title'] = ($session->subject->code ?? 'Class') . ' - Details';
        $data['session'] = $session;
        $data['attendance'] = $attendance;
        $data['myAttendance'] = $attendance;
        $data['note'] = $note;
        $data['myNote'] = $note;
        $data['messages'] = $messages;
        $data['questions'] = ClassSessionQuestion::with('student')->whereIn('class_session_id', $jointSessionIds)
            ->where('status', '!=', ClassSessionQuestion::STATUS_DISMISSED)->orderBy('created_at')->get();
        $data['alerts'] = ClassSessionAlert::whereIn('class_session_id', $jointSessionIds)
            ->orderByDesc('is_verified_by_lecturer')->orderByDesc('upvotes')->orderByDesc('created_at')->get();

        return view($this->view . '.session-details', $data);
    }

    /**
     * My Notes - all notes across classes
     */
    public function myNotes(Request $request)
    {
        $data = $this->getStudentData();
        $data['title'] = 'My Class Notes';
        
        $query = StudentClassNote::with(['classSession.subject', 'classSession.teacher'])
            ->where('student_id', $data['student']->id)
            ->whereNotNull('content')
            ->where('content', '!=', '');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('content', 'like', "%{$search}%")
                  ->orWhere('title', 'like', "%{$search}%")
                  ->orWhereHas('classSession.subject', function($sq) use ($search) {
                      $sq->where('title', 'like', "%{$search}%")
                         ->orWhere('code', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('subject_id')) {
            $query->whereHas('classSession', function($q) use ($request) {
                $q->where('subject_id', $request->subject_id);
            });
        }

        $notes = $query->orderBy('updated_at', 'desc')->paginate(15);

        $data['notes'] = $notes;
        $data['route'] = $this->route;

        return view($this->view . '.my-notes', $data);
    }

    /**
     * My Attendance Stats
     */
    public function myAttendance()
    {
        $data = $this->getStudentData();
        $data['title'] = 'My Attendance';
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            $data['stats'] = [];
            return view($this->view . '.my-attendance', $data);
        }

        // Get attendance stats per subject
        $stats = DB::table('student_class_attendances as sca')
            ->join('class_sessions as cs', 'sca.class_session_id', '=', 'cs.id')
            ->join('subjects as s', 'cs.subject_id', '=', 's.id')
            ->where('sca.student_enroll_id', $enrollment->id)
            ->select(
                's.id as subject_id',
                's.code as subject_code',
                's.title as subject_title',
                DB::raw('COUNT(*) as total_classes'),
                DB::raw('SUM(CASE WHEN sca.clock_in_time IS NOT NULL THEN 1 ELSE 0 END) as attended'),
                DB::raw('SUM(CASE WHEN sca.is_late = 1 THEN 1 ELSE 0 END) as late_count'),
                DB::raw('SUM(CASE WHEN sca.clock_in_time IS NULL THEN 1 ELSE 0 END) as absent')
            )
            ->groupBy('s.id', 's.code', 's.title')
            ->orderBy('s.code')
            ->get();

        // Calculate percentages
        foreach ($stats as $stat) {
            $stat->attendance_percentage = $stat->total_classes > 0 
                ? round(($stat->attended / $stat->total_classes) * 100, 1)
                : 0;
        }

        $data['stats'] = $stats;
        $data['route'] = $this->route;

        return view($this->view . '.my-attendance', $data);
    }

    // ==================== API ENDPOINTS ====================

    /**
     * Send a message in the class chat
     */
    public function sendMessage(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'message' => 'required|string|max:1000',
            'reply_to_id' => 'nullable|exists:class_session_messages,id',
        ]);

        $data = $this->getStudentData();

        // The session is named in the request body; before this it was
        // used as given, so any student could post into any class in the
        // institution - and that text is rendered on the lecturer kiosk.
        if (!$this->studentMayAccess(
            \App\Models\ClassSession::find($request->session_id),
            $data['enrollment']
        )) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        $session = ClassSession::findOrFail($request->session_id);

        // Check if chat is enabled
        if (!($session->chat_enabled ?? true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Chat is disabled for this class'
            ], 403);
        }

        $message = ClassSessionMessage::create([
            'class_session_id' => $request->session_id,
            'student_id' => $data['student']->id,
            'sender_type' => ClassSessionMessage::SENDER_STUDENT,
            'message' => $request->message,
            'reply_to_id' => $request->reply_to_id,
        ]);

        $message->load('student');

        // TODO: Broadcast event for real-time update
        // event(new ClassMessageSent($message));

        return response()->json([
            'status' => 'success',
            'message' => $message->toArray(),
        ]);
    }

    /**
     * Get messages for polling (fallback if WebSocket unavailable)
     */
    public function getMessages(Request $request, $sessionId)
    {
        $lastId = $request->input('last_id', 0);
        
        $session = ClassSession::find($sessionId);
        $data = $this->getStudentData();

        // Was unscoped: any class's chat could be polled by id.
        if (!$this->studentMayAccess($session, $data['enrollment'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        if (!$session) {
            return response()->json(['status' => 'error', 'message' => 'Session not found'], 404);
        }
        
        // For joint classes, get messages from all sessions with same subject/time
        $jointSessionIds = $this->roomSessionIds($session);
        
        $messages = ClassSessionMessage::with(['student', 'user'])
            ->whereIn('class_session_id', $jointSessionIds)
            ->where('id', '>', $lastId)
            ->orderBy('created_at')
            ->get();

        // The same request brings answers, alerts and the student's own
        // clock-in, so the page asks no more often than it did for the chat.
        $attendance = StudentClassAttendance::where('class_session_id', $session->id)
            ->where('student_enroll_id', $data['enrollment']->id)->first();
        $board = $this->roomBoard($jointSessionIds, $attendance, (int) $data['student']->id);
        $changed = $request->filled('board') && $request->input('board') !== $board['stamp'];

        return response()->json([
            'status' => 'success',
            'messages' => $messages->map->toArray(),
            'present' => StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)->whereNotNull('clock_in_time')->count(),
        ] + ($changed ? ['board' => [
            'stamp' => $board['stamp'],
            'clocked_in' => (bool) $attendance?->clock_in_time,
            'status' => view($this->view . '._room_status', $board)->render(),
            'questions' => view($this->view . '._room_questions', $board)->render(),
            'alerts' => view($this->view . '._room_alerts', $board)->render(),
            'answered' => $board['questions']->where('status', ClassSessionQuestion::STATUS_ANSWERED)->count(),
        ]] : []));
    }

    /**
     * Save/update student note
     */
    public function saveNote(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'title' => 'nullable|string|max:255',
            'content' => 'nullable|string',
        ]);

        $data = $this->getStudentData();

        // The session is named in the request body; before this it was
        // used as given, so any student could post into any class in the
        // institution - and that text is rendered on the lecturer kiosk.
        if (!$this->studentMayAccess(
            \App\Models\ClassSession::find($request->session_id),
            $data['enrollment']
        )) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        
        $note = StudentClassNote::updateOrCreate(
            [
                'class_session_id' => $request->session_id,
                'student_id' => $data['student']->id,
            ],
            [
                'student_enroll_id' => $data['enrollment']->id ?? null,
                'title' => $request->title,
                'content' => $request->content,
            ]
        );

        return response()->json([
            'status' => 'success',
            'note' => $note,
        ]);
    }

    /**
     * Create an alert/reminder
     */
    public function createAlert(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'title' => 'required|string|max:255',
            'content' => 'nullable|string',
            'alert_type' => 'required|in:reminder,assignment,exam,important,deadline,other',
            'due_date' => 'nullable|date',
            'due_time' => 'nullable',
        ]);

        $data = $this->getStudentData();

        // The session is named in the request body; before this it was
        // used as given, so any student could post into any class in the
        // institution - and that text is rendered on the lecturer kiosk.
        if (!$this->studentMayAccess(
            \App\Models\ClassSession::find($request->session_id),
            $data['enrollment']
        )) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        $session = ClassSession::findOrFail($request->session_id);

        // Check if alerts are enabled
        if (!($session->allow_alerts ?? true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Alerts are disabled for this class'
            ], 403);
        }

        $alert = ClassSessionAlert::create([
            'class_session_id' => $request->session_id,
            'student_id' => $data['student']->id,
            'title' => $request->title,
            'content' => $request->content,
            'alert_type' => $request->alert_type,
            'due_date' => $request->due_date,
            'due_time' => $request->due_time,
        ]);

        $alert->load('student');

        return response()->json([
            'status' => 'success',
            'alert' => $alert,
        ]);
    }

    /**
     * Upvote an alert
     */
    public function upvoteAlert(Request $request, $alertId)
    {
        $data = $this->getStudentData();
        $alert = ClassSessionAlert::findOrFail($alertId);

        // Was unscoped: any alert in the system could be upvoted by id.
        if (!$this->studentInRoom($alert->classSession, $data['enrollment'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        
        $added = $alert->toggleUpvote($data['student']->id);
        
        return response()->json([
            'status' => 'success',
            'upvoted' => $added,
            'upvotes' => $alert->fresh()->upvotes,
        ]);
    }

    /**
     * Submit a question
     */
    public function submitQuestion(Request $request)
    {
        $request->validate([
            'session_id' => 'required|exists:class_sessions,id',
            'question' => 'required|string|max:1000',
            'is_anonymous' => 'nullable|boolean',
        ]);

        $data = $this->getStudentData();

        // The session is named in the request body; before this it was
        // used as given, so any student could post into any class in the
        // institution - and that text is rendered on the lecturer kiosk.
        if (!$this->studentMayAccess(
            \App\Models\ClassSession::find($request->session_id),
            $data['enrollment']
        )) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have access to this class'
            ], 403);
        }
        $session = ClassSession::findOrFail($request->session_id);

        // Check if questions are enabled
        if (!($session->allow_questions ?? true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Questions are disabled for this class'
            ], 403);
        }

        $question = ClassSessionQuestion::create([
            'class_session_id' => $request->session_id,
            'student_id' => $data['student']->id,
            'question' => $request->question,
            'is_anonymous' => $request->boolean('is_anonymous'),
        ]);

        return response()->json([
            'status' => 'success',
            'question' => $question,
        ]);
    }

    /**
     * Get live session status (for dashboard widget)
     */
    public function getLiveStatus()
    {
        $data = $this->getStudentData();
        $enrollment = $data['enrollment'];
        
        if (!$enrollment) {
            return response()->json([
                'status' => 'success',
                'has_live' => false,
                'sessions' => [],
            ]);
        }

        $today = Carbon::today();
        
        // Get active sessions
        $liveSessions = ClassSession::with(['subject', 'teacher'])
            ->whereDate('date', $today)
            ->where('status', ClassSession::STATUS_IN_PROGRESS)
            ->where('program_id', $enrollment->program_id)
            ->where('semester_id', $enrollment->semester_id)
            ->where('session_id', $enrollment->session_id)
            ->where(function($q) use ($enrollment) {
                $q->whereNull('section_id')
                  ->orWhere('section_id', $enrollment->section_id);
            })
            ->get();

        $sessionsData = [];
        foreach ($liveSessions as $session) {
            $attendance = StudentClassAttendance::where('class_session_id', $session->id)
                ->where('student_enroll_id', $enrollment->id)
                ->first();

            $sessionsData[] = [
                'id' => $session->id,
                'subject_code' => $session->subject->code ?? 'N/A',
                'subject_title' => $session->subject->title ?? 'Unknown',
                'teacher_name' => $session->teacher->name ?? 'Unknown',
                'started_at' => $session->actual_start_time ? $session->actual_start_time->format('H:i') : null,
                'scheduled_end' => $session->scheduled_end_time ? $session->scheduled_end_time->format('H:i') : null,
                'clocked_in' => $attendance && $attendance->clock_in_time ? true : false,
                'clock_in_time' => $attendance && $attendance->clock_in_time ? $attendance->clock_in_time->format('H:i') : null,
                'is_late' => $attendance ? $attendance->is_late : false,
            ];
        }

        return response()->json([
            'status' => 'success',
            'has_live' => count($sessionsData) > 0,
            'sessions' => $sessionsData,
        ]);
    }

    /**
     * Delete a student's note
     */
    public function deleteNote(StudentClassNote $note)
    {
        $data = $this->getStudentData();
        
        if (!$data['enrollment']) {
            return redirect()->back()->with('error', 'No active enrollment found.');
        }

        // Verify ownership
        if ($note->student_enroll_id !== $data['enrollment']->id) {
            return redirect()->back()->with('error', 'You can only delete your own notes.');
        }

        $note->delete();

        return redirect()->back()->with('success', 'Note deleted successfully.');
    }

    /**
     * Export all notes to text file
     */
    public function exportNotes()
    {
        $data = $this->getStudentData();
        
        if (!$data['enrollment']) {
            return redirect()->back()->with('error', 'No active enrollment found.');
        }

        $notes = StudentClassNote::with(['classSession.subject'])
            ->where('student_enroll_id', $data['enrollment']->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $content = "My Class Notes Export\n";
        $content .= "Exported: " . now()->format('F d, Y H:i') . "\n";
        $content .= "Student: " . $data['student']->first_name . " " . $data['student']->last_name . "\n";
        $content .= str_repeat("=", 60) . "\n\n";

        foreach ($notes as $note) {
            $content .= "Subject: " . ($note->classSession->subject->code ?? 'N/A') . " - " . ($note->classSession->subject->title ?? 'Unknown') . "\n";
            $content .= "Class Date: " . ($note->classSession->date ? $note->classSession->date->format('M d, Y') : 'N/A') . "\n";
            $content .= "Note Updated: " . $note->updated_at->format('M d, Y H:i') . "\n";
            $content .= str_repeat("-", 40) . "\n";
            $content .= $note->content . "\n";
            $content .= "\n" . str_repeat("=", 60) . "\n\n";
        }

        $filename = 'class-notes-export-' . now()->format('Y-m-d') . '.txt';

        return response($content)
            ->header('Content-Type', 'text/plain')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * Save logbook as delegated class representative.
     */
    public function saveLogbook(Request $request, $sessionId)
    {
        $data = $this->getStudentData();
        $enrollment = $data['enrollment'];

        if (!$enrollment) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active enrollment found.'
            ], 403);
        }

        $session = ClassSession::findOrFail($sessionId);

        // Verify this student is the delegated class rep
        if (!$session->logbook_delegated || $session->class_rep_enroll_id != $enrollment->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to fill this logbook.'
            ], 403);
        }

        $request->validate([
            'topic_covered' => 'required|string|max:255',
            'content_summary' => 'nullable|string|max:2000',
            'assignments_given' => 'nullable|string|max:500',
            'remarks' => 'nullable|string|max:1000',
        ]);

        // The same book the lecturer writes in, for every programme in the
        // room. The rep's summary used to go in another field, on their own
        // programme's record only, so the lecturer never saw it.
        $session->fillLogbook(
            $request->only(['topic_covered', 'content_summary', 'assignments_given', 'remarks']),
            'class_rep',
            $enrollment->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Logbook saved successfully!'
        ]);
    }

    /**
     * Mark attendance as delegated class representative.
     */
    public function markAttendance(Request $request, $sessionId)
    {
        $data = $this->getStudentData();
        $enrollment = $data['enrollment'];

        if (!$enrollment) {
            return response()->json([
                'status' => 'error',
                'message' => 'No active enrollment found.'
            ], 403);
        }

        $session = ClassSession::findOrFail($sessionId);

        // Verify this student is the delegated class rep for attendance
        if (!$session->attendance_delegated || $session->class_rep_enroll_id != $enrollment->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to mark attendance.'
            ], 403);
        }

        // Check if session is in progress
        if ($session->status !== ClassSession::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Class session is not active.'
            ], 400);
        }

        $request->validate([
            'student_id' => 'required|string',
        ]);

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

        // Find student attendance record - look across all joint sessions
        $attendance = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)
            ->where(function($query) use ($studentIdentifier) {
                $query->where('matricule', $studentIdentifier)
                    ->orWhereHas('studentEnroll.student', function($q) use ($studentIdentifier) {
                        $q->where('student_id', $studentIdentifier);
                    });
            })
            ->with(['studentEnroll.student', 'classSession.program'])
            ->first();

        if (!$attendance) {
            $programInfo = count($jointSessionIds) > 1 ? ' (checked ' . count($jointSessionIds) . ' programs)' : '';
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found in this class. Scanned: ' . $studentIdentifier . $programInfo
            ], 404);
        }

        // Get student name for response
        $studentName = 'Unknown Student';
        if ($attendance->studentEnroll && $attendance->studentEnroll->student) {
            $student = $attendance->studentEnroll->student;
            $studentName = $student->first_name . ' ' . $student->last_name;
        }

        // Get program info
        $programName = '';
        if ($attendance->classSession && $attendance->classSession->program) {
            $programName = $attendance->classSession->program->short_form ?? $attendance->classSession->program->title ?? '';
        }

        // Check if already clocked in
        if ($attendance->clock_in_time) {
            return response()->json([
                'status' => 'already_clocked_in',
                'message' => $studentName . ' has already clocked in at ' . $attendance->clock_in_time->format('H:i'),
                'student' => $studentName,
                'matricule' => $attendance->matricule,
                'program' => $programName,
                'clock_in_time' => $attendance->clock_in_time->format('H:i'),
            ]);
        }

        // The same clock-in as the lecturer's scanner: one rule for "late" (it
        // was a fixed 15 minutes here), and the attendance record is written
        // at once instead of when the class ends.
        $attendance->clockIn('Class Rep Scanner', $request->ip());
        $attendance->update(['marked_by_class_rep' => true]);

        return response()->json([
            'status' => 'success',
            'message' => $studentName . ' clocked in successfully!',
            'student' => $studentName,
            'matricule' => $attendance->matricule,
            'program' => $programName,
            'clock_in_time' => $attendance->clock_in_time->format('H:i'),
            'is_late' => $attendance->is_late,
            'action' => 'clock_in',
        ]);
    }
}
