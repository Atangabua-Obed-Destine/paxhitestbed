<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClassRoutine;
use App\Models\CourseRegistrationDeadline;
use App\Models\ExamType;
use App\Models\MarksDeadline;
use App\Models\MarksDeadlineExtension;
use App\Models\Session;
use App\Services\Academic\CourseGroups;
use App\Services\Academic\MarksDeadlines;
use App\Services\Academic\MarksProgress;
use App\Services\Mailbox\Mailbox;
use App\Services\Mailbox\Members;
use App\User;
use Carbon\Carbon;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Marks deadlines, for the office: the date of each semester type and exam
 * type, who has submitted, extensions for one lecturer, reminders, and the
 * lecturers of courses without a class hour.
 */
class MarksDeadlineController extends Controller
{
    public function __construct(protected MarksProgress $progress)
    {
        $this->middleware('permission:' . MarksDeadlines::PERMISSION);
    }

    public function index(Request $request)
    {
        $sessions = Session::where('status', '1')->orderByDesc('id')->get();
        $session = $sessions->firstWhere('id', (int) $request->session) ?? $sessions->firstWhere('current', 1) ?? $sessions->first();
        $types = ExamType::where('status', '1')->orderBy('is_final')->orderBy('title')->get();
        if (!$session || $types->isEmpty()) {
            return view('admin.marks-deadline.index', ['title' => __('Marks deadlines'), 'sessions' => $sessions, 'session' => $session, 'cards' => collect()]);
        }

        $deadlines = MarksDeadline::with(['examType', 'setter'])->where('session_id', $session->id)->get()
            ->keyBy(fn ($d) => $d->semester_type . ':' . $d->exam_type_id);

        $cards = collect();
        foreach ([1, 2] as $semesterType) {
            foreach ($types as $type) {
                $courses = $this->progress->courses((int) $session->id, $semesterType, $type);
                $cards->push([
                    'semester_type' => $semesterType, 'type' => $type,
                    'title' => CourseRegistrationDeadline::typeLabel($semesterType) . ' ' . $type->title,
                    'deadline' => $deadlines->get($semesterType . ':' . $type->id),
                    'courses' => $courses, 'summary' => $this->progress->summary($courses),
                ]);
            }
        }

        // the one asked for, else the nearest date still ahead, else the last one set, else the first
        $chosen = $cards->first(fn ($c) => $c['semester_type'] === (int) $request->semester_type && (int) $c['type']->id === (int) $request->type)
            ?? $cards->filter(fn ($c) => $c['deadline'] && !$c['deadline']->isPast())->sortBy(fn ($c) => $c['deadline']->closes_at)->first()
            ?? $cards->filter(fn ($c) => $c['deadline'])->sortByDesc(fn ($c) => $c['deadline']->closes_at)->first()
            ?? $cards->first();

        $users = User::whereIn('id', $chosen['courses']->pluck('teacher_id')->filter()->unique())->get()->keyBy('id');
        $deadline = $chosen['deadline'];
        $extensions = $deadline
            ? MarksDeadlineExtension::with(['user', 'subject', 'granter'])->where('marks_deadline_id', $deadline->id)->orderByDesc('closes_at')->get()
            : collect();
        $reminded = $deadline
            ? DB::table('marks_reminders')->where('marks_deadline_id', $deadline->id)->groupBy('user_id')
                ->selectRaw('user_id, max(created_at) as last_at, count(*) as n')->get()->keyBy('user_id')
            : collect();

        $lecturers = $chosen['courses']->where('teacher_id', '>', 0)->groupBy('teacher_id')->map(fn ($rows, $id) => [
            'id' => (int) $id,
            'name' => optional($users->get($id))->name ?: __('Staff no. :id', ['id' => $id]),
            'courses' => $rows->values(),
            'done' => $rows->where('state', MarksProgress::DONE)->count(),
            'left' => $rows->where('state', '!=', MarksProgress::DONE)->count(),
            'extensions' => $extensions->where('user_id', $id)->values(),
            'reminded' => $reminded->get($id),
        ])->sortBy([['left', 'desc'], ['name', 'asc']])->values();

        return view('admin.marks-deadline.index', [
            'title' => __('Marks deadlines'),
            'sessions' => $sessions, 'session' => $session, 'cards' => $cards, 'chosen' => $chosen,
            'lecturers' => $lecturers, 'extensions' => $extensions,
            'noLecturer' => $noLecturer = $chosen['courses']->where('teacher_id', 0)->where('state', '!=', MarksProgress::DONE)->values(),
            'semesters' => DB::table('semesters')->pluck('title', 'id'),
            'programs' => DB::table('programs')->pluck('title', 'id'),
            'staff' => $this->lecturers()->get(),
            'reminder' => $deadline ? $this->reminderText($deadline) : null,
        ]);
    }

    /** Set, move or remove one deadline (here or on the Academic Session screen). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'session_id' => 'required|exists:sessions,id',
            'semester_type' => 'required|in:1,2',
            'exam_type_id' => 'required|exists:exam_types,id',
            'remove' => 'nullable|boolean',
            'closes_at' => 'required_unless:remove,1|nullable|date',
            'note' => 'nullable|string|max:191',
            'office_extra_days' => 'nullable|integer|min:0|max:60',
        ]);
        $key = ['session_id' => (int) $data['session_id'], 'semester_type' => (int) $data['semester_type'], 'exam_type_id' => (int) $data['exam_type_id']];
        $deadline = MarksDeadline::firstOrNew($key);
        $name = $deadline->title() . ', ' . Session::find($key['session_id'])->title;

        if ($request->boolean('remove')) {
            if ($deadline->exists) {
                $deadline->delete();
            }
            Flasher::addSuccess(__('The :title marks deadline has been removed. Marks are open with no deadline.', ['title' => $name]), __('msg_success'));

            return redirect()->back();
        }

        $deadline->closes_at = Carbon::parse($data['closes_at']);
        $deadline->note = $request->filled('note') ? trim($data['note']) : null;
        if ($request->filled('office_extra_days')) {
            $deadline->office_extra_days = (int) $data['office_extra_days'];
        }
        $deadline->set_by = Auth::id();
        $deadline->save();

        Flasher::addSuccess($deadline->isPast()
            ? __(':title: marks are closed as of :when.', ['title' => $name, 'when' => $deadline->closesAtLabel()])
            : __(':title: marks are due by :when (:left).', ['title' => $name, 'when' => $deadline->closesAtLabel(), 'left' => $deadline->countdown()]),
            __('msg_success'));

        $registration = CourseRegistrationDeadline::for($key['session_id'], $key['semester_type']);
        if ($registration && $registration->closes_at->gt($deadline->closes_at)) {
            Flasher::addWarning(__('Course registration for this semester closes later, on :when. A student who registers after the marks deadline will have no mark.', [
                'when' => $registration->closesAtLabel(),
            ]), __('msg_warning'));
        }

        return redirect()->back();
    }

    /** Those who can be given a course: the people the timetable offers as teachers. */
    protected function lecturers()
    {
        return User::where('status', '1')->whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->orderBy('first_name')->orderBy('last_name');
    }

    /**
     * Name, change or take away the lecturers of a course without a class hour,
     * one for each class that takes it. A course on the timetable gets its
     * lecturers there.
     */
    public function assign(Request $request)
    {
        $data = $request->validate([
            'session_id' => 'required|exists:sessions,id',
            'semester_type' => 'required|in:1,2',
            'exam_type_id' => 'required|exists:exam_types,id',
            'subject_id' => 'required|exists:subjects,id',
            'remove' => 'nullable|boolean',
            'lecturers' => 'required_unless:remove,1|array',
            'lecturers.*' => 'nullable|integer',
        ]);
        $course = $this->progress->courses((int) $data['session_id'], (int) $data['semester_type'], ExamType::find($data['exam_type_id']))
            ->first(fn ($c) => CourseGroups::same($c['subject_id'], (int) $data['subject_id']));
        if (!$course || ($course['teacher_id'] && !$course['assigned'])) {
            Flasher::addError($course
                ? __(':code is on the timetable now. Change its lecturer there.', ['code' => $course['codes']])
                : __('No student is registered for this course any more.'), __('msg_error'));

            return redirect()->back();
        }

        $remove = $request->boolean('remove');
        if (!$remove && !$course['no_hour']) {
            Flasher::addError(__(':code is taught in class hours: add it to the timetable. If it really has none, such as an internship, mark it so on the course first.', ['code' => $course['codes']]), __('msg_error'));

            return redirect()->back();
        }
        $seats = collect($course['classes'])->flatMap(fn ($c) => collect($c['seats'])->map(fn ($s) => $s + ['semester_id' => $c['semester_id'], 'section_id' => $c['section_id']]));
        $chosen = collect($data['lecturers'] ?? [])->map(fn ($id) => (int) $id);
        $allowed = $this->lecturers()->whereIn('id', $chosen->filter()->unique())->pluck('id')->map(fn ($id) => (int) $id);
        if (!$remove && $seats->contains(fn ($s) => !$allowed->contains($chosen->get($s['key'])))) {
            Flasher::addError(__('Choose a lecturer for every class of :code.', ['code' => $course['codes']]), __('msg_error'));

            return redirect()->back();
        }

        DB::transaction(function () use ($course, $data, $seats, $chosen, $remove) {
            ClassRoutine::assignedTo($course['subject_id'], (int) $data['session_id'], (int) $data['semester_type'])->get()->each->delete();
            foreach ($remove ? [] : $seats as $seat) {
                foreach ($seat['subject_ids'] as $subjectId) {
                    ClassRoutine::create([
                        'teacher_id' => $chosen[$seat['key']], 'subject_id' => $subjectId, 'session_id' => $data['session_id'],
                        'program_id' => $seat['program_id'], 'semester_id' => $seat['semester_id'], 'section_id' => $seat['section_id'], 'status' => 1,
                    ]);
                }
            }
        });

        $names = User::whereIn('id', $allowed)->get()->pluck('name')->implode(', ');
        Flasher::addSuccess($remove
            ? __(':code has no lecturer any more.', ['code' => $course['codes']])
            : __(':code: :who can now open the marks sheet and submit the marks.', ['code' => $course['codes'], 'who' => $names]), __('msg_success'));

        return redirect()->back();
    }

    /** More time for one lecturer: one course, or all their courses. */
    public function extend(Request $request, MarksDeadline $deadline)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'subject_id' => 'nullable|exists:subjects,id',
            'closes_at' => 'required|date|after:now',
            'reason' => 'required|string|max:191',
        ], ['closes_at.after' => __('Choose a date and time still to come.')]);

        $until = Carbon::parse($data['closes_at']);
        if ($until->lte($deadline->closes_at)) {
            Flasher::addError(__('The new date must be later than the deadline itself (:when).', ['when' => $deadline->closesAtLabel()]), __('msg_error'));

            return redirect()->back()->withInput();
        }

        $extension = MarksDeadlineExtension::updateOrCreate(
            ['marks_deadline_id' => $deadline->id, 'user_id' => (int) $data['user_id'], 'subject_id' => $data['subject_id'] ?? null],
            ['closes_at' => $until, 'reason' => trim($data['reason']), 'granted_by' => Auth::id()]
        );

        Flasher::addSuccess(__(':who now has until :when for :what.', [
            'who' => $extension->user->name, 'when' => $extension->closesAtLabel(),
            'what' => $extension->subject ? $extension->subject->code : __('all their courses'),
        ]), __('msg_success'));

        return redirect()->back();
    }

    public function endExtension(MarksDeadlineExtension $extension)
    {
        $extension->delete();
        Flasher::addSuccess(__('The extra time has been taken back. The deadline applies to :who again.', ['who' => optional($extension->user)->name]), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Write to the chosen lecturers who still owe marks. Each gets their own
     * message, with their own courses listed under the text.
     */
    public function remind(Request $request, MarksDeadline $deadline, Mailbox $mailbox)
    {
        $data = $request->validate([
            'users' => 'required|array|min:1',
            'users.*' => 'integer',
            'message' => 'required|string|max:2000',
        ], ['users.required' => __('Choose at least one lecturer.')]);

        $owed = $this->progress->courses((int) $deadline->session_id, (int) $deadline->semester_type, $deadline->examType)
            ->where('state', '!=', MarksProgress::DONE)->groupBy('teacher_id');
        $from = [Members::STAFF, (int) Auth::id()];
        $sent = 0;
        $missed = [];

        foreach (User::whereIn('id', $data['users'])->get() as $lecturer) {
            $courses = $owed->get($lecturer->id);
            if (!$courses) {
                continue; // finished since the page was opened
            }
            if ((int) $lecturer->id === (int) Auth::id()) {
                $missed[] = __('you (you cannot write to yourself)');
                continue;
            }
            $list = $courses->map(fn ($c) => '- ' . $c['codes'] . ' ' . $c['title'] . ': '
                . __(':in of :total students submitted', ['in' => $c['in'], 'total' => $c['total']])
                . ($c['draft'] ? ' (' . __(':n in draft', ['n' => $c['draft']]) . ')' : ''))->implode("\n");
            try {
                $mailbox->start($from, [[Members::STAFF, (int) $lecturer->id]], __(':title marks: please submit', ['title' => $deadline->title()]),
                    trim($data['message']) . "\n\n" . $list . "\n\n" . route('admin.exam-marking.index'));
                DB::table('marks_reminders')->insert(['marks_deadline_id' => $deadline->id, 'user_id' => $lecturer->id, 'sent_by' => Auth::id(), 'created_at' => now()]);
                $sent++;
            } catch (\InvalidArgumentException $e) {
                $missed[] = $lecturer->name . ' (' . $e->getMessage() . ')';
            }
        }

        if ($sent) {
            Flasher::addSuccess(trans_choice('{1} Reminder sent to 1 lecturer.|[2,*] Reminder sent to :count lecturers.', $sent, ['count' => $sent]), __('msg_success'));
        }
        if ($missed) {
            Flasher::addWarning(__('Not sent to: :names', ['names' => implode(', ', $missed)]), __('msg_warning'));
        }
        if (!$sent && !$missed) {
            Flasher::addSuccess(__('Nobody to remind: the marks have come in.'), __('msg_success'));
        }

        return redirect()->back();
    }

    protected function reminderText(MarksDeadline $deadline): string
    {
        return $deadline->isPast()
            ? __('The deadline for :title marks was :when, and these courses are not fully submitted. Please see Academic Affairs about extra time.', ['title' => $deadline->title(), 'when' => $deadline->closesAtLong()])
            : __(':title marks are due by :when. These courses of yours are not fully submitted yet. A draft does not count: please press Submit marks before then.', ['title' => $deadline->title(), 'when' => $deadline->closesAtLong()]);
    }
}
