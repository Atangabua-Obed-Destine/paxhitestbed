<?php

namespace App\Services\Academic;

use App\Models\Grade;
use App\Models\Student;
use App\Models\StudentEnroll;
use Illuminate\Support\Carbon;

/**
 * A student's CGPA and credits on ONE programme.
 *
 * The same arithmetic as the official transcript (admin marksheet partial):
 * every published result of the programme's enrolments, graded on the grading
 * table, each counted at its course's credits; credits are earned where the
 * grade point is above zero. Kept to one programme, which matters for a
 * student who has taken two: a certificate, a graduation record and the
 * migration's reconciliation each speak for one programme only.
 */
class ProgrammeResults
{
    /**
     * @return array{cgpa: ?float, credits_attempted: float, credits_earned: float, courses: int, first_year: ?string, last_year: ?string}
     */
    public function summary(Student $student, int $programId, bool $evenUnpublished = false): array
    {
        $grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $enrolments = StudentEnroll::with(['session', 'subjectMarks.subject'])
            ->where('student_id', $student->id)
            ->where('program_id', $programId)
            ->get()
            ->sortBy(fn ($e) => (string) optional($e->session)->start_date);

        $points = 0.0;
        $attempted = 0.0;
        $earned = 0.0;
        $courses = [];
        $years = [];

        foreach ($enrolments as $enrolment) {
            foreach ($enrolment->subjectMarks as $mark) {
                if ((!$evenUnpublished && !$mark->is_visible_to_student) || !$mark->subject) {
                    continue;
                }
                $rounded = round((float) $mark->total_marks);
                $grade = $grades->first(fn ($g) => $rounded >= (float) $g->min_mark && $rounded <= (float) $g->max_mark);
                if (!$grade) {
                    continue;
                }
                $credit = (float) $mark->subject->credit_hour;
                $points += (float) $grade->point * $credit;
                $attempted += $credit;
                if ((float) $grade->point > 0) {
                    $earned += $credit;
                }
                $courses[$mark->subject_id] = true;
                if ($enrolment->session) {
                    $years[] = $enrolment->session->title;
                }
            }
        }

        return [
            'cgpa' => $attempted > 0 ? round($points / $attempted, 2) : null,
            'credits_attempted' => $attempted,
            'credits_earned' => $earned,
            'courses' => count($courses),
            'first_year' => $years[0] ?? null,
            'last_year' => $years ? end($years) : null,
        ];
    }

    /**
     * The GPA of one enrolment's results: one semester, as an old result slip
     * prints it. Same grading and credits as summary(). Results still waiting
     * for verification count, so a sheet can be checked before it is verified.
     */
    public function semesterGpa(StudentEnroll $enrolment): ?float
    {
        $grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
        $points = 0.0;
        $attempted = 0.0;

        foreach ($enrolment->subjectMarks()->with('subject')->get() as $mark) {
            if (!$mark->subject) {
                continue;
            }
            $rounded = round((float) $mark->total_marks);
            $grade = $grades->first(fn ($g) => $rounded >= (float) $g->min_mark && $rounded <= (float) $g->max_mark);
            if (!$grade) {
                continue;
            }
            $credit = (float) $mark->subject->credit_hour;
            $points += (float) $grade->point * $credit;
            $attempted += $credit;
        }

        return $attempted > 0 ? round($points / $attempted, 2) : null;
    }
}
