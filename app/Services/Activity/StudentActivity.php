<?php

namespace App\Services\Activity;

use App\Http\Controllers\Student\ClassRoutineController;
use App\Models\ClassRoutine;
use App\Models\ClassSession;
use App\Models\ExamRoutine;
use App\Models\Fee;
use App\Models\ResitRequest;
use App\Models\ResitRequestWindow;
use App\Models\Session;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentAssignment;
use App\Models\StudentEnroll;
use App\Services\Academic\OutstandingCourses;
use App\Services\CourseRegistrationStatus;
use App\Services\Mailbox\Mailbox;
use App\Services\PlatformFeeAccess;
use Carbon\Carbon;

/**
 * What a student has to do, for the activity bubble: the same signals as the
 * dashboard's "waiting on you" list (registration, fees, messages, live
 * classes, resits, assignments, exams, new notices), worked out by the same
 * services, so the bubble and the pages never disagree.
 */
class StudentActivity
{
    public function items(Student $student): array
    {
        $enroll = $this->enrollment($student);
        $items = [];

        foreach (['platformFee', 'registration', 'liveClass', 'mail', 'fees', 'resits', 'assignments', 'nextClass', 'exams', 'notices'] as $source) {
            try {
                $items = array_merge($items, $this->{$source}($student, $enroll));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Activity: student source failed', ['source' => $source, 'error' => $e->getMessage()]);
            }
        }

        return $items;
    }

    public function links(Student $student): array
    {
        return [
            [route('student.class-routine.index'), 'fa-calendar-alt', __('Timetable')],
            [route('student.transcript.index'), 'fa-graduation-cap', __('Results')],
            [route('student.fees.index'), 'fa-money-bill-wave', __('Fees')],
            [route('student.mailbox.index'), 'fa-envelope', __('Mailbox')],
        ];
    }

    /** The enrolment the student is looking at (the programme switcher), else the current one. */
    public function enrollment(Student $student): ?StudentEnroll
    {
        return app(CourseRegistrationStatus::class)->currentEnrollment($student);
    }

    protected function platformFee(Student $student, ?StudentEnroll $enroll): array
    {
        if (app(PlatformFeeAccess::class)->grantsAccess($student)) {
            return [];
        }

        return [Activity::item('platform_fee', 'now', 'fa-id-card', '#d92d20', __('Pay your portal access fee'),
            __('The rest of the portal opens once it is recorded'), __('Pay'), route('student.platform-fee.payment'),
            null, __('Portal fee'))];
    }

    protected function registration(Student $student, ?StudentEnroll $enroll): array
    {
        $svc = app(CourseRegistrationStatus::class);
        $status = $svc->for($student, $enroll);

        if ($svc->needsAttention($status)) {
            $deadline = $status['deadline'];

            return [Activity::item('registration', 'now', 'fa-clipboard-list', '#7c3aed', $status['headline'],
                $deadline ? __('Before :when', ['when' => $deadline->closesAtLong()]) : __('Registration is open'),
                __('Register'), route('student.course-registration.index'), (int) $status['available'], __('Course registration'))];
        }
        if ($svc->missedDeadline($status)) {
            return [Activity::item('registration_missed', 'now', 'fa-exclamation-triangle', '#d92d20',
                __('You did not register any courses'), __('Speak to your department as soon as possible'),
                __('See'), route('student.course-registration.index'))];
        }

        return [];
    }

    protected function liveClass(Student $student, ?StudentEnroll $enroll): array
    {
        if (!$enroll) {
            return [];
        }
        $live = ClassSession::where('status', 'in_progress')
            ->where('program_id', $enroll->program_id)->where('semester_id', $enroll->semester_id)
            ->where('session_id', $enroll->session_id)
            ->where(fn ($q) => $q->whereNull('section_id')->orWhere('section_id', $enroll->section_id))
            ->whereDate('date', today())
            ->with(['subject:id,code,title', 'teacher:id,first_name,last_name'])->get();

        return $live->map(fn ($s) => Activity::item('live_' . $s->id, 'now', 'fa-broadcast-tower', '#15803d',
            __('Live now: :course', ['course' => optional($s->subject)->title ?: optional($s->subject)->code]),
            trim(optional($s->teacher)->first_name . ' ' . optional($s->teacher)->last_name) ?: __('Class in progress'),
            __('Join'), route('student.class-hub.index'), null, __('Class started')))->all();
    }

    protected function mail(Student $student, ?StudentEnroll $enroll): array
    {
        $n = app(Mailbox::class)->unreadCount(['student', (int) $student->id]);

        return $n ? [Activity::item('mail', 'now', 'fa-envelope', '#2563eb',
            trans_choice('{1} 1 unread message|[2,*] :count unread messages', $n, ['count' => $n]),
            __('From your lecturers or the school offices'), __('Read'), route('student.mailbox.index'), $n,
            __('New message'))] : [];
    }

    /** Fees past their due date need the student now; the rest is a reminder. */
    protected function fees(Student $student, ?StudentEnroll $enroll): array
    {
        $ids = StudentEnroll::where('student_id', $student->id)->pluck('id');
        $fees = Fee::whereIn('student_enroll_id', $ids)->whereIn('status', ['0', '2'])->get();

        $overdue = 0.0;
        $later = 0.0;
        $nextDue = null;
        foreach ($fees as $fee) {
            $balance = max(0, ($fee->fee_amount + $fee->fine_amount - $fee->discount_amount) - $fee->paid_amount);
            if ($balance <= 0) {
                continue;
            }
            if ($fee->due_date && Carbon::parse($fee->due_date)->lt(today())) {
                $overdue += $balance;
            } else {
                $later += $balance;
                if ($fee->due_date && (!$nextDue || Carbon::parse($fee->due_date)->lt($nextDue))) {
                    $nextDue = Carbon::parse($fee->due_date);
                }
            }
        }

        $items = [];
        if ($overdue > 0) {
            $items[] = Activity::item('fees_overdue', 'now', 'fa-money-bill-wave', '#d92d20',
                __('Fees overdue: :amount', ['amount' => static::money($overdue)]), __('Past the due date'),
                __('Pay'), route('student.fees.index'), null, __('Fees overdue'));
        }
        if ($later > 0) {
            $items[] = Activity::item('fees_due', 'remind', 'fa-money-bill-wave', '#b54708',
                __('Fees still to pay: :amount', ['amount' => static::money($later)]),
                $nextDue ? __('Next due :date', ['date' => $nextDue->translatedFormat('j M Y')]) : __('See your fee statement'),
                __('See'), route('student.fees.index'), null, null, true);
        }

        return $items;
    }

    /**
     * Courses failed this year with no resit asked for or declined yet, while
     * the school takes resit requests. Fails in a year recorded from the old
     * records are carry-overs, never resits, so they are not counted.
     */
    protected function resits(Student $student, ?StudentEnroll $enroll): array
    {
        if (!$enroll) {
            return [];
        }
        $current = Session::where('current', '1')->value('id');
        if (!$current) {
            return [];
        }
        $enrolls = StudentEnroll::where('student_id', $student->id)->where('program_id', $enroll->program_id)
            ->with('session:id,is_recorded')->get()->keyBy('semester_id');

        $n = 0;
        foreach (app(OutstandingCourses::class)->forEnrollment($enroll) as $row) {
            $from = $enrolls->get($row['from_semester_id']);
            if ($row['awaiting_resit'] || !$from || (int) $from->session_id !== (int) $current || optional($from->session)->is_recorded) {
                continue;
            }
            if (!ResitRequestWindow::acceptsRequests((int) $from->session_id, (int) $row['semester_type'])) {
                continue;
            }
            if (ResitRequest::where('student_enroll_id', $from->id)->where('subject_id', $row['subject_id'])->exists()) {
                continue;
            }
            $n++;
        }

        return $n ? [Activity::item('resits', 'now', 'fa-redo', '#b54708',
            trans_choice('{1} 1 failed course: resit or carry over?|[2,*] :count failed courses: resit or carry over?', $n, ['count' => $n]),
            __('Ask for a resit or decline it'), __('Decide'), route('student.resit.index'), $n, __('Resit'))] : [];
    }

    protected function assignments(Student $student, ?StudentEnroll $enroll): array
    {
        if (!$enroll) {
            return [];
        }
        $open = StudentAssignment::where('student_enroll_id', $enroll->id)->where('attendance', '!=', 1)
            ->whereHas('assignment', fn ($q) => $q->where('start_date', '<=', today())
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', today())))
            ->with('assignment:id,end_date')->get();
        if ($open->isEmpty()) {
            return [];
        }
        $due = $open->pluck('assignment.end_date')->filter()->sort()->first();

        return [Activity::item('assignments', 'unfinished', 'fa-tasks', '#0e7490',
            trans_choice('{1} 1 assignment to hand in|[2,*] :count assignments to hand in', $open->count(), ['count' => $open->count()]),
            $due ? __('Next due :date', ['date' => Carbon::parse($due)->translatedFormat('D j M')]) : __('Not yet submitted'),
            __('Open'), route('student.assignment.index'), $open->count())];
    }

    /** The class running now or the next one today, from the timetable. */
    protected function nextClass(Student $student, ?StudentEnroll $enroll): array
    {
        if (!$enroll) {
            return [];
        }
        $rows = ClassRoutine::where('status', '1')->where('session_id', $enroll->session_id)
            ->where('program_id', $enroll->program_id)->where('semester_id', $enroll->semester_id)
            ->where('section_id', $enroll->section_id)->with(['subject:id,code,title', 'room:id,title'])
            ->orderBy('start_time')->get();
        $nn = ClassRoutineController::nowAndNext($rows, ClassRoutineController::todayNumber());
        $row = $nn['current'] ?? $nn['next'] ?? null;
        if (!$row) {
            return [];
        }
        $course = optional($row->subject)->title ?: optional($row->subject)->code;
        $room = $row->room ? ' · ' . $row->room->title : '';

        return [Activity::item('class_' . $row->id, 'progress', 'fa-chalkboard', '#0e7490',
            $nn['current'] ? __('In class now: :course', ['course' => $course]) : __('Next class: :course', ['course' => $course]),
            substr((string) $row->start_time, 0, 5) . '–' . substr((string) $row->end_time, 0, 5) . $room,
            __('Timetable'), route('student.class-routine.index'))];
    }

    protected function exams(Student $student, ?StudentEnroll $enroll): array
    {
        if (!$enroll) {
            return [];
        }
        $exams = ExamRoutine::where('session_id', $enroll->session_id)->where('program_id', $enroll->program_id)
            ->where('semester_id', $enroll->semester_id)
            ->where(fn ($q) => $q->where('section_id', $enroll->section_id)->orWhereNull('section_id'))
            ->where('status', '1')->whereBetween('date', [today(), today()->addDays(14)])
            ->with('subject:id,code,title')->orderBy('date')->orderBy('start_time')->get();
        if ($exams->isEmpty()) {
            return [];
        }
        $first = $exams->first();

        return [Activity::item('exams', 'remind', 'fa-pen-alt', '#7c3aed',
            trans_choice('{1} 1 exam in the next two weeks|[2,*] :count exams in the next two weeks', $exams->count(), ['count' => $exams->count()]),
            __('First: :course on :date', ['course' => optional($first->subject)->code ?: optional($first->subject)->title,
                'date' => Carbon::parse($first->date)->translatedFormat('D j M')]),
            __('Timetable'), route('student.exam-routine.index'), $exams->count(), null, true)];
    }

    /** New notices, course materials, assignments and results, as the bell shows them. */
    protected function notices(Student $student, ?StudentEnroll $enroll): array
    {
        $items = [];
        foreach ($student->unreadNotifications()->latest()->limit(3)->get() as $note) {
            $d = $note->data;
            [$route, $withId, $icon] = match ($d['type'] ?? '') {
                'content' => ['student.download.show', true, 'fa-file-download'],
                'notice' => ['student.notice.show', true, 'fa-bullhorn'],
                'assignment' => ['student.assignment.index', false, 'fa-tasks'],
                'exam_results' => ['student.exam-results.index', false, 'fa-graduation-cap'],
                default => [null, false, 'fa-bell'],
            };
            if (!$route) {
                continue;
            }
            $items[] = Activity::item('note_' . $note->id, 'remind', $icon, '#475467', (string) ($d['title'] ?? __('Notification')),
                $note->created_at->diffForHumans(), __('Open'), $withId ? route($route, $d['id'] ?? 0) : route($route));
        }

        return $items;
    }

    public static function money($amount): string
    {
        static $symbol = null;
        $symbol = $symbol ?? (optional(Setting::where('status', '1')->first())->currency_symbol ?: 'XAF');

        return number_format((float) $amount, 0, '.', ' ') . ' ' . $symbol;
    }
}
