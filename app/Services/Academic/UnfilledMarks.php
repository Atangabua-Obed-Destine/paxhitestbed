<?php

namespace App\Services\Academic;

use App\Models\ExamType;
use App\Models\SubjectMarking;
use App\Services\ResultContributionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Students of a course for whom nobody typed a mark and nobody recorded an
 * absence. Published like that, the missing part counts as 0 and the student
 * fails a course that was never marked for them: so whoever submits, checks,
 * approves or publishes is shown their names first (App\Traits\AsksAboutUnfilledMarks).
 *
 * A student recorded absent is answered for and is not listed. Neither is a
 * result copied in from the school's old records, nor an exam type that carries
 * no marks in the course. For a final exam the CA is looked at too: it is the
 * final that turns the parts into a result.
 */
class UnfilledMarks
{
    /**
     * @param iterable<array{program?:?int, session:int, semester?:?int, section?:?int, subject:int, enrol?:?int}> $scopes
     * @return Collection<int, object{enrol:int, subject:int, session:int, program:int, semester:int, section:int, code:string,
     *     title:string, name:string, matricule:string, missing:array<int, object{id:int, title:string, why:string}>}>
     */
    public function in(iterable $scopes, ExamType $type): Collection
    {
        $scopes = collect($scopes)->map(fn ($s) => (object) array_map(fn ($v) => $v ? (int) $v : null, $s + ['program' => null, 'semester' => null, 'section' => null, 'enrol' => null]));

        return $scopes->groupBy('session')->flatMap(fn ($of, $session) => $this->ofSession((int) $session, $of, $type))
            ->sortBy([['code', 'asc'], ['matricule', 'asc']])->values();
    }

    /** What one was asked about: a mark filled or emptied since then asks again. */
    public static function sign(Collection $rows, string $to): string
    {
        return sha1($to . '|' . $rows->map(fn ($r) => $r->enrol . ':' . $r->subject . ':' . implode(',', array_column($r->missing, 'id')))->sort()->implode('|'));
    }

    /** The rows of one class: what a publishing state stands for. */
    public static function ofClass(Collection $rows, object $state): Collection
    {
        return $rows->filter(fn ($r) => $r->subject === (int) $state->subject_id && $r->program === (int) $state->program_id && $r->session === (int) $state->session_id
            && $r->semester === (int) $state->semester_id && (!$state->section_id || $r->section === (int) $state->section_id))->values();
    }

    /** "NAME (matricule): CA, no mark typed" */
    public static function line(object $row): string
    {
        return $row->name . ' (' . $row->matricule . '): ' . collect($row->missing)->map(fn ($m) => $m->title . ', ' . $m->why)->implode('; ');
    }

    private function ofSession(int $session, Collection $scopes, ExamType $type): Collection
    {
        $only = fn (string $key) => $scopes->contains(fn ($s) => $s->{$key} === null) ? null : $scopes->pluck($key)->unique()->values()->all();
        [$programs, $semesters, $enrols] = [$only('program'), $only('semester'), $only('enrol')];

        $rows = DB::table('student_enroll_subject as r')
            ->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('subjects as u', 'u.id', '=', 'r.subject_id')
            ->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->where('e.session_id', $session)->whereIn('e.status', [1, 2])->where('s.status', 1)
            ->whereIn('r.subject_id', $scopes->pluck('subject')->unique()->values()->all())
            ->when($programs !== null, fn ($q) => $q->whereIn('e.program_id', $programs))
            ->when($semesters !== null, fn ($q) => $q->whereIn('e.semester_id', $semesters))
            ->when($enrols !== null, fn ($q) => $q->whereIn('e.id', $enrols))
            ->get(['e.id as enrol', 'r.subject_id as subject', 'e.session_id as session', 'e.program_id as program', 'e.semester_id as semester', 'e.section_id as section',
                'm.is_resit', 'u.code', 'u.title', 's.first_name', 's.last_name', 'e.matricule', 's.student_id'])
            ->unique(fn ($r) => $r->enrol . ':' . $r->subject);
        $bySubject = $scopes->groupBy('subject');
        $rows = $rows->filter(fn ($r) => $bySubject->get($r->subject, collect())->contains(fn ($s) => (!$s->program || $s->program === (int) $r->program)
            && (!$s->semester || $s->semester === (int) $r->semester) && (!$s->section || $s->section === (int) $r->section) && (!$s->enrol || $s->enrol === (int) $r->enrol)))->values();
        if ($rows->isEmpty()) {
            return $rows;
        }

        $types = collect([$type]);
        if ($type->is_final) {
            $types = $types->merge(ExamType::where('status', '1')->where('is_final', false)->orderBy('id')->get());
        }
        $ids = $rows->pluck('enrol')->unique();
        $subjects = $rows->pluck('subject')->unique()->values()->all();
        $key = fn ($r) => $r->enrol . ':' . $r->subject;
        $exams = collect();
        $old = collect();
        foreach ($ids->chunk(1000) as $some) {
            $exams = $exams->merge(DB::table('exams as x')->leftJoin('exam_mark_drafts as d', fn ($j) => $j->on('d.exam_id', '=', 'x.id')->whereNotNull('d.mark'))
                ->whereIn('x.student_enroll_id', $some)->whereIn('x.subject_id', $subjects)->whereIn('x.exam_type_id', $types->pluck('id'))
                ->get(['x.student_enroll_id as enrol', 'x.subject_id as subject', 'x.exam_type_id as type', 'x.attendance', 'x.achieve_marks as mark', 'd.mark as draft']));
            $old = $old->merge(DB::table('subject_markings')->whereIn('student_enroll_id', $some)->whereIn('subject_id', $subjects)
                ->where('source', SubjectMarking::SOURCE_MIGRATED)->get(['student_enroll_id as enrol', 'subject_id as subject'])->map($key));
        }
        $class = fn ($r) => $r->program . ':' . $r->semester . ':' . $r->subject;
        $classOf = $rows->mapWithKeys(fn ($r) => [$key($r) => $class($r)]);
        // class and type => somebody has a mark: a CA nobody was given is another matter (it is not published)
        $begun = $exams->filter(fn ($x) => $x->mark !== null && isset($classOf[$key($x)]))->mapWithKeys(fn ($x) => [$classOf[$key($x)] . ':' . $x->type => true]);
        $exams = $exams->groupBy(fn ($x) => $key($x) . ':' . $x->type);
        $old = $old->flip();
        $rules = ResultContributionService::versionsMany($subjects);

        return $rows->map(function ($r) use ($types, $type, $exams, $old, $rules, $begun, $class, $key, $session) {
            if ($old->has($key($r))) {
                return null;
            }
            $rule = ResultContributionService::resolve((int) $r->subject, (int) $r->program ?: null, $session, $rules[(int) $r->subject] ?? collect());
            $missing = [];
            foreach ($types as $t) {
                $counts = !$rule || $rule['exams']->isEmpty() || (float) optional($rule['exams']->get($t->id))->contribution > 0;
                $own = (int) $t->id === (int) $type->id;
                // the other parts of a final: the ones this class was marked in, and not in a resit, which has no CA of its own
                if (!$counts || (!$own && ($r->is_resit || !isset($begun[$class($r) . ':' . $t->id])))) {
                    continue;
                }
                $sheet = $exams->get($key($r) . ':' . $t->id, collect());
                if ($sheet->contains(fn ($x) => $x->mark !== null || (int) $x->attendance === 2)) {
                    continue;
                }
                $missing[] = (object) ['id' => (int) $t->id, 'title' => $t->title, 'why' => match (true) {
                    $sheet->isEmpty() => __('not on the marks sheet'),
                    $sheet->contains(fn ($x) => $x->draft !== null) => __('typed as a draft, not submitted'),
                    default => __('no mark typed'),
                }];
            }

            return !$missing ? null : (object) [
                'enrol' => (int) $r->enrol, 'subject' => (int) $r->subject, 'session' => (int) $r->session, 'program' => (int) $r->program, 'semester' => (int) $r->semester,
                'section' => (int) $r->section, 'code' => (string) $r->code, 'title' => (string) $r->title, 'name' => trim($r->first_name . ' ' . $r->last_name),
                'matricule' => (string) ($r->matricule ?: $r->student_id), 'missing' => $missing,
            ];
        })->filter()->values();
    }
}
