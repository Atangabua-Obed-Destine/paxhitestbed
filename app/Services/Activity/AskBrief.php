<?php

namespace App\Services\Activity;

use App\Models\Applicant;
use App\Models\ClassRoutine;
use App\Models\ExamRoutine;
use App\Models\Fee;
use App\Models\Grade;
use App\Models\Program;
use App\Models\ResitRequestWindow;
use App\Models\Session;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Services\Academic\OutstandingCourses;
use App\Services\Academic\ProgrammeResults;
use App\Services\CourseRegistrationStatus;
use App\User;
use Carbon\Carbon;

/**
 * What "Ask" knows about the person asking: their own records only, as a
 * compact brief, and the screens it may point them to (`links`: key => [label,
 * url]). The model answers from this and nothing else; it names a screen by
 * its key and the server turns the key into the address, so an answer can
 * never carry a link of its own making.
 *
 * A student's brief holds that student's fees, results, timetable and so on;
 * a member of staff's, what waits for them and the screens their role opens —
 * never another person's record; an applicant's, their own applications.
 */
class AskBrief
{
    /** @return array{facts: array, links: array<string, array{0: string, 1: string}>} */
    public function for(string $portal, $person): array
    {
        $setting = Setting::where('status', '1')->first();
        $common = [
            'today' => now()->translatedFormat('l j F Y, H:i'),
            'school' => optional($setting)->title,
            'currency' => optional($setting)->currency_symbol ?: 'XAF',
            'waiting_for_you' => collect(Activity::build($portal, $person)['items'])
                ->map(fn ($i) => ['what' => $i['title'], 'detail' => $i['sub'], 'group' => $i['group']])->values()->all(),
        ];

        [$facts, $links] = match ($portal) {
            'student' => $this->student($person),
            'staff' => $this->staff($person),
            'applicant' => $this->applicant($person),
        };

        // every screen the list itself points to can be offered too
        foreach (Activity::build($portal, $person)['items'] as $i) {
            if ($i['url'] && $i['label']) {
                $links['item_' . preg_replace('/[^a-z0-9_]/', '_', $i['key'])] = [$i['title'], $i['url']];
            }
        }

        return ['facts' => $common + $facts, 'links' => $links];
    }

    protected function student(Student $student): array
    {
        $enroll = app(StudentActivity::class)->enrollment($student);
        $facts = [
            'you' => ['first_name' => $student->first_name, 'student_id' => $student->student_id ?? null],
        ];

        if ($enroll) {
            $enroll->loadMissing(['program', 'session', 'semester', 'section']);
            $facts['you'] += [
                'matricule' => $enroll->matricule,
                'programme' => optional($enroll->program)->title,
                'academic_year' => optional($enroll->session)->title,
                'semester' => optional($enroll->semester)->title,
                'class_group' => optional($enroll->section)->title,
            ];

            $summary = app(ProgrammeResults::class)->summary($student, (int) $enroll->program_id);
            $facts['results_overall'] = [
                'cgpa' => $summary['cgpa'] ?? null,
                'credits_earned' => $summary['credits_earned'] ?? null,
                'credits_attempted' => $summary['credits_attempted'] ?? null,
            ];
            $facts['published_marks'] = $this->marks($student, (int) $enroll->program_id);
            $facts['courses_still_owed'] = app(OutstandingCourses::class)->forEnrollment($enroll)
                ->map(fn ($r) => ['course' => trim($r['subject_code'] . ' ' . $r['subject_title']), 'best_mark' => $r['best_marks'],
                    'pass_mark' => $r['pass_mark'], 'failed_in' => trim($r['from_session'] . ' ' . $r['from_semester']),
                    'waiting_to_sit_resit' => $r['awaiting_resit']])->values()->all();

            $status = app(CourseRegistrationStatus::class)->for($student, $enroll);
            $facts['course_registration'] = [
                'state' => $status['state'], 'headline' => $status['headline'], 'detail' => $status['detail'],
                'registered' => $status['registered'], 'deadline' => $status['deadline'] ? $status['deadline']->closesAtLong() : null,
                'registered_courses' => $enroll->subjects->map(fn ($s) => trim($s->code . ' ' . $s->title))->values()->all(),
            ];

            $days = [1 => 'Saturday', 2 => 'Sunday', 3 => 'Monday', 4 => 'Tuesday', 5 => 'Wednesday', 6 => 'Thursday', 7 => 'Friday'];
            $facts['weekly_timetable'] = ClassRoutine::where('status', '1')->where('session_id', $enroll->session_id)
                ->where('program_id', $enroll->program_id)->where('semester_id', $enroll->semester_id)
                ->where('section_id', $enroll->section_id)->with(['subject:id,code,title', 'room:id,title', 'teacher:id,first_name,last_name'])
                ->orderBy('day')->orderBy('start_time')->limit(60)->get()
                ->map(fn ($r) => ['day' => $days[(int) $r->day] ?? $r->day, 'from' => substr((string) $r->start_time, 0, 5), 'to' => substr((string) $r->end_time, 0, 5),
                    'course' => trim(optional($r->subject)->code . ' ' . optional($r->subject)->title), 'room' => optional($r->room)->title,
                    'lecturer' => trim(optional($r->teacher)->first_name . ' ' . optional($r->teacher)->last_name) ?: null])->all();

            $facts['exams_coming'] = ExamRoutine::where('session_id', $enroll->session_id)->where('program_id', $enroll->program_id)
                ->where('semester_id', $enroll->semester_id)->where(fn ($q) => $q->where('section_id', $enroll->section_id)->orWhereNull('section_id'))
                ->where('status', '1')->where('date', '>=', today())->with('subject:id,code,title')->orderBy('date')->limit(20)->get()
                ->map(fn ($e) => ['date' => Carbon::parse($e->date)->translatedFormat('D j M Y'), 'from' => substr((string) $e->start_time, 0, 5),
                    'course' => trim(optional($e->subject)->code . ' ' . optional($e->subject)->title)])->all();

            $total = StudentAttendance::where('student_enroll_id', $enroll->id)->count();
            $present = StudentAttendance::where('student_enroll_id', $enroll->id)->where('attendance', '1')->count();
            $facts['attendance_this_semester'] = $total ? ['present' => $present, 'recorded' => $total, 'percent' => round($present / $total * 100)] : null;

            $window = ResitRequestWindow::forEnrollment($enroll);
            $facts['resit_requests'] = $window && !$window->is_open
                ? ResitRequestWindow::noteFor((int) $enroll->session_id, (int) optional($enroll->semester)->semester_type)
                : __('open');
        }

        $ids = StudentEnroll::where('student_id', $student->id)->pluck('id');
        $facts['fees'] = Fee::whereIn('student_enroll_id', $ids)->with(['category:id,title', 'studentEnroll.session:id,title'])
            ->orderBy('due_date')->limit(40)->get()
            ->map(fn ($f) => [
                'fee' => optional($f->category)->title, 'year' => optional(optional($f->studentEnroll)->session)->title,
                'amount' => (float) $f->fee_amount + (float) $f->fine_amount - (float) $f->discount_amount, 'paid' => (float) $f->paid_amount,
                'balance' => max(0, (float) $f->fee_amount + (float) $f->fine_amount - (float) $f->discount_amount - (float) $f->paid_amount),
                'due' => $f->due_date ? Carbon::parse($f->due_date)->format('Y-m-d') : null,
                'status' => ['0' => 'unpaid', '1' => 'paid', '2' => 'partly paid'][(string) $f->status] ?? 'other',
            ])->all();

        $links = [];
        foreach ([
            'fees' => ['student.fees.index', __('Fees')],
            'results' => ['student.transcript.index', __('Results and transcript')],
            'exam_results' => ['student.exam-results.index', __('Exam results')],
            'timetable' => ['student.class-routine.index', __('Timetable')],
            'exam_timetable' => ['student.exam-routine.index', __('Exam timetable')],
            'course_registration' => ['student.course-registration.index', __('Course registration')],
            'resits' => ['student.resit.index', __('Resits')],
            'assignments' => ['student.assignment.index', __('Assignments')],
            'class_hub' => ['student.class-hub.index', __('Class Hub')],
            'mailbox' => ['student.mailbox.index', __('Mailbox')],
            'portal_fee' => ['student.platform-fee.payment', __('Portal access fee')],
        ] as $key => [$route, $label]) {
            if (\Route::has($route)) {
                $links[$key] = [$label, route($route)];
            }
        }

        return [$facts, $links];
    }

    /** Published marks of the programme, newest first: course, mark, grade, when. */
    protected function marks(Student $student, int $programId): array
    {
        $grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $ids = StudentEnroll::where('student_id', $student->id)->where('program_id', $programId)->pluck('id');

        return SubjectMarking::whereIn('student_enroll_id', $ids)->where('workflow_state', SubjectMarking::STATE_PUBLISHED)
            ->with(['subject:id,code,title,credit_hour', 'studentEnroll.session:id,title', 'studentEnroll.semester:id,title'])
            ->orderByDesc('id')->limit(80)->get()
            ->filter(fn ($m) => (bool) $m->is_visible_to_student)
            ->map(function ($m) use ($grades) {
                $mark = round((float) $m->total_marks);
                $grade = $grades->first(fn ($g) => $mark >= (float) $g->min_mark && $mark <= (float) $g->max_mark);

                return ['course' => trim(optional($m->subject)->code . ' ' . optional($m->subject)->title), 'credits' => optional($m->subject)->credit_hour,
                    'mark' => $mark, 'grade' => optional($grade)->title,
                    'when' => trim(optional(optional($m->studentEnroll)->session)->title . ' ' . optional(optional($m->studentEnroll)->semester)->title)];
            })->values()->all();
    }

    protected function staff(User $user): array
    {
        $facts = [
            'you' => ['name' => trim($user->first_name . ' ' . $user->last_name), 'roles' => $user->roles->pluck('name')->values()->all()],
        ];

        $session = Session::where('status', '1')->where('current', '1')->first();
        if ($session) {
            $days = [1 => 'Saturday', 2 => 'Sunday', 3 => 'Monday', 4 => 'Tuesday', 5 => 'Wednesday', 6 => 'Thursday', 7 => 'Friday'];
            $classes = ClassRoutine::where('teacher_id', $user->id)->where('session_id', $session->id)->where('status', '1')
                ->with(['subject:id,code,title', 'room:id,title', 'program:id,title', 'semester:id,title'])
                ->orderBy('day')->orderBy('start_time')->limit(60)->get();
            if ($classes->count()) {
                $facts['your_teaching_timetable'] = $classes->map(fn ($r) => ['day' => $days[(int) $r->day] ?? $r->day,
                    'from' => substr((string) $r->start_time, 0, 5), 'to' => substr((string) $r->end_time, 0, 5),
                    'course' => trim(optional($r->subject)->code . ' ' . optional($r->subject)->title),
                    'class' => trim(optional($r->program)->title . ' ' . optional($r->semester)->title), 'room' => optional($r->room)->title])->all();
            }
            $facts['current_academic_year'] = $session->title;
        }

        // the screens this person's role opens, for "where do I…?"
        $links = [];
        $facts['screens_you_can_open'] = [];
        foreach (ScreenDirectory::screens() as $screen) {
            if (!ScreenDirectory::permits($screen, $user) || !\Route::has($screen['route'])) {
                continue;
            }
            $key = 'screen_' . str_replace(['admin.', '.', '-'], ['', '_', '_'], $screen['route']);
            $links[$key] = [$screen['label'], route($screen['route'])];
            $facts['screens_you_can_open'][] = ['key' => $key, 'screen' => $screen['label'], 'for' => $screen['description']];
        }
        $links['mailbox'] = [__('Mailbox'), route('admin.mailbox.index')];
        $links['my_attendance'] = [__('My attendance'), route('admin.staff-daily-attendance.my-attendance')];

        return [$facts, $links];
    }

    protected function applicant(Applicant $applicant): array
    {
        $links = ['my_applications' => [__('My applications'), route('application.dashboard')]];
        if (\Route::has('application.create')) {
            $links['new_application'] = [__('Start a new application'), route('application.create')];
        }

        $apps = $applicant->applications()->with(['program:id,title', 'session:id,title', 'degreeType:id,title',
            'admissionFee.paymentReceipts', 'documents', 'approvals'])->orderByDesc('id')->limit(5)->get();
        $facts = [
            'you' => ['first_name' => $applicant->first_name ?? null],
            'your_applications' => $apps->map(function ($a) use (&$links) {
                $fee = $a->admissionFee;
                $receipt = $fee ? $fee->paymentReceipts->sortByDesc('id')->first() : null;
                $links['timeline_' . $a->id] = [__('Progress of :p', ['p' => optional($a->program)->title]), route('application.timeline', $a)];
                if ($a->stage === 'draft') {
                    $links['form_' . $a->id] = [__('Application form'), route('application.edit', $a)];
                }

                return [
                    'reference' => $a->registration_no, 'programme' => optional($a->program)->title, 'degree' => optional($a->degreeType)->title,
                    'intake' => optional($a->session)->title, 'stage' => $a->progress_label,
                    'form_done_percent' => $a->stage === 'draft' ? (int) $a->draft_progress : 100,
                    'admission_fee' => $fee ? ['amount' => (float) $fee->fee_amount, 'paid' => (float) $fee->paid_amount,
                        'receipt' => optional($receipt)->verification_status, 'receipt_note' => optional($receipt)->verification_note] : null,
                    'documents_to_send_again' => $a->documents->filter(fn ($d) => $d->needsAttention())
                        ->map(fn ($d) => ['document' => $d->document_type, 'why' => $d->rejection_reason])->values()->all(),
                    'review_steps' => collect(app(\App\Services\ApplicationApprovalService::class)->state($a)['steps'])
                        ->filter(fn ($s) => \App\Models\Application::approvalStepMap()[$s['key']]['visible'] ?? true)
                        ->map(fn ($s) => ['step' => $s['title'], 'state' => $s['state']])->values()->all(),
                ];
            })->all(),
            'intakes_open' => Session::where('applications_open', 1)->orderBy('title', 'desc')->pluck('title')->all(),
            'programmes_offered' => Program::where('status', '1')->orderBy('title')->pluck('title')->all(),
        ];

        return [$facts, $links];
    }
}
