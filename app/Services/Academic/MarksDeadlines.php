<?php

namespace App\Services\Academic;

use App\Models\Exam;
use App\Models\ExamType;
use App\Models\MarksDeadline;
use App\Models\MarksDeadlineExtension;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who may still enter marks, and until when.
 *
 * The one answer used by everything a lecturer can write marks through: the
 * marks sheet (submit, draft, the absences saved with a CA sheet) and the
 * spreadsheet import.
 *
 *   - no deadline for the student's session, semester type and exam type: open;
 *   - a resit semester: open, the deadline does not concern it;
 *   - whoever holds marks-deadline-manage: always open;
 *   - the records office (a marks duty on the course): office_extra_days more;
 *   - an extension for this lecturer on this course (or on all their courses)
 *     moves the date for them only. Courses of one course group are one course.
 */
class MarksDeadlines
{
    public const PERMISSION = 'marks-deadline-manage';

    /** @var array<string, MarksDeadline|null> */
    protected array $deadlines = [];

    /** @var array<string, Collection> */
    protected array $extensions = [];

    public function for(?int $sessionId, ?int $semesterType, ?int $examTypeId): ?MarksDeadline
    {
        if (!$sessionId || !$semesterType || !$examTypeId) {
            return null;
        }
        $key = $sessionId . ':' . $semesterType . ':' . $examTypeId;
        if (!array_key_exists($key, $this->deadlines)) {
            $this->deadlines[$key] = MarksDeadline::with('examType')->where('session_id', $sessionId)
                ->where('semester_type', $semesterType)->where('exam_type_id', $examTypeId)->first();
        }

        return $this->deadlines[$key];
    }

    public function manages(?User $user): bool
    {
        return $user !== null && $user->can(self::PERMISSION);
    }

    /** The extension that gives this lecturer longest on this course, if any is later than the deadline. */
    public function extensionFor(MarksDeadline $deadline, ?int $userId, ?int $subjectId): ?MarksDeadlineExtension
    {
        if (!$userId) {
            return null;
        }
        $key = $deadline->id . ':' . $userId;
        $this->extensions[$key] ??= MarksDeadlineExtension::where('marks_deadline_id', $deadline->id)->where('user_id', $userId)->get();

        return $this->extensions[$key]
            ->filter(fn ($e) => $e->closes_at->gt($deadline->closes_at)
                && ($e->subject_id === null || CourseGroups::same((int) $e->subject_id, $subjectId)))
            ->sortByDesc('closes_at')->first();
    }

    /**
     * Until when the records office may still type a course's marks: the
     * paper mark sheets come in by the deadline, so it gets office_extra_days
     * more (StaffDuties::MARKS).
     */
    public function officeClosesAt(MarksDeadline $deadline): \Carbon\Carbon
    {
        return $deadline->closes_at->copy()->addDays((int) ($deadline->office_extra_days ?? 7));
    }

    /** Is this person typing this course's marks as the records office? */
    public function asOffice(?User $user, ?int $subjectId): bool
    {
        return $user !== null && $subjectId !== null && StaffDuties::covers((int) $user->id, StaffDuties::MARKS, (int) $subjectId);
    }

    /** Is this deadline over for this person on this course? */
    public function closedFor(MarksDeadline $deadline, ?User $user, ?int $subjectId): bool
    {
        if (!$deadline->isPast() || $this->manages($user)) {
            return false;
        }
        if ($this->asOffice($user, $subjectId) && $this->officeClosesAt($deadline)->isFuture()) {
            return false;
        }
        $extension = $this->extensionFor($deadline, $user?->id, $subjectId);

        return !$extension || $extension->isPast();
    }

    /**
     * The exam rows this person can no longer write.
     *
     * @param  iterable<int, int|string>  $examIds
     * @return array<int, MarksDeadline> exam id => the deadline that closed it
     */
    public function closedExams(iterable $examIds, ?User $user): array
    {
        $closed = [];
        foreach (collect($examIds)->map(fn ($id) => (int) $id)->filter()->unique()->chunk(1000) as $chunk) {
            $rows = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')
                ->join('semesters as m', 'm.id', '=', 'e.semester_id')
                ->whereIn('x.id', $chunk->all())->where('m.is_resit', 0)
                ->get(['x.id', 'x.subject_id', 'x.exam_type_id', 'e.session_id', 'm.semester_type']);
            foreach ($rows as $r) {
                $deadline = $this->for((int) $r->session_id, (int) $r->semester_type, (int) $r->exam_type_id);
                if ($deadline && $this->closedFor($deadline, $user, (int) $r->subject_id)) {
                    $closed[(int) $r->id] = $deadline;
                }
            }
        }

        return $closed;
    }

    /**
     * The enrolments whose marks of one exam type this person can no longer
     * write for a course. With no exam type, any continuous assessment type
     * counts: class attendance recorded from a CA sheet is part of the CA.
     *
     * @param  iterable<int, int|string>  $enrolIds
     * @return array<int, MarksDeadline> enrolment id => the deadline that closed it
     */
    public function closedEnrolments(iterable $enrolIds, ?int $subjectId, ?int $examTypeId, ?User $user): array
    {
        $types = $examTypeId ? [$examTypeId] : ExamType::where('is_final', 0)->pluck('id')->all();
        $closed = [];
        $rows = DB::table('student_enrolls as e')->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->whereIn('e.id', collect($enrolIds)->map(fn ($id) => (int) $id)->unique()->values()->all())->where('m.is_resit', 0)
            ->get(['e.id', 'e.session_id', 'm.semester_type']);
        foreach ($rows as $r) {
            foreach ($types as $type) {
                $deadline = $this->for((int) $r->session_id, (int) $r->semester_type, (int) $type);
                if ($deadline && $this->closedFor($deadline, $user, $subjectId)) {
                    $closed[(int) $r->id] = $deadline;
                    break;
                }
            }
        }

        return $closed;
    }

    /**
     * The deadlines that reach a marks sheet, for the notice on top of it: each
     * with this person's extension and whether it is over for them.
     *
     * @param  iterable<int, Exam>  $exams  with studentEnroll.semester loaded
     * @return array<int, array{deadline: MarksDeadline, extension: ?MarksDeadlineExtension, closed: bool, students: int}>
     */
    public function onSheet(iterable $exams, ?User $user): array
    {
        $out = [];
        foreach ($exams as $exam) {
            $enrol = $exam->studentEnroll;
            $semester = optional($enrol)->semester;
            if (!$semester || $semester->is_resit) {
                continue;
            }
            $deadline = $this->for((int) $enrol->session_id, (int) $semester->semester_type, (int) $exam->exam_type_id);
            if (!$deadline) {
                continue;
            }
            $out[$deadline->id] ??= [
                'deadline' => $deadline,
                'extension' => $this->extensionFor($deadline, $user?->id, (int) $exam->subject_id),
                'closed' => $this->closedFor($deadline, $user, (int) $exam->subject_id),
                // the records office types paper mark sheets for some days more
                'office_until' => $this->asOffice($user, (int) $exam->subject_id) ? $this->officeClosesAt($deadline) : null,
                'students' => 0,
            ];
            $out[$deadline->id]['students']++;
        }

        return array_values($out);
    }
}
