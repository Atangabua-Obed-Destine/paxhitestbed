<?php

namespace App\Services\Academic;

use App\Services\ResultContributionService;

use App\Models\ExamType;
use App\Models\MarksDeadline;
use App\Models\SubjectMarking;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which courses have their marks in, per lecturer.
 *
 * A course is in when every student registered for it has a submitted mark. A
 * draft is not a submitted mark. For a final exam, a student recorded absent
 * has no mark to give and is left out.
 *
 * Who owes the marks comes from the timetable of that session and semester
 * type, and from the lecturers assigned to a course without a class hour. When several lecturers share a course, each owes the marks of the
 * classes they teach; a student in none of those classes (repeating the course
 * from another year, say) is counted for each of them. Courses of one course
 * group are one course with one sheet.
 */
class MarksProgress
{
    public const DONE = 'done';
    public const PART = 'part';
    public const DRAFT = 'draft';
    public const NONE = 'none';

    /**
     * One row per course and lecturer (lecturer 0: the course has none).
     *
     * @return Collection<int, array{key:string, subject_id:int, subject_ids:int[], codes:string, title:string, teacher_id:int,
     *     total:int, in:int, draft:int, left:int, state:string, configured:bool, url:?string,
     *     assigned:bool, classes:array}>  assigned: its lecturers have no class hour; classes: see classes(), only when
     *     the course has no lecturer or only assigned ones
     */
    public function courses(int $sessionId, int $semesterType, ExamType $type, ?int $teacherId = null): Collection
    {
        $routines = DB::table('class_routines as c')->join('semesters as m', 'm.id', '=', 'c.semester_id')
            ->where('c.session_id', $sessionId)->where('c.status', 1)
            ->where('m.semester_type', $semesterType)->where('m.is_resit', 0)
            ->selectRaw('distinct c.subject_id, c.teacher_id, c.program_id, c.semester_id, c.section_id, c.day is null as assigned')->get();

        CourseGroups::load($routines->pluck('subject_id')->all());
        $mine = null;
        if ($teacherId) {
            // only this lecturer's courses, but with everyone who shares them
            $mine = $routines->where('teacher_id', $teacherId)->map(fn ($r) => CourseGroups::key((int) $r->subject_id))->unique()->values();
            if ($mine->isEmpty()) {
                return collect();
            }
            $routines = $routines->filter(fn ($r) => $mine->contains(CourseGroups::key((int) $r->subject_id)))->values();
        }

        $registrations = $this->registrations($sessionId, $semesterType, $type, $mine ? $this->members($routines) : null);
        CourseGroups::load($registrations->pluck('subject_id')->all());

        $taught = $routines->groupBy(fn ($r) => CourseGroups::key((int) $r->subject_id));
        $byCourse = $registrations->groupBy(fn ($r) => CourseGroups::key((int) $r->subject_id));

        $subjectIds = $registrations->pluck('subject_id')->merge($routines->pluck('subject_id'))->unique()->values()->all();
        $subjects = DB::table('subjects')->whereIn('id', $subjectIds)->get(['id', 'code', 'title', 'no_class_hour'])->keyBy('id');
        $weights = $this->weights($subjectIds, (int) $type->id, $sessionId, $registrations);
        $programs = DB::table('programs')->pluck('faculty_id', 'id');
        $sharing = DB::table('program_subject')->whereIn('subject_id', $subjectIds)->get(['subject_id', 'program_id'])->groupBy('subject_id');

        $out = collect();
        foreach ($byCourse as $key => $students) {
            $classes = $taught->get($key, collect());
            $teachers = $classes->pluck('teacher_id')->map(fn ($id) => (int) $id)->filter()->unique()->values();

            // A course this exam type carries no marks for owes nothing.
            $students = $students->filter(fn ($s) => $weights[(int) $s->subject_id . ':' . (int) $s->program_id]['counts'])->values();
            if ($students->isEmpty()) {
                continue;
            }

            // no lecturer, or only ones without a class hour: the office names them here
            $assigned = $classes->isNotEmpty() && $classes->every(fn ($c) => (bool) $c->assigned);
            $seats = $classes->isEmpty() || $assigned ? $this->classes($students, $classes) : [];

            $ids = $students->pluck('subject_id')->merge($classes->pluck('subject_id'))->map(fn ($id) => (int) $id)->unique()->values();
            $named = $ids->map(fn ($id) => $subjects->get($id))->filter()->sortBy('code')->values();

            foreach ($teachers->isEmpty() ? [0] : $teachers->all() as $teacher) {
                if ($teacherId && $teacher !== $teacherId) {
                    continue;
                }
                $own = $teachers->count() > 1 ? $this->ownStudents($students, $classes, $teacher) : $students;
                if ($own->isEmpty()) {
                    continue;
                }
                $class = $classes->firstWhere('teacher_id', $teacher) ?? $classes->first();
                $total = $own->count();
                $in = $own->whereNotNull('mark')->count();
                $draft = $own->filter(fn ($s) => $s->mark === null && $s->draft !== null)->count();
                $subjectId = (int) ($class->subject_id ?? $ids->first());
                $programId = (int) ($class->program_id ?? $own->first()->program_id);
                $shared = $ids->flatMap(fn ($id) => $sharing->get($id, collect())->pluck('program_id'))->unique()->count() > 1;

                $out->push([
                    'key' => $key, 'subject_id' => $subjectId, 'subject_ids' => $ids->all(),
                    'codes' => $named->pluck('code')->unique()->implode(', '),
                    'title' => (string) optional($subjects->get($subjectId) ?? $named->first())->title,
                    'teacher_id' => $teacher,
                    'total' => $total, 'in' => $in, 'draft' => $draft, 'left' => $total - $in,
                    'state' => $in >= $total ? self::DONE : ($in > 0 ? self::PART : ($draft > 0 ? self::DRAFT : self::NONE)),
                    'assigned' => $assigned, 'classes' => $seats,
                    // marked on the course: an internship or placement, named here rather than on the timetable
                    'no_hour' => $named->contains(fn ($s) => (bool) $s->no_class_hour),
                    // each student under their own programme's rule for the year
                    'configured' => $own->every(fn ($s) => $weights[(int) $s->subject_id . ':' . (int) $s->program_id]['configured'] ?? false),
                    // the whole course on one sheet: every year and, when several programmes take it, all of them
                    'url' => $class ? route('admin.exam-marking.index', array_filter([
                        'faculty' => $programs[$programId] ?? 0, 'program' => $programId, 'session' => $sessionId, 'semester' => 0,
                        'section' => 0, 'subject' => $subjectId, 'type' => $type->id, 'cross_program' => $shared ? 1 : null,
                    ], fn ($v) => $v !== null)) : null,
                ]);
            }
        }

        return $out->sortBy('codes')->values();
    }

    /** {courses, done, students, in} of one deadline, a shared course counted once. */
    public function summary(Collection $courses): array
    {
        $byCourse = $courses->groupBy('key');

        return [
            'courses' => $byCourse->count(),
            'done' => $byCourse->filter(fn ($rows) => $rows->every(fn ($r) => $r['state'] === self::DONE))->count(),
            'unassigned' => $courses->where('teacher_id', 0)->where('state', '!=', self::DONE)->count(),
            'lecturers' => $courses->where('teacher_id', '>', 0)->pluck('teacher_id')->unique()->count(),
            'waiting' => $courses->where('teacher_id', '>', 0)->where('state', '!=', self::DONE)->pluck('teacher_id')->unique()->count(),
        ];
    }

    /**
     * What one lecturer still owes against the deadlines of a session.
     *
     * @return array<int, array{deadline: MarksDeadline, closes: \Carbon\Carbon, closed: bool, left: Collection, total: int}>
     */
    public function owedBy(User $user, int $sessionId): array
    {
        $rules = app(MarksDeadlines::class);
        $out = [];
        foreach (MarksDeadline::with('examType')->where('session_id', $sessionId)->orderBy('closes_at')->get() as $deadline) {
            if (!$deadline->examType) {
                continue;
            }
            $courses = $this->courses($sessionId, (int) $deadline->semester_type, $deadline->examType, (int) $user->id);
            $left = $courses->where('state', '!=', self::DONE)->map(function ($c) use ($rules, $deadline, $user) {
                $extension = $rules->extensionFor($deadline, (int) $user->id, $c['subject_id']);

                return $c + [
                    'closes' => $extension ? $extension->closes_at : $deadline->closes_at,
                    'closed' => $rules->closedFor($deadline, $user, $c['subject_id']),
                ];
            })->values();
            if ($left->isNotEmpty()) {
                $out[] = ['deadline' => $deadline, 'left' => $left, 'total' => $courses->count()];
            }
        }

        return $out;
    }

    /** Students registered for each course, with their mark and draft of one exam type. */
    protected function registrations(int $sessionId, int $semesterType, ExamType $type, ?array $subjectIds): Collection
    {
        return DB::table('student_enroll_subject as r')
            ->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')
            ->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->leftJoin('exams as x', fn ($j) => $j->on('x.student_enroll_id', '=', 'e.id')->on('x.subject_id', '=', 'r.subject_id')
                ->where('x.exam_type_id', $type->id))
            ->leftJoin('exam_mark_drafts as d', fn ($j) => $j->on('d.exam_id', '=', 'x.id')->whereNotNull('d.mark'))
            ->where('e.session_id', $sessionId)->whereIn('e.status', [1, 2])->where('s.status', 1)
            ->where('m.semester_type', $semesterType)->where('m.is_resit', 0)
            // a result copied in from the school's old records has nothing to mark
            ->whereNotExists(fn ($q) => $q->from('subject_markings as k')->whereColumn('k.student_enroll_id', 'e.id')
                ->whereColumn('k.subject_id', 'r.subject_id')->where('k.source', SubjectMarking::SOURCE_MIGRATED))
            ->when($type->is_final, fn ($q) => $q->where(fn ($w) => $w->whereNull('x.id')->orWhereNull('x.attendance')->orWhere('x.attendance', '!=', 2)))
            ->when($subjectIds !== null, fn ($q) => $q->whereIn('r.subject_id', $subjectIds))
            ->get(['r.subject_id', 'e.id as enrol_id', 'e.program_id', 'e.semester_id', 'e.section_id', 'x.achieve_marks as mark', 'd.mark as draft'])
            ->unique(fn ($r) => $r->subject_id . ':' . $r->enrol_id)->values();
    }

    /** @return int[] every course of the groups these classes belong to */
    protected function members(Collection $routines): array
    {
        return $routines->pluck('subject_id')->unique()->flatMap(fn ($id) => CourseGroups::memberIds((int) $id))->unique()->values()->all();
    }

    /**
     * The classes the students of a course sit in, the largest semester first:
     * what the timetable needs to add it, and for whom a lecturer is assigned.
     *
     * @return array<int, array{semester_id:int, section_id:int, programs:int[], students:int,
     *     seats:array<int, array{key:string, program_id:int, subject_ids:int[], students:int, teacher_id:?int}>}>
     */
    protected function classes(Collection $students, Collection $classes): array
    {
        $seat = fn ($r) => $r->program_id . ':' . $r->semester_id . ':' . $r->section_id;
        $now = $classes->mapWithKeys(fn ($c) => [$seat($c) => (int) $c->teacher_id]);

        return $students->groupBy(fn ($s) => $s->semester_id . ':' . $s->section_id)->map(fn ($rows) => [
            'semester_id' => (int) $rows->first()->semester_id, 'section_id' => (int) $rows->first()->section_id,
            'programs' => $rows->pluck('program_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'students' => $rows->count(),
            'seats' => $rows->groupBy($seat)->map(fn ($own, $key) => [
                'key' => $key, 'program_id' => (int) $own->first()->program_id,
                // each programme takes the course under its own code
                'subject_ids' => $own->pluck('subject_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                'students' => $own->count(), 'teacher_id' => $now[$key] ?? null,
            ])->values()->all(),
        ])->sortByDesc('students')->values()->all();
    }

    /** The students of a shared course that this lecturer marks. */
    protected function ownStudents(Collection $students, Collection $classes, int $teacher): Collection
    {
        $bySection = [];
        $bySemester = [];
        foreach ($classes as $c) {
            $bySection[$c->program_id . ':' . $c->semester_id . ':' . $c->section_id][] = (int) $c->teacher_id;
            $bySemester[$c->program_id . ':' . $c->semester_id][] = (int) $c->teacher_id;
        }

        return $students->filter(function ($s) use ($bySection, $bySemester, $teacher) {
            $who = $bySection[$s->program_id . ':' . $s->semester_id . ':' . $s->section_id]
                ?? $bySemester[$s->program_id . ':' . $s->semester_id] ?? null;

            return $who === null || in_array($teacher, $who, true);
        })->values();
    }

    /**
     * Whether each course has its mark distribution set, and whether this exam
     * type counts in it. Marks cannot be saved before the distribution is set,
     * so such a course is still owed.
     *
     * @return array<int, array{configured: bool, counts: bool}>
     */
    /**
     * Per course and programme ("subject:program"), under the rule for that
     * programme in this year: whether a distribution is set, and whether this
     * exam type carries marks (a course without one owes them all).
     */
    protected function weights(array $subjectIds, int $examTypeId, int $sessionId, Collection $registrations): array
    {
        $rules = ResultContributionService::versionsMany($subjectIds);
        $out = [];
        foreach ($registrations->map(fn ($r) => [(int) $r->subject_id, (int) $r->program_id])->unique(fn ($p) => $p[0] . ':' . $p[1]) as [$id, $program]) {
            $rule = ResultContributionService::resolve($id, $program ?: null, $sessionId, $rules[$id] ?? collect());
            $out[$id . ':' . $program] = [
                'configured' => $rule !== null,
                'counts' => !$rule || $rule['exams']->isEmpty() || (float) optional($rule['exams']->get($examTypeId))->contribution > 0,
            ];
        }

        return $out;
    }
}
