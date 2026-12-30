<?php

namespace App\Services\Academic;

use App\Models\Grade;
use App\Models\ResitRequest;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use Illuminate\Support\Collection;

/**
 * Where each of a student's courses stands today: passed, passed in a resit or
 * when taken again, waiting for a resit, carried over, or no result yet, with
 * every attempt behind it.
 *
 * Whether a course is still owed is decided by OutstandingCourses and only
 * there. This adds how it came to be so, and does it for a whole class at once,
 * so the performance pages, the senate's preview and standings and the
 * publishing preview all say the same about the same student.
 */
class CourseStates
{
    /** state => [what it is called, the senate's code, the senate's badge, tone here] */
    public const STATES = [
        'owed' => ['Carried over', 'CO', 'dark', 'bad'],
        'scheduled' => ['Waiting for the resit', 'RES', 'primary', 'acc'],
        'asked' => ['Resit asked for', 'PND', 'warning', 'warn'],
        'now' => ['No result yet', null, 'secondary', 'muted'],
        'resat' => ['Passed in the resit', 'VAL', 'success', 'good'],
        'retaken' => ['Passed when taken again', 'VAL', 'success', 'good'],
        'credited' => ['Credited from the previous school', 'VAL', 'success', 'good'],
        'passed' => ['Passed', 'VAL', 'success', 'good'],
    ];
    public const SENATE = ['VAL' => 'Validated', 'RES' => 'Scheduled Resit', 'PND' => 'Pending Resit Decision', 'CO' => 'Carry Over'];
    /** The states in which the course still has to be passed. */
    public const OPEN = ['owed', 'scheduled', 'asked'];
    public const WAITING = ['scheduled', 'asked'];
    public const CLEARED = ['resat', 'retaken'];

    private ?Collection $grades = null;

    public function __construct(private OutstandingCourses $outstanding, private TransferCredits $credits)
    {
    }

    /**
     * The courses of each enrolment's student on that programme.
     *
     * @param  iterable<int> $enrolIds
     * @param  bool $draft count marks not yet published as results (the preview before publishing)
     * @return array<int, Collection<int, object>> enrolment id => subject id => {subject, code, title, credit, pass_at, state, said,
     *     best, attempts: list<{enrol, label, resit, mark, passed, grade, out}>}
     */
    public function forEnrolments(iterable $enrolIds, bool $draft = false): array
    {
        $asked = StudentEnroll::whereIn('id', collect($enrolIds)->unique())->get(['id', 'student_id', 'program_id', 'matricule']);
        if ($asked->isEmpty()) {
            return [];
        }
        $programmes = $asked->pluck('program_id')->unique();
        $all = StudentEnroll::whereIn('student_id', $asked->pluck('student_id')->unique())->whereIn('program_id', $programmes)
            ->with(['semester', 'session', 'subjectMarks.subject', 'subjects'])->orderBy('id')->get()->groupBy(fn ($e) => $e->student_id . ':' . $e->program_id);
        $requests = ResitRequest::whereIn('student_enroll_id', $all->flatten(1)->pluck('id'))->with(['resitSemester', 'resitSession'])->orderBy('id')->get()->groupBy('student_enroll_id');
        $this->credits->preload($asked->pluck('student_id'));

        $out = $done = [];
        foreach ($asked as $e) {
            // One matricule is one time on the programme, as the carry-over rule reads it.
            $key = $e->student_id . ':' . $e->program_id . ':' . $e->matricule;
            $out[$e->id] = $done[$key] ??= (function () use ($e, $all, $requests, $draft) {
                $own = ($all[$e->student_id . ':' . $e->program_id] ?? collect())->when($e->matricule, fn ($c) => $c->where('matricule', $e->matricule))->values();

                return $this->courses((int) $e->student_id, (int) $e->program_id, $own, $own->flatMap(fn ($x) => $requests[$x->id] ?? [])->values(), $draft);
            })();
        }

        return $out;
    }

    /** The programme as a whole: credits passed and owed, and the GPA the transcript prints at the bottom. */
    public function forStudent(int $enrolId): array
    {
        $courses = $this->forEnrolments([$enrolId])[$enrolId] ?? collect();
        $credits = fn (array $states) => (float) $courses->whereIn('state', $states)->sum('credit');

        return [
            'courses' => $courses, 'cgpa' => $this->cgpa($enrolId),
            'passed' => $courses->whereNotIn('state', [...self::OPEN, 'now'])->count(), 'credits_passed' => $credits(['passed', 'resat', 'retaken', 'credited']),
            'owed' => $courses->where('state', 'owed')->count(), 'credits_owed' => $credits(['owed']),
            'waiting' => $courses->whereIn('state', self::WAITING)->count(), 'credits_waiting' => $credits(self::WAITING),
            'cleared' => $courses->whereIn('state', self::CLEARED)->count(), 'now' => $courses->where('state', 'now')->count(),
        ];
    }

    /**
     * The senate's letters for the courses each enrolment has a result in.
     *
     * @return array<int, array<int, array{label:string, code:string, class:string, said:string}>> enrolment id => subject id => …
     */
    public function letters(Collection $enrolments, bool $draft = false): array
    {
        $states = $this->forEnrolments($enrolments->pluck('id'), $draft);

        return $enrolments->mapWithKeys(fn ($e) => [$e->id => collect($e->subjectMarks)->filter(fn ($m) => $this->outstanding->counts($m, $draft) && isset($states[$e->id][$m->subject_id]))
            ->mapWithKeys(function ($m) use ($states, $e) {
                $c = $states[$e->id][$m->subject_id];
                [, $code, $class] = self::STATES[$c->state];

                return $code ? [$m->subject_id => ['label' => self::SENATE[$code], 'code' => $code, 'class' => $class, 'said' => trim(__(self::STATES[$c->state][0]) . '. ' . $c->said, '. ')]] : [];
            })->all()])->all();
    }

    private function courses(int $student, int $programme, Collection $enrolments, Collection $requests, bool $draft): Collection
    {
        $owed = $this->outstanding->settle($student, $programme, $enrolments, $requests, $draft);
        $credited = $this->credits->credited($student, $programme)->keyBy('subject_id');
        $validated = array_flip($this->credits->validatedSubjectIds($student, $programme));
        $marks = $enrolments->flatMap(fn ($e) => $e->subjectMarks->map(fn ($m) => [$e, $m, $m->subject]));
        $marks = $marks->concat($enrolments->flatMap(fn ($e) => $e->subjects->whereNotIn('id', $e->subjectMarks->pluck('subject_id'))->map(fn ($s) => [$e, null, $s])))->filter(fn ($x) => $x[2]);

        $rows = $marks->groupBy(fn ($x) => $x[2]->id)->map(function ($own, $subject) use ($owed, $credited, $validated, $requests, $draft) {
            $s = $own[0][2];
            $passAt = $this->outstanding->passMark($s);
            $attempts = $own->sortBy(fn ($x) => $x[0]->id)->map(function ($x) use ($passAt, $draft) {
                [$e, $m] = $x;
                $out = $m && $this->outstanding->counts($m, $draft);

                return (object) [
                    'enrol' => (int) $e->id, 'label' => self::semester($e->semester, $e->session), 'resit' => (bool) $e->semester?->is_resit,
                    'out' => $out, 'mark' => $out ? (float) $m->total_marks : null, 'passed' => $out ? round((float) $m->total_marks) >= $passAt : null,
                    'grade' => $out ? Performance::grade((float) $m->total_marks)?->title : null,
                ];
            })->values();
            $out = $attempts->where('out', true)->values();
            $open = $attempts->last()->out ? null : $attempts->last();
            [$state, $said] = $this->state($out, $open, $owed[$subject] ?? null, $requests->where('subject_id', $subject), isset($validated[$subject]));

            return (object) [
                'subject' => (int) $subject, 'code' => $s->code, 'title' => $s->title, 'credit' => (float) $s->credit_hour, 'pass_at' => $passAt,
                'state' => $state, 'said' => $said, 'best' => $out->max('mark') ?? (isset($credited[$subject]) ? (float) $credited[$subject]->marks : null), 'attempts' => $attempts,
            ];
        });
        foreach ($credited as $subject => $c) {
            if (!isset($rows[$subject]) && isset($validated[$subject]) && $c->subject) {
                $rows[$subject] = (object) ['subject' => (int) $subject, 'code' => $c->subject->code, 'title' => $c->subject->title, 'credit' => (float) $c->subject->credit_hour,
                    'pass_at' => $this->outstanding->passMark($c->subject), 'state' => 'credited', 'said' => '', 'best' => (float) $c->marks, 'attempts' => collect()];
            }
        }
        $order = array_flip(array_keys(self::STATES));

        return $rows->sortBy(fn ($c) => sprintf('%02d|%s', $order[$c->state], $c->code));
    }

    /** @return array{0:string, 1:string} the state, and how it came to be so */
    private function state(Collection $out, ?object $open, ?array $owed, Collection $requests, bool $credited): array
    {
        $request = $requests->last();
        if ($owed) {
            if ($owed['awaiting_resit']) {
                $r = $owed['resit_request'];
                if ($r->workflow_state === ResitRequest::STATE_SCHEDULED) {
                    return ['scheduled', $r->resitSemester ? self::semester($r->resitSemester, $r->resitSession) : ''];
                }

                return ['asked', match ($r->workflow_state) {
                    ResitRequest::STATE_AWAITING_PAYMENT => __('The resit fee is not paid yet'),
                    ResitRequest::STATE_FINANCE_REVIEW => __('The payment is being checked'),
                    ResitRequest::STATE_APPROVED => __('Approved, not yet in a resit semester'),
                    default => __('Not looked at yet'),
                }];
            }
            $said = [];
            if ($open) {
                $said[] = __('Being taken again now');
            }
            if ($out->count() > 1) {
                $said[] = $out->last()->resit ? __('Failed again in the resit') : __('Failed :n times', ['n' => $out->count()]);
            } elseif (!$open) {
                $said[] = match ($request?->workflow_state) {
                    ResitRequest::STATE_DECLINED => __('The student did not want the resit'),
                    ResitRequest::STATE_CANCELLED => __('The resit was cancelled'),
                    ResitRequest::STATE_REJECTED => __('The resit was refused'),
                    default => __('No resit asked for'),
                };
            }

            return ['owed', implode('. ', $said)];
        }
        $pass = $out->firstWhere('passed', true);
        if ($pass) {
            $first = $out->first();

            return $pass === $first ? ['passed', ''] : [$pass->resit ? 'resat' : 'retaken', __(':mark% at first, then :now%', ['mark' => (int) round($first->mark), 'now' => (int) round($pass->mark)])];
        }

        return $credited ? ['credited', ''] : ['now', ''];
    }

    /** "FIRST SEMESTER - Year 1 2025/2026" as people say it: "First semester, year 1, 2025/2026" */
    public static function semester(?object $semester, ?object $session): string
    {
        if (!$semester) {
            return (string) $session?->title;
        }
        $period = ($semester->is_resit ? 'r' : '') . $semester->semester_type;

        return implode(', ', array_filter([
            isset(Performance::PERIODS[$period]) ? __(Performance::PERIODS[$period]) : $semester->title,
            !$semester->is_resit && $semester->year ? __('year :n', ['n' => $semester->year]) : null, $session?->title,
        ]));
    }

    /** The transcript's cumulative GPA: every result it prints, credits brought from another school included. */
    private function cgpa(int $enrolId): ?float
    {
        $e = StudentEnroll::with(['student.studentEnrolls.semester', 'student.studentEnrolls.subjectMarks.subject'])->find($enrolId);
        if (!$e?->student) {
            return null;
        }
        $this->credits->attachTo($e->student);
        $own = $e->student->studentEnrolls->filter(fn ($x) => (int) $x->program_id === (int) $e->program_id && $x->matricule === $e->matricule)->values();
        $this->grades ??= Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $moved = app(TranscriptResitOverride::class)->build($own, $this->grades);
        $points = $credits = 0.0;
        foreach ($own as $x) {
            foreach ($x->subjectMarks as $m) {
                if ($moved->isHidden($x->id, $m->subject_id)) {
                    continue;
                }
                $m = $moved->replacementFor($x->id, $m->subject_id) ?? $m;
                if (!$m->is_visible_to_student || !$m->subject || !($grade = Performance::grade((float) $m->total_marks))) {
                    continue;
                }
                $points += (float) $grade->point * (float) $m->subject->credit_hour;
                $credits += (float) $m->subject->credit_hour;
            }
        }

        return $credits > 0 ? round($points / $credits, 2) : null;
    }
}
