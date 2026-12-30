<?php

namespace App\Services\Academic;

use App\Models\Exam;
use App\Models\ExamPublishingState;
use App\Models\ExamPublishingWorkflowLog;
use App\Models\MarksDeadlineExtension;
use App\Models\PerformanceFollowUp;
use App\Models\StaffDuty;
use App\Models\SubjectMarking;
use App\Models\SubjectMarkingExamState;
use App\Models\SubjectMarkingWorkflowLog;
use App\Services\Mailbox\Mailbox;
use App\Services\Mailbox\Members;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sends the marks of a course, or of some of its students, back to whoever
 * types them, with the reason.
 *
 * The marks stay as they are and can be typed again; they go back to the first
 * step, so they are submitted, checked and approved anew; and if the marks
 * deadline has passed, the person gets until the date given. A published mark
 * is never touched: its result has to be withdrawn first.
 */
class MarksReturn
{
    /** Whoever can refuse a sheet at the check or the approval can send it back. */
    public const MAY = ['exam-publishing-check', 'exam-publishing-approve'];

    public function __construct(private MarksDeadlines $deadlines, private Mailbox $mailbox)
    {
    }

    /**
     * What can go back, for each part: {part, label, rows, people, closed}.
     * closed: the deadline is over for somebody it goes to, so a new date is needed.
     */
    public function open(Performance $of, string $course): Collection
    {
        $types = DB::table('exam_types')->pluck('is_final', 'id');

        return collect(['ca' => 0, 'final' => 1])->map(function ($final, $part) use ($of, $course, $types) {
            $step = $part . '_step';
            $rows = $of->everyRow()->filter(fn ($r) => $r->course === $course && !$r->old && $r->$step < 4 && $r->$part->mark !== null)->values();
            if ($rows->isEmpty()) {
                return null;
            }
            $people = $this->people($rows);
            $type = $types->filter(fn ($is) => (int) $is === $final)->keys()->first(fn ($id) => $rows->contains(fn ($r) => isset($r->exams[$id])));
            $deadline = $of->isResit() || $of->period === 'y' ? null : $this->deadlines->for((int) $of->session->id, (int) $of->period, (int) $type);

            return [
                'part' => $part, 'label' => __(Performance::STAGES[$part]), 'rows' => $rows, 'people' => $people,
                'closed' => $deadline !== null && $people->contains(fn ($u) => $this->deadlines->closedFor($deadline, $u, $rows[0]->subject)),
            ];
        })->filter();
    }

    /** The lecturers of these students, and the records office where it types this course's marks. */
    private function people(Collection $rows): Collection
    {
        $office = StaffDuty::where('duty', StaffDuties::MARKS)->distinct()->pluck('user_id')
            ->filter(fn ($id) => $rows->contains(fn ($r) => StaffDuties::covers((int) $id, StaffDuties::MARKS, $r->subject, $r->programme)));
        $locked = StaffDuties::marksLockedBy($rows[0]->subject, $rows[0]->programme) !== null;

        // when only the office types them, it comes first
        return User::whereIn('id', $rows->pluck('teachers')->flatten()->merge($office)->unique())->where('status', '1')->get()
            ->sortBy(fn ($u) => ($office->contains($u->id) === $locked ? '0' : '1') . $u->name)->values();
    }

    /**
     * @param  int[]|null  $enrols  only these students; null = all
     * @param  int[]  $to  who is told and has to do it
     * @return array{marks:int, message:?string}
     */
    public function send(Performance $of, string $course, string $part, ?array $enrols, array $to, string $reason, ?Carbon $until, User $by): array
    {
        $open = $this->open($of, $course)[$part] ?? null;
        $rows = $open ? $open['rows']->when($enrols !== null, fn ($c) => $c->whereIn('enrol', $enrols))->values() : collect();
        if ($rows->isEmpty()) {
            throw new \InvalidArgumentException(__('There are no marks here that can be sent back. A published result has to be withdrawn first.'));
        }
        $people = $open['people']->whereIn('id', $to)->values();
        if ($people->isEmpty()) {
            throw new \InvalidArgumentException(__('Choose who has to put the marks right.'));
        }
        if ($open['closed'] && !$until) {
            throw new \InvalidArgumentException(__('The marks deadline has passed: give a date until which the marks can be typed again.'));
        }
        $final = $part === 'final';
        $types = DB::table('exam_types')->where('is_final', $final ? 1 : 0)->pluck('id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($of, $rows, $types, $people, $reason, $until, $by, $part, $open) {
            foreach (Exam::whereIn('id', $rows->flatMap(fn ($r) => array_intersect_key($r->exams, array_flip($types)))->values())->get() as $exam) {
                if ((int) $exam->marks_locked === 1) {
                    $exam->marks_locked = 0;
                    $exam->save();
                }
            }

            $note = mb_substr(__('Sent back: :reason', ['reason' => $reason]), 0, 500);
            $states = SubjectMarkingExamState::whereIn('subject_marking_id', $rows->pluck('marking')->filter())->whereIn('exam_type_id', $types)->get();
            foreach ($states as $state) {
                if (in_array($state->workflow_state, [SubjectMarking::STATE_DRAFT, SubjectMarking::STATE_PUBLISHED], true)) {
                    continue;
                }
                $from = $state->workflow_state;
                $state->update(['workflow_state' => SubjectMarking::STATE_DRAFT, 'state_changed_at' => now(), 'state_changed_by' => $by->id]);
                SubjectMarkingWorkflowLog::create([
                    'subject_marking_id' => $state->subject_marking_id, 'subject_marking_exam_state_id' => $state->id, 'exam_type_id' => $state->exam_type_id,
                    'from_state' => $from, 'to_state' => SubjectMarking::STATE_DRAFT, 'changed_by' => $by->id, 'notes' => $note, 'changed_at' => now(),
                ]);
            }
            // the whole result stands at its least advanced part
            foreach (SubjectMarking::whereIn('id', $rows->pluck('marking')->filter())->whereNotIn('workflow_state', [SubjectMarking::STATE_DRAFT, SubjectMarking::STATE_PUBLISHED])->get() as $marking) {
                $marking->update(['workflow_state' => SubjectMarking::STATE_DRAFT, 'state_changed_at' => now(), 'state_changed_by' => $by->id]);
            }
            foreach ($rows->unique(fn ($r) => $r->programme . ':' . $r->semester . ':' . $r->subject) as $r) {
                $copies = ExamPublishingState::where('program_id', $r->programme)->where('session_id', $of->session->id)->where('semester_id', $r->semester)
                    ->where('subject_id', $r->subject)->whereIn('exam_type_id', $types)->whereNotIn('workflow_state', [ExamPublishingState::STATE_DRAFT, ExamPublishingState::STATE_PUBLISHED])->get();
                foreach ($copies as $copy) {
                    ExamPublishingWorkflowLog::create([
                        'exam_publishing_state_id' => $copy->id, 'from_state' => $copy->workflow_state, 'to_state' => ExamPublishingState::STATE_DRAFT,
                        'action' => 'returned', 'changed_by' => $by->id, 'notes' => $note, 'changed_at' => now(),
                    ]);
                    $copy->update(['workflow_state' => ExamPublishingState::STATE_DRAFT, 'state_changed_at' => now(), 'state_changed_by' => $by->id, 'review_notes' => $note]);
                }
            }

            if ($until && $open['closed']) {
                foreach ($types as $type) {
                    $deadline = $this->deadlines->for((int) $of->session->id, (int) $of->period, $type);
                    foreach ($deadline ? $people : [] as $u) {
                        if ($until->gt($deadline->closes_at) && $this->deadlines->closedFor($deadline, $u, $rows[0]->subject)) {
                            MarksDeadlineExtension::updateOrCreate(
                                ['marks_deadline_id' => $deadline->id, 'user_id' => $u->id, 'subject_id' => $rows[0]->subject],
                                ['closes_at' => $until, 'reason' => mb_substr($note, 0, 191), 'granted_by' => $by->id]
                            );
                        }
                    }
                }
            }

            foreach ($people as $u) {
                PerformanceFollowUp::updateOrCreate([
                    'about' => 'course', 'action' => PerformanceFollowUp::RETURNED, 'status' => PerformanceFollowUp::OPEN, 'assigned_to' => $u->id,
                    'subject_id' => $rows[0]->subject, 'session_id' => $of->session->id, 'period' => $of->period, 'stage' => $part,
                ], ['reason' => $reason, 'due_on' => $until ?? today()->addWeek(), 'created_by' => $by->id]);
            }
        });

        return ['marks' => $rows->count(), 'message' => $this->tell($of, $rows, $people, $part, $enrols !== null, $reason, $until, $by)];
    }

    /** The lecturer is told in the mailbox. Returns why not, when it could not be sent. */
    private function tell(Performance $of, Collection $rows, Collection $people, string $part, bool $some, string $reason, ?Carbon $until, User $by): ?string
    {
        $r = $rows[0];
        $to = $people->reject(fn ($u) => (int) $u->id === (int) $by->id)->map(fn ($u) => [Members::STAFF, (int) $u->id])->values()->all();
        if (!$to) {
            return null;
        }
        $body = __('The :part marks of :course have been sent back to you.', ['part' => __(Performance::STAGES[$part]), 'course' => $r->course_codes . ' ' . $r->course_title]) . "\n\n"
            . __('Reason: :reason', ['reason' => $reason]) . "\n\n"
            . ($some ? __('Students: :names', ['names' => $rows->pluck('name')->implode(', ')]) . "\n\n" : '')
            . __('The boxes are open again. Put right what is needed, then press Submit, even if nothing had to change.')
            . ($until ? ' ' . __('You have until :when.', ['when' => $until->format('d M Y H:i')]) : '') . "\n\n" . self::sheet($of, $r, $part);
        try {
            $this->mailbox->start([Members::STAFF, (int) $by->id], $to, __('Marks sent back: :course', ['course' => $r->course_codes]), $body);

            return null;
        } catch (\Throwable $e) {
            report($e);

            return __('The marks were sent back, but the message could not be sent. Tell the lecturer yourself.');
        }
    }

    /** The marks sheet of this course, with every programme that takes it. */
    public static function sheet(Performance $of, object $r, string $part): string
    {
        $shared = $of->everyRow()->where('course', $r->course)->unique('programme')->count() > 1;
        $type = DB::table('exam_types')->where('is_final', $part === 'final' ? 1 : 0)->whereIn('id', array_keys($r->exams) ?: [0])->value('id')
            ?? DB::table('exam_types')->where('status', '1')->where('is_final', $part === 'final' ? 1 : 0)->value('id');

        return route('admin.exam-marking.index', array_filter([
            'faculty' => $r->faculty, 'program' => $r->programme, 'session' => $of->session->id, 'semester' => $of->isResit() ? $r->semester : 0,
            'section' => 0, 'subject' => $r->subject, 'type' => $type, 'cross_program' => $shared ? 1 : null,
        ], fn ($v) => $v !== null));
    }

    /** The marks sheet somebody has to open for marks sent back to them. */
    public static function sheetFor(PerformanceFollowUp $f, User $user): ?string
    {
        $of = new Performance(['year' => $f->session_id, 'period' => $f->period, 'stage' => $f->stage], $user);
        $r = $of->everyRow()->first(fn ($r) => $r->course === CourseGroups::key((int) $f->subject_id));

        return $r ? self::sheet($of, $r, $f->stage) : null;
    }

    /**
     * Marks have just been submitted: what had been sent back for these courses
     * is closed once no mark given is still open. Never stops the save.
     *
     * @param  int[]  $examIds
     */
    public static function submitted(array $examIds, int $userId): void
    {
        try {
            $sent = PerformanceFollowUp::where('action', PerformanceFollowUp::RETURNED)->where('status', PerformanceFollowUp::OPEN)->get();
            if ($sent->isEmpty()) {
                return;
            }
            $now = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('exam_types as t', 't.id', '=', 'x.exam_type_id')
                ->whereIn('x.id', $examIds)->distinct()->get(['x.subject_id', 'e.session_id', 't.is_final']);
            foreach ($sent as $f) {
                $final = $f->stage === 'final' ? 1 : 0;
                if (!$now->contains(fn ($r) => (int) $r->session_id === (int) $f->session_id && (int) $r->is_final === $final && CourseGroups::same((int) $r->subject_id, (int) $f->subject_id))) {
                    continue;
                }
                $still = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('semesters as m', 'm.id', '=', 'e.semester_id')->join('exam_types as t', 't.id', '=', 'x.exam_type_id')
                    ->whereIn('x.subject_id', CourseGroups::memberIds((int) $f->subject_id))->where('e.session_id', $f->session_id)->whereIn('e.status', [1, 2])->where('t.is_final', $final)
                    ->where('m.is_resit', str_starts_with($f->period, 'r') ? 1 : 0)->when($f->period !== 'y', fn ($q) => $q->where('m.semester_type', (int) substr($f->period, -1)))
                    ->whereNotNull('x.achieve_marks')->where('x.marks_locked', 0)->exists();
                if (!$still) {
                    $f->update(['status' => PerformanceFollowUp::DONE, 'outcome' => __('Marks submitted again.'), 'closed_by' => $userId, 'closed_at' => now()]);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
