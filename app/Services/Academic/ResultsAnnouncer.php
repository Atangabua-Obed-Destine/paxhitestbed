<?php

namespace App\Services\Academic;

use App\Mail\ResultsPublished;
use App\Models\ExamType;
use App\Models\MailSetting;
use App\Models\Notice;
use App\Models\NoticeCategory;
use App\Models\ResultAccessBlock;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\Subject;
use App\Notifications\NoticeNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Tells students that results of theirs were published.
 *
 * Every way of publishing (Exam Publishing one course or many, the Subject
 * Marking screen, republishing one student) hands what it published to add().
 * Once the request is over, send() looks again at what is really published
 * now, so a publish that was rolled back tells nobody, and then:
 *
 *  - puts one notice on the portal per exam type and publish time,
 *  - rings the bell of each student, pointing at their Exam Results page,
 *  - on WhatsApp, where the school uses it, tells those who agreed that they are out,
 *  - emails them which of their courses are out and from when they can see
 *    them, never the marks: those are shown only after signing in.
 *
 * Emails go in blind copy, fifty at a time, one email per list of courses, to
 * the school's own address; like the mailbox alerts they are sent after the
 * page has gone back to the browser, as the server runs no queue worker.
 */
class ResultsAnnouncer
{
    public const BCC_CHUNK = 50;

    /** @var array<string, array{enroll:int, subject:int, type:int}> */
    protected array $pending = [];

    protected bool $hooked = false;

    /** @var array<int, array> what send() did, for tests and logs */
    public array $sent = [];

    /** @var array<int, int> blind copies per email that went out */
    public array $mailed = [];

    /** A result of this enrolment, course and exam type was published. */
    public function add(int $enrollId, int $subjectId, int $examTypeId): void
    {
        $this->pending[$enrollId . ':' . $subjectId . ':' . $examTypeId] = ['enroll' => $enrollId, 'subject' => $subjectId, 'type' => $examTypeId];

        if (!$this->hooked && !app()->runningInConsole()) {
            $this->hooked = true;
            app()->terminating(fn () => $this->send());
        }
    }

    /** Every enrolment with a mark in these courses of this exam type, in this class. */
    public function addClass(array $subjectIds, int $examTypeId, int $programId, int $sessionId, int $semesterId, ?int $sectionId): void
    {
        $enrolls = StudentEnroll::where('program_id', $programId)->where('session_id', $sessionId)->where('semester_id', $semesterId)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->whereIn('status', [1, 2])->pluck('id');

        DB::table('exams')->whereIn('subject_id', $subjectIds)->where('exam_type_id', $examTypeId)
            ->whereIn('student_enroll_id', $enrolls)->where('attendance', 1)->whereNotNull('achieve_marks')
            ->get(['student_enroll_id', 'subject_id'])
            ->each(fn ($e) => $this->add((int) $e->student_enroll_id, (int) $e->subject_id, $examTypeId));
    }

    public function pending(): array
    {
        return array_values($this->pending);
    }

    /** Announce what was added and is really published. Safe to call more than once. */
    public function send(): void
    {
        $items = $this->pending;
        $this->pending = [];
        if (!$items) {
            return;
        }

        try {
            $found = $this->published(array_values($items));
            if (!$found) {
                return;
            }
            $mail = [];
            foreach (collect($found)->groupBy(fn ($r) => $r['type'] . '|' . $r['visible']->format('Y-m-d H:i')) as $group) {
                $mail = array_merge($mail, $this->announce($group->all()));
            }
            $this->mail($mail);
        } catch (\Throwable $e) {
            Log::error('Results announcement failed: ' . $e->getMessage(), ['items' => count($items), 'trace' => $e->getTraceAsString()]);
        }
    }

    /**
     * The items that are published now for the student, with the moment they can see them.
     * Left out: a result unpublished for that student, or a semester whose results are withheld.
     *
     * @return array<int, array{enroll:int, student:int, subject:int, type:int, visible:Carbon, program:int, session:int, semester:int}>
     */
    public function published(array $items): array
    {
        $out = [];
        foreach (array_chunk($items, 500) as $chunk) {
            $rows = DB::table('subject_marking_exam_states as s')
                ->join('subject_markings as m', 'm.id', '=', 's.subject_marking_id')
                ->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')
                ->join('exams as x', fn ($j) => $j->on('x.student_enroll_id', '=', 'm.student_enroll_id')
                    ->on('x.subject_id', '=', 'm.subject_id')->on('x.exam_type_id', '=', 's.exam_type_id'))
                ->where('s.workflow_state', 'published')
                ->where(fn ($q) => $q->whereNull('m.is_published_override')->orWhere('m.is_published_override', true))
                ->where('x.attendance', 1)->whereNotNull('x.achieve_marks')
                ->where(function ($q) use ($chunk) {
                    foreach ($chunk as $i) {
                        $q->orWhere(fn ($w) => $w->where('m.student_enroll_id', $i['enroll'])->where('m.subject_id', $i['subject'])->where('s.exam_type_id', $i['type']));
                    }
                })
                ->get(['m.student_enroll_id', 'm.subject_id', 's.exam_type_id', 's.publish_date', 's.publish_time', 'e.student_id', 'e.program_id', 'e.session_id', 'e.semester_id']);

            foreach ($rows as $r) {
                if (ResultAccessBlock::isBlocked((int) $r->student_id, (int) $r->program_id, (int) $r->session_id, (int) $r->semester_id)) {
                    continue;
                }
                $out[] = [
                    'enroll' => (int) $r->student_enroll_id, 'student' => (int) $r->student_id, 'subject' => (int) $r->subject_id,
                    'type' => (int) $r->exam_type_id, 'visible' => $this->visibleAt($r->publish_date, $r->publish_time),
                    'program' => (int) $r->program_id, 'session' => (int) $r->session_id, 'semester' => (int) $r->semester_id,
                ];
            }
        }

        return $out;
    }

    protected function visibleAt($date, $time): Carbon
    {
        if (!$date) {
            return now()->startOfMinute();
        }
        $at = Carbon::parse(substr((string) $date, 0, 10) . ' ' . ($time ? substr((string) $time, 0, 8) : '00:00:00'));

        return $at->lt(now()) ? now()->startOfMinute() : $at;
    }

    /** One notice and the bells for one exam type and publish time. @return array mail to send */
    protected function announce(array $rows): array
    {
        $type = ExamType::find($rows[0]['type']);
        $typeName = $type->title ?? __('Exam');
        $visible = $rows[0]['visible'];
        $now = $visible->lte(now());
        $when = $visible->format('d M Y') . ' ' . __('at') . ' ' . $visible->format('H:i');
        $link = route('student.exam-results.index');

        $title = __(':type results published', ['type' => $typeName]);
        $line = $now
            ? __('Your :type results are on your student portal.', ['type' => $typeName])
            : __('Your :type results will be on your student portal from :when.', ['type' => $typeName, 'when' => $when]);

        $byStudent = collect($rows)->groupBy('student');
        $subjects = Subject::whereIn('id', collect($rows)->pluck('subject')->unique())->get(['id', 'code', 'title'])->keyBy('id');
        $students = Student::whereIn('id', $byStudent->keys())->get();

        $one = fn ($key) => collect($rows)->pluck($key)->unique()->count() === 1 ? $rows[0][$key] : 0;

        $notice = new Notice();
        $notice->faculty_id = 0;
        $notice->program_id = $one('program');
        $notice->session_id = $one('session');
        $notice->semester_id = $one('semester');
        $notice->section_id = 0;
        $notice->category_id = NoticeCategory::firstOrCreate(['slug' => 'exam-results'], ['title' => 'Exam Results', 'status' => 1])->id;
        $notice->notice_no = Notice::nextNumber();
        $notice->title = $title;
        $notice->description = '<p>' . e($line) . '</p><p>' . e(__('Open Exam Results to see your marks, course by course.')) . '</p>'
            . '<p><a href="' . e($link) . '" class="btn btn-primary btn-sm"><i class="fas fa-graduation-cap"></i> ' . e(__('See my results')) . '</a></p>';
        $notice->date = $visible->toDateString();
        $notice->status = 1;
        $notice->created_by = Auth::guard('web')->id();
        $notice->save();
        $notice->students()->attach($students);

        Notification::send($students, new NoticeNotification(['id' => $notice->id, 'title' => $title, 'type' => 'exam_results']));

        try {
            app(\App\Services\WhatsApp\Planner::class)->results($rows, $typeName);
        } catch (\Throwable $e) {
            Log::warning('Results: the WhatsApp list could not be made', ['error' => $e->getMessage()]);
        }

        // one email per list of courses: students sharing it get the same one
        $mail = [];
        // keys kept: they are the students
        foreach ($byStudent->groupBy(fn ($list) => $list->pluck('subject')->sort()->implode(','), true) as $courses => $group) {
            $emails = $students->whereIn('id', $group->keys())->pluck('email')
                ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->values()->all();
            if (!$emails) {
                continue;
            }
            $list = collect(explode(',', $courses))->map(fn ($id) => $subjects[$id] ?? null)->filter()
                ->map(fn ($s) => $s->code . ' — ' . $s->title)->values()->all();
            foreach (array_chunk($emails, self::BCC_CHUNK) as $chunk) {
                $mail[] = ['bcc' => $chunk, 'type' => $typeName, 'courses' => $list, 'when' => $now ? null : $when, 'link' => $link];
            }
        }

        $this->sent[] = ['notice' => $notice->id, 'type' => $typeName, 'students' => $students->count(), 'visible' => $visible->toDateTimeString(), 'emails' => count($mail)];
        Log::info('Results announced', end($this->sent));

        return $mail;
    }

    protected function mail(array $jobs): void
    {
        if (!$jobs) {
            return;
        }
        $setting = MailSetting::where('status', '1')->first();
        if (!$setting || !$setting->sender_email) {
            Log::info('Results email not sent: no active mail setting.');

            return;
        }
        $fromName = $setting->sender_name ?: config('app.name');
        foreach ($jobs as $job) {
            try {
                Mail::to([$setting->sender_email])->bcc($job['bcc'])
                    ->send(new ResultsPublished($job['type'], $job['courses'], $job['when'], $job['link'], $setting->sender_email, $fromName));
                $this->mailed[] = count($job['bcc']);
            } catch (\Throwable $e) {
                Log::warning('Results email failed: ' . $e->getMessage(), ['bcc_count' => count($job['bcc'])]);
            }
        }
    }
}
