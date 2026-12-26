<?php

namespace App\Services;

use App\Models\ResultContribution;
use App\Models\ExamTypeContribution;
use App\Models\ExamType;
use App\Models\SubjectMarking;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResultContributionService
{
    /** @var array<int, string>|null session id => sort key (start date) */
    protected static $order = null;

    /** @var array<int, Collection>|null subject id => its rules, while remembering() */
    protected static $kept = null;

    /**
     * Middleware for screens that show whole classes and change no rule: the
     * rules of a course are read once for the page, not once per student.
     */
    public static function remembering(): \Closure
    {
        return function ($request, $next) {
            static::$kept = [];
            try {
                return $next($request);
            } finally {
                static::$kept = null;
            }
        };
    }

    /**
     * Forget what was loaded: after a distribution is saved, or between tests.
     */
    public static function flush(): void
    {
        static::$order = null;
    }

    /**
     * Every rule of a course. A rule is one set of weights (the
     * result_contributions row and its exam_type_contributions rows) for all
     * programmes or one programme (program_id), holding from a year on
     * (from_session_id; NULL = since the start).
     *
     * @return Collection<int, array{program_id:?int, from_session_id:?int, rc:?ResultContribution, exams:Collection}>
     */
    public static function versions(int $subjectId): Collection
    {
        if (static::$kept !== null) {
            return static::$kept[$subjectId] ??= static::versionsMany([$subjectId])[$subjectId];
        }

        // read each time, as before rules had years: a save or a test sees its change at once
        return static::versionsMany([$subjectId])[$subjectId];
    }

    /**
     * The rules of many courses in two queries.
     *
     * @return array<int, Collection> subject id => its rules
     */
    public static function versionsMany(array $subjectIds): array
    {
        $subjectIds = array_values(array_unique(array_map('intval', $subjectIds)));
        $rcAll = ResultContribution::whereIn('subject_id', $subjectIds)->where('status', 1)->get()->groupBy('subject_id');
        $exAll = ExamTypeContribution::whereIn('subject_id', $subjectIds)->get()->groupBy('subject_id');
        $key = fn ($r) => ($r->program_id ?? '') . ':' . ($r->from_session_id ?? '');

        $out = [];
        foreach ($subjectIds as $subjectId) {
            $rc = $rcAll->get($subjectId, collect());
            $ex = $exAll->get($subjectId, collect());
            $out[$subjectId] = $rc->map($key)->merge($ex->map($key))->unique()->values()->map(function ($k) use ($rc, $ex, $key) {
                [$program, $from] = explode(':', $k);

                return [
                    'program_id' => $program === '' ? null : (int) $program,
                    'from_session_id' => $from === '' ? null : (int) $from,
                    'rc' => $rc->first(fn ($r) => $key($r) === $k),
                    'exams' => $ex->filter(fn ($r) => $key($r) === $k)->keyBy('exam_type_id'),
                ];
            });
        }

        return $out;
    }

    /** Sort key of a year: its start date (session ids are not in date order). */
    public static function sessionKey(?int $sessionId): string
    {
        if (static::$order === null || !isset(static::$order[(int) $sessionId])) {
            static::$order = DB::table('sessions')->get(['id', 'start_date', 'title'])
                ->mapWithKeys(fn ($s) => [(int) $s->id => ($s->start_date ?: '0000-00-00') . ' ' . $s->title])->all();
        }

        return static::$order[(int) $sessionId] ?? '';
    }

    public static function currentSessionId(): ?int
    {
        $current = DB::table('sessions')->where('current', 1)->value('id');

        return $current ? (int) $current : null;
    }

    /**
     * The rule that applies to a student of this programme in this year.
     * A rule for the programme comes before one for all programmes; among
     * those, the latest that had started by that year. A year before every
     * rule takes the earliest one (as before rules had years).
     * No programme given: the rule for all programmes. No year: this year.
     */
    public static function resolve(int $subjectId, ?int $programId = null, ?int $sessionId = null, ?Collection $versions = null): ?array
    {
        $versions ??= static::versions($subjectId);
        if ($versions->isEmpty()) {
            return null;
        }
        $target = static::sessionKey($sessionId ?? static::currentSessionId());
        $started = fn ($v) => $v['from_session_id'] === null || ($target !== '' && static::sessionKey($v['from_session_id']) <= $target);
        $latest = fn (Collection $c) => $c->sortByDesc(fn ($v) => $v['from_session_id'] === null ? '' : static::sessionKey($v['from_session_id']))->first();
        $earliest = fn (Collection $c) => $c->sortBy(fn ($v) => $v['from_session_id'] === null ? '' : static::sessionKey($v['from_session_id']))->first();

        $own = $programId ? $versions->where('program_id', $programId) : collect();
        $all = $versions->whereNull('program_id');

        return $latest($own->filter($started)) ?? $latest($all->filter($started)) ?? $earliest($own) ?? $earliest($all)
            // only rules for other programmes: with no programme given, any rule (as before)
            ?? ($programId ? null : $earliest($versions));
    }

    /**
     * Get mark contributions for a course, for a student of this programme in
     * this year (both optional: see resolve()).
     *
     * @return array{attendance:float, assignment:float, activity:float, exam_types:array, configured:bool, program_id:?int, from_session_id:?int}
     */
    public static function getSubjectContributions($subject_id, $programId = null, $sessionId = null)
    {
        $v = static::resolve((int) $subject_id, $programId ? (int) $programId : null, $sessionId ? (int) $sessionId : null);
        if (!$v) {
            return [
                'attendance' => 0,
                'assignment' => 0,
                'activity' => 0,
                'exam_types' => [],
                'configured' => false,
                'program_id' => null,
                'from_session_id' => null,
            ];
        }

        return [
            'attendance' => $v['rc'] ? $v['rc']->attendances : 0,
            'assignment' => $v['rc'] ? $v['rc']->assignments : 0,
            'activity' => $v['rc'] ? $v['rc']->activities : 0,
            'exam_types' => $v['exams']->all(),
            'configured' => true,
            'program_id' => $v['program_id'],
            'from_session_id' => $v['from_session_id'],
        ];
    }

    /** The same, for a student's enrolment: their programme and year. */
    public static function forEnrollment($enrollOrId, $subjectId): array
    {
        $enroll = is_object($enrollOrId) ? $enrollOrId : DB::table('student_enrolls')->where('id', (int) $enrollOrId)->first(['id', 'program_id', 'session_id']);

        return static::getSubjectContributions($subjectId, $enroll->program_id ?? null, $enroll->session_id ?? null);
    }

    /**
     * Weight of one exam type for a course (see resolve()).
     */
    public static function getExamTypeContribution($subject_id, $exam_type_id, $programId = null, $sessionId = null)
    {
        $c = static::getSubjectContributions($subject_id, $programId, $sessionId)['exam_types'][(int) $exam_type_id] ?? null;

        return $c ? $c->contribution : 0;
    }

    /**
     * Out of how much the CA and the final exam count under a rule: what a
     * "CA passed" (half of it) is judged against. CA = attendance, assignments,
     * activities and every non-final exam; exam = the final exam(s).
     * Null when the course has no rule.
     *
     * @return array{ca:float, exam:float}|null
     */
    public static function caAndExam(array $contributions): ?array
    {
        if (empty($contributions['configured'])) {
            return null;
        }
        static $final = null;
        $final ??= ExamType::pluck('is_final', 'id')->map(fn ($v) => (bool) $v)->all();
        $ca = (float) $contributions['attendance'] + (float) $contributions['assignment'] + (float) $contributions['activity'];
        $exam = 0.0;
        foreach ($contributions['exam_types'] as $typeId => $c) {
            if ($final[(int) $typeId] ?? false) {
                $exam += (float) $c->contribution;
            } else {
                $ca += (float) $c->contribution;
            }
        }

        return ['ca' => $ca, 'exam' => $exam];
    }

    /**
     * Whether a course has a mark distribution: for this programme and year
     * when given, otherwise any rule at all.
     */
    public static function isConfigured($subject_id, $programId = null, $sessionId = null)
    {
        return static::resolve((int) $subject_id, $programId ? (int) $programId : null, $sessionId ? (int) $sessionId : null) !== null;
    }

    /**
     * Courses with students registered this year and no mark distribution for
     * their programme. Their lecturers cannot submit marks until one is set.
     * `programs` lists the programmes still without one.
     *
     * @param  int[]|null  $programIds  only students of these programmes (null: all)
     * @return Collection<int, object{subject_id:int, code:string, title:string, students:int, programs:int[]}>
     */
    public static function missing(int $sessionId, ?array $programIds = null): Collection
    {
        $rows = DB::table('student_enroll_subject as r')
            ->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->join('subjects as c', 'c.id', '=', 'r.subject_id')
            ->where('e.session_id', $sessionId)->whereIn('e.status', [1, 2])->where('s.status', 1)->where('m.is_resit', 0)
            ->when($programIds !== null, fn ($q) => $q->whereIn('e.program_id', $programIds))
            // no rule for all programmes, and none for the student's own programme
            ->whereNotExists(fn ($q) => $q->from('result_contributions as rc')->whereColumn('rc.subject_id', 'r.subject_id')->where('rc.status', 1)
                ->where(fn ($w) => $w->whereNull('rc.program_id')->orWhereColumn('rc.program_id', 'e.program_id')))
            ->whereNotExists(fn ($q) => $q->from('exam_type_contributions as ec')->whereColumn('ec.subject_id', 'r.subject_id')
                ->where(fn ($w) => $w->whereNull('ec.program_id')->orWhereColumn('ec.program_id', 'e.program_id')))
            // a result copied in from the school's old records has nothing to mark
            ->whereNotExists(fn ($q) => $q->from('subject_markings as k')->whereColumn('k.student_enroll_id', 'e.id')
                ->whereColumn('k.subject_id', 'r.subject_id')->where('k.source', SubjectMarking::SOURCE_MIGRATED))
            ->groupBy('r.subject_id', 'c.code', 'c.title')
            ->selectRaw('r.subject_id, c.code, c.title, count(distinct e.id) as students, group_concat(distinct e.program_id) as programs')
            ->orderBy('c.code')->get();

        return $rows->map(function ($r) {
            $r->subject_id = (int) $r->subject_id;
            $r->students = (int) $r->students;
            $r->programs = array_map('intval', explode(',', (string) $r->programs));

            return $r;
        });
    }

    /**
     * The distribution most courses use, to start from when setting up new ones:
     * ['exams' => [exam_type_id => %], 'attendances' => %, 'assignments' => %, 'activities' => %], or null.
     */
    public static function mostUsed(?array $subjectIds = null, ?array $programIds = null): ?array
    {
        // the rules in force this year for these courses (all of them when null), for these programmes
        $ids = $subjectIds ?? DB::table('result_contributions')->distinct()->pluck('subject_id')->merge(DB::table('exam_type_contributions')->distinct()->pluck('subject_id'))->unique()->all();
        $rules = static::versionsMany($ids);
        $current = static::currentSessionId();
        $found = collect();
        // each course with the programmes (of those given) that take it
        $takers = $programIds ? DB::table('program_subject')->whereIn('subject_id', $ids)->whereIn('program_id', $programIds)->get()->groupBy('subject_id') : collect();
        foreach ($ids as $id) {
            foreach ($programIds ? $takers->get($id, collect())->pluck('program_id')->map(fn ($p) => (int) $p)->all() : [null] as $program) {
                $v = static::resolve((int) $id, $program, $current, $rules[(int) $id] ?? collect());
                if (!$v || !$v['rc']) {
                    continue;
                }
                $d = ['exams' => $v['exams']->mapWithKeys(fn ($c) => [(int) $c->exam_type_id => round((float) $c->contribution, 2)])->sortKeys()->all(),
                    'attendances' => round((float) $v['rc']->attendances, 2), 'assignments' => round((float) $v['rc']->assignments, 2), 'activities' => round((float) $v['rc']->activities, 2)];
                if (abs(array_sum($d['exams']) + $d['attendances'] + $d['assignments'] + $d['activities'] - 100) < 0.01) {
                    $found->push($d);
                }
            }
        }

        return $found->countBy(fn ($d) => json_encode($d))->sortDesc()->keys()->map(fn ($k) => json_decode($k, true))->first();
    }
}
