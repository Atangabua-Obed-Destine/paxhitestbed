<?php

namespace App\Services\Academic;

use App\Models\EnrollSubject;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Session;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentTransfer;
use App\Models\SubjectMarking;
use App\Models\TransferCredit;
use Illuminate\Support\Collection;

/**
 * Courses a transfer student brought from their previous school.
 *
 * The registry goes through every course of our programme that comes before
 * the semester the student enters and either credits it (matched to a course
 * passed at the old school, with that school's mark) or leaves it owed.
 *
 * A credited course is deliberately NOT a StudentEnroll or a SubjectMarking:
 * those would put the student on Year 1 class lists, mark sheets, attendance
 * and fee runs. Instead, the few places that read a student's whole record ask
 * here:
 *
 *   - validatedSubjectIds(): course registration, carry-overs and progression
 *     treat these as passed (course groups included);
 *   - graduationMarks(): the graduation check counts them;
 *   - attachTo(): transcripts and GPA screens get them as an extra, unsaved
 *     semester headed "Credits transferred from <school>", so they print, total
 *     and count in the GPA exactly as a semester taken here does.
 *
 * An owed course needs nothing: it is simply not validated, so registration
 * offers it (earlier years' courses of the same semester type are always on
 * offer) and graduation waits for it.
 */
class TransferCredits
{
    /** Request-lifetime cache: student id => credited rows. */
    protected static array $cache = [];

    public static function forget(): void
    {
        static::$cache = [];
    }

    /** Load many students at once, before a screen asks for each of them. */
    public function preload(iterable $studentIds): void
    {
        $ids = collect($studentIds)->map(fn ($id) => (int) $id)->unique()->reject(fn ($id) => array_key_exists($id, static::$cache))->values();
        $has = $ids->isEmpty() ? [] : TransferCredit::whereIn('student_id', $ids)->distinct()->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        foreach ($ids->diff($has) as $id) {
            static::$cache[$id] = collect(); // nothing credited: no need to ask for each
        }
    }

    /**
     * Credited rows, with subject and semester loaded.
     *
     * @return Collection<int, TransferCredit>
     */
    public function credited(int $studentId, ?int $programId = null): Collection
    {
        if (!array_key_exists($studentId, static::$cache)) {
            static::$cache[$studentId] = TransferCredit::where('student_id', $studentId)
                ->where('decision', TransferCredit::CREDITED)
                ->whereNotNull('marks')
                ->with(['subject', 'semester', 'transfer'])
                ->orderBy('semester_id')
                ->orderBy('id')
                ->get()
                ->filter(fn ($row) => $row->subject && $row->semester)
                ->values();
        }

        $rows = static::$cache[$studentId];

        return $programId ? $rows->where('program_id', $programId)->values() : $rows;
    }

    public function passMark($subject): float
    {
        return app(OutstandingCourses::class)->passMark($subject);
    }

    /**
     * Course ids the student need not take again on this programme: every
     * credited course that reaches its pass mark, and its course-group
     * equivalents.
     *
     * @return list<int>
     */
    public function validatedSubjectIds(int $studentId, int $programId): array
    {
        $ids = [];

        foreach ($this->credited($studentId, $programId) as $row) {
            if (round((float) $row->marks) < $this->passMark($row->subject)) {
                continue;
            }

            foreach (CourseGroups::memberIds((int) $row->subject_id) ?: [(int) $row->subject_id] as $id) {
                $ids[(int) $id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Shaped like the SubjectMarking rows the graduation check reads.
     *
     * @return Collection<int, SubjectMarking>
     */
    public function graduationMarks(int $studentId, ?int $programId = null): Collection
    {
        return $this->credited($studentId, $programId)->map(fn ($row) => $this->markFor($row))->values();
    }

    /**
     * Add the credited courses to an already loaded `studentEnrolls` relation,
     * as one unsaved enrolment per semester they belong to. Safe to call
     * twice; does nothing for a student without transfer credits.
     */
    public function attachTo(Student $student): Student
    {
        $credited = $this->credited((int) $student->id);

        if ($credited->isEmpty()) {
            return $student;
        }

        $enrolls = $student->relationLoaded('studentEnrolls')
            ? $student->studentEnrolls
            : $student->studentEnrolls()->get();

        if ($enrolls->contains(fn ($e) => $e->is_transfer_credit)) {
            return $student;
        }

        return $student->setRelation('studentEnrolls', $enrolls->concat($this->pseudoEnrolments($student, $enrolls)));
    }

    /**
     * @return Collection<int, StudentEnroll>
     */
    public function pseudoEnrolments(Student $student, ?Collection $realEnrolls = null): Collection
    {
        $realEnrolls ??= StudentEnroll::where('student_id', $student->id)->get();
        $out = collect();

        foreach ($this->credited((int) $student->id)->groupBy(fn ($r) => $r->program_id . '|' . $r->semester_id) as $rows) {
            $first = $rows->first();
            $matricule = optional($realEnrolls->where('program_id', $first->program_id)->sortByDesc('id')->first())->matricule
                ?? $student->student_id;

            $session = new Session();
            $session->forceFill([
                'id' => -1,
                'title' => $this->heading($first->transfer, $student),
                // Before anything taken here, so the transferred semesters
                // head the transcript.
                'start_date' => '1900-01-01',
            ]);

            $section = new Section();
            $section->forceFill(['id' => -1, 'title' => '']);

            $enroll = new StudentEnroll();
            $enroll->forceFill([
                'student_id' => $student->id,
                'program_id' => $first->program_id,
                'semester_id' => $first->semester_id,
                'session_id' => -1,
                'section_id' => -1,
                'matricule' => $matricule,
                'status' => '1',
            ]);
            $enroll->is_transfer_credit = true;
            $enroll->setRelation('session', $session);
            $enroll->setRelation('semester', $first->semester);
            $enroll->setRelation('section', $section);
            $enroll->setRelation('subjects', $rows->map(fn ($r) => $r->subject)->values());
            $enroll->setRelation('subjectMarks', $rows->map(fn ($r) => $this->markFor($r))->values());

            $out->push($enroll);
        }

        return $out;
    }

    public function heading(?StudentTransfer $transfer, ?Student $student = null): string
    {
        $school = $transfer->university_name
            ?? optional(StudentTransfer::where('student_id', optional($student)->id)->where('status', '0')->latest('id')->first())->university_name;

        return $school ? __('Credits transferred from :school', ['school' => $school]) : __('Credits transferred');
    }

    protected function markFor(TransferCredit $row): SubjectMarking
    {
        $mark = new SubjectMarking();
        $mark->forceFill([
            'subject_id' => $row->subject_id,
            'total_marks' => $row->marks,
            'workflow_state' => SubjectMarking::STATE_PUBLISHED,
            'is_published_override' => true,
        ]);
        $mark->is_transfer_credit = true;
        $mark->setRelation('subject', $row->subject);

        return $mark;
    }

    /**
     * The courses a student entering $entrySemester on $programId would have
     * taken before it: every regular semester of an earlier year, and the
     * earlier semesters of the same year. Grouped by semester, in order.
     *
     * @return Collection<int, array{semester: Semester, subjects: Collection}>
     */
    public function coursesBefore(int $programId, Semester $entrySemester): Collection
    {
        $semesters = Semester::where('is_resit', 0)
            ->where(function ($q) use ($entrySemester) {
                $q->where('year', '<', $entrySemester->year)
                    ->orWhere(fn ($q) => $q->where('year', $entrySemester->year)
                        ->where('semester_type', '<', $entrySemester->semester_type));
            })
            ->orderBy('year')->orderBy('semester_type')->orderBy('id')
            ->get();

        $seen = [];

        return $semesters->map(function ($semester) use ($programId, &$seen) {
            $subjects = EnrollSubject::where('program_id', $programId)
                ->where('semester_id', $semester->id)
                ->with('subjects')
                ->get()
                ->flatMap(fn ($es) => $es->subjects)
                ->filter(fn ($s) => (string) $s->status === '1')
                ->unique('id')
                ->reject(function ($s) use (&$seen) {
                    $dup = isset($seen[$s->id]);
                    $seen[$s->id] = true;

                    return $dup;
                })
                ->sortBy('code')
                ->values();

            return ['semester' => $semester, 'subjects' => $subjects];
        })->filter(fn ($g) => $g['subjects']->isNotEmpty())->values();
    }

    /** A mark out of $scale, as marks out of 100. */
    public static function toHundred(float $mark, int $scale): float
    {
        return $scale > 0 ? round($mark * 100 / $scale, 2) : $mark;
    }
}
