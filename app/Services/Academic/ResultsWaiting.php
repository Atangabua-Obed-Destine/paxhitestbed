<?php

namespace App\Services\Academic;

use App\Models\EnrollSubject;
use App\Models\ExamPublishingState;
use App\Models\ExamType;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;
use App\Models\Subject;
use App\Services\StaffAssignmentService;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Course results waiting for this person to check, approve or publish them.
 *
 * Read from the marks themselves (subject_marking_exam_states), by the rule the
 * Exam Publishing screen uses: a course stands at the step of its least advanced
 * student. exam_publishing_states is only a copy, refreshed when somebody opens
 * that class and section, so counting it announced results published months ago
 * and missed ones submitted today.
 */
class ResultsWaiting
{
    /** Step a course stands at => [permission that moves it on, the step after]. */
    public const STEPS = [
        ExamPublishingState::STATE_SUBMITTED => ['exam-publishing-check', ExamPublishingState::STATE_CHECKED],
        ExamPublishingState::STATE_CHECKED => ['exam-publishing-approve', ExamPublishingState::STATE_APPROVED],
        ExamPublishingState::STATE_APPROVED => ['exam-publishing-publish', ExamPublishingState::STATE_PUBLISHED],
    ];

    protected const ORDER = "CASE COALESCE(x.workflow_state, 'draft') WHEN 'submitted' THEN 1 WHEN 'checked' THEN 2 WHEN 'approved' THEN 3 WHEN 'published' THEN 4 ELSE 0 END";

    public static function label(string $step): string
    {
        return [
            ExamPublishingState::STATE_SUBMITTED => __('submitted, waiting to be checked'),
            ExamPublishingState::STATE_CHECKED => __('checked, waiting to be approved'),
            ExamPublishingState::STATE_APPROVED => __('approved, waiting to be published'),
        ][$step];
    }

    /**
     * One row per programme, semester and exam type at one step, newest year first:
     * {step, next, program, session, semester, type, courses (codes), unfilled (students without a mark), url}.
     */
    public function forUser(User $user): Collection
    {
        $steps = array_keys(array_filter(self::STEPS, fn ($s) => $user->can($s[0])));
        if (!$steps || !$user->can('exam-publishing-view')) {
            return collect();
        }

        $found = $this->marks()->join('subject_marking_exam_states as x', 'x.subject_marking_id', '=', 'm.id')
            ->whereIn('x.workflow_state', $steps)
            ->distinct()->get(['e.program_id', 'e.session_id', 'e.semester_id', 'm.subject_id', 'x.exam_type_id']);
        if ($found->isEmpty()) {
            return collect();
        }

        $types = ExamType::where('status', '1')->whereIn('id', $found->pluck('exam_type_id')->unique())->get()->keyBy('id');
        $programs = StaffAssignmentService::filterPrograms(Program::where('status', '1'), $user->id)
            ->whereIn('id', $found->pluck('program_id')->unique())
            ->whereHas('faculty', fn ($q) => $q->where('status', '1'))->get()->keyBy('id');
        $sessions = Session::whereIn('id', $found->pluck('session_id')->unique())->get()->keyBy('id');
        $semesters = Semester::whereIn('id', $found->pluck('semester_id')->unique())->get()->keyBy('id');

        $names = array_keys(self::STEPS);
        $rows = collect();

        foreach ($found->groupBy(fn ($r) => $r->program_id . '|' . $r->session_id . '|' . $r->semester_id . '|' . $r->exam_type_id) as $class) {
            $c = $class->first();
            $program = $programs[$c->program_id] ?? null;
            $type = $types[$c->exam_type_id] ?? null;
            if (!$program || !$type || !isset($sessions[$c->session_id], $semesters[$c->semester_id])) {
                continue;
            }

            // the step of the least advanced student; one without a state counts as a draft
            $standing = $this->marks()->leftJoin('subject_marking_exam_states as x', fn ($j) => $j->on('x.subject_marking_id', '=', 'm.id')->where('x.exam_type_id', $type->id))
                ->where('e.program_id', $c->program_id)->where('e.session_id', $c->session_id)->where('e.semester_id', $c->semester_id)
                ->whereIn('m.subject_id', $class->pluck('subject_id'))
                ->groupBy('m.subject_id')->selectRaw('m.subject_id, MIN(' . self::ORDER . ') as step')->pluck('step', 'subject_id');

            // only courses the screen lists, so the count is what the person finds there
            $listed = $this->coursesListed((int) $c->program_id, (int) $c->semester_id, null, $user->id)->whereIn('id', $standing->keys());

            foreach ($listed->groupBy(fn ($s) => $names[(int) $standing[$s->id] - 1] ?? '') as $step => $courses) {
                if (!in_array($step, $steps, true)) {
                    continue;
                }
                $rows->push((object) [
                    'step' => $step,
                    'next' => self::STEPS[$step][1],
                    'program' => $program,
                    'session' => $sessions[$c->session_id],
                    'semester' => $semesters[$c->semester_id],
                    'type' => $type,
                    'courses' => $courses->pluck('code')->sort()->values(),
                    'subject_ids' => $courses->pluck('id')->all(),
                    'unfilled' => collect(),
                    'url' => route('admin.exam-publishing.index', [
                        'faculty' => $program->faculty_id, 'program' => $program->id, 'session' => $c->session_id,
                        'semester' => $c->semester_id, 'section' => 0, 'type' => $type->id, 'step' => $step,
                    ]),
                ]);
            }
        }

        foreach ($rows->groupBy(fn ($r) => $r->type->id) as $same) {
            $none = app(UnfilledMarks::class)->in($same->flatMap(fn ($r) => array_map(fn ($id) => ['program' => $r->program->id, 'session' => $r->session->id, 'semester' => $r->semester->id, 'subject' => $id], $r->subject_ids)), $same->first()->type)
                ->groupBy(fn ($u) => $u->program . '|' . $u->session . '|' . $u->semester);
            foreach ($same as $r) {
                $r->unfilled = $none->get($r->program->id . '|' . $r->session->id . '|' . $r->semester->id, collect())->whereIn('subject', $r->subject_ids)->values();
            }
        }

        return $rows->sortBy([
            fn ($a, $b) => $b->session->id <=> $a->session->id,
            fn ($a, $b) => strcmp($a->program->title, $b->program->title),
            fn ($a, $b) => $a->semester->id <=> $b->semester->id,
            fn ($a, $b) => $a->type->is_final <=> $b->type->is_final,
        ])->values();
    }

    /**
     * Courses of the current year whose marks are all in from the lecturer and
     * still to be submitted in Exam Publishing. Nobody was told of these: the
     * lecturer had finished, and the office did not know.
     * {program, semester, type, courses (codes), url}
     */
    public function toSubmit(User $user): Collection
    {
        if (!$user->can('exam-publishing-submit') || !$user->can('exam-publishing-view') || !($session = Session::where('current', '1')->first())) {
            return collect();
        }
        $ready = $this->marks()->join('exams as p', fn ($j) => $j->on('p.student_enroll_id', '=', 'e.id')->on('p.subject_id', '=', 'm.subject_id'))
            ->leftJoin('subject_marking_exam_states as x', fn ($j) => $j->on('x.subject_marking_id', '=', 'm.id')->on('x.exam_type_id', '=', 'p.exam_type_id'))
            ->where('e.session_id', $session->id)->where('e.status', 1)->where('m.workflow_state', '!=', 'published')
            ->groupBy('e.program_id', 'e.semester_id', 'p.exam_type_id', 'm.subject_id')
            ->havingRaw('MIN(' . self::ORDER . ') = 0 AND SUM(p.achieve_marks IS NOT NULL) > 0 AND SUM(p.attendance = 1 AND (p.achieve_marks IS NULL OR p.marks_locked = 0)) = 0')
            ->get(['e.program_id', 'e.semester_id', 'p.exam_type_id', 'm.subject_id']);
        if ($ready->isEmpty()) {
            return collect();
        }
        $types = ExamType::where('status', '1')->whereIn('id', $ready->pluck('exam_type_id')->unique())->get()->keyBy('id');
        $programs = StaffAssignmentService::filterPrograms(Program::where('status', '1'), $user->id)->whereIn('id', $ready->pluck('program_id')->unique())->get()->keyBy('id');
        $semesters = Semester::whereIn('id', $ready->pluck('semester_id')->unique())->get()->keyBy('id');

        return $ready->groupBy(fn ($r) => $r->program_id . '|' . $r->semester_id . '|' . $r->exam_type_id)->map(function ($class) use ($types, $programs, $semesters, $session, $user) {
            $c = $class->first();
            if (!isset($types[$c->exam_type_id], $programs[$c->program_id], $semesters[$c->semester_id])) {
                return null;
            }
            $courses = $this->coursesListed((int) $c->program_id, (int) $c->semester_id, null, $user->id)->whereIn('id', $class->pluck('subject_id'));

            return $courses->isEmpty() ? null : (object) [
                'program' => $programs[$c->program_id], 'semester' => $semesters[$c->semester_id], 'type' => $types[$c->exam_type_id], 'courses' => $courses->pluck('code')->sort()->values(),
                'url' => route('admin.exam-publishing.index', [
                    'faculty' => $programs[$c->program_id]->faculty_id, 'program' => $c->program_id, 'session' => $session->id, 'semester' => $c->semester_id, 'section' => 0, 'type' => $c->exam_type_id,
                ]),
            ];
        })->filter()->values();
    }

    /** The courses the Exam Publishing screen lists for a class: those offered to it, else the programme's. */
    public function coursesListed(int $programId, int $semesterId, ?int $sectionId = null, ?int $userId = null): Collection
    {
        $subjects = EnrollSubject::where('program_id', $programId)->where('semester_id', $semesterId)->where('status', 1)
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->with('subjects')->get()
            ->flatMap->subjects->where('status', '1')->unique('id');

        if ($subjects->isEmpty()) {
            $subjects = StaffAssignmentService::filterCourses(
                Subject::where('status', '1')->whereHas('programs', fn ($q) => $q->where('program_id', $programId)),
                $userId
            )->get();
        }

        return $subjects->sortBy('code')->values();
    }

    /**
     * Has a CA of this course been published to this class? The final exam waits for it.
     * Asked of the marks as well as the copy: a CA published by section, or from Course
     * Totals, left no copy for "all sections" and the final was refused for no reason.
     */
    public function caPublished(int $programId, int $sessionId, int $semesterId, ?int $sectionId, int $subjectId): bool
    {
        $copied = ExamPublishingState::where('program_id', $programId)->where('session_id', $sessionId)
            ->where('semester_id', $semesterId)->where('section_id', $sectionId)->where('subject_id', $subjectId)
            ->whereHas('examType', fn ($q) => $q->where('is_final', false))
            ->where('workflow_state', ExamPublishingState::STATE_PUBLISHED)->exists();
        if ($copied) {
            return true;
        }

        foreach (ExamType::where('status', '1')->where('is_final', false)->pluck('id') as $typeId) {
            $step = $this->marks()->leftJoin('subject_marking_exam_states as x', fn ($j) => $j->on('x.subject_marking_id', '=', 'm.id')->where('x.exam_type_id', $typeId))
                ->where('e.program_id', $programId)->where('e.session_id', $sessionId)->where('e.semester_id', $semesterId)
                ->when($sectionId, fn ($q) => $q->where('e.section_id', $sectionId))
                ->where('m.subject_id', $subjectId)->selectRaw('MIN(' . self::ORDER . ') as step')->value('step');
            if ((int) $step === 4) {
                return true;
            }
        }

        return false;
    }

    protected function marks()
    {
        return DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id');
    }
}
