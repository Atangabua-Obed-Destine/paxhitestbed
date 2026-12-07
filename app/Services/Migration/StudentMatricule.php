<?php

namespace App\Services\Migration;

use App\Models\Student;
use App\Models\StudentEnroll;

/**
 * The matricule a student carries on one programme: the one on its earliest
 * enrolment, else their own. A graduate who came back for another programme
 * has a matricule per programme; a mark sheet of their first programme must
 * show the first one.
 */
class StudentMatricule
{
    public static function forProgramme(Student $student, int $programId): string
    {
        return (string) (StudentEnroll::where('student_id', $student->id)->where('program_id', $programId)
            ->whereNotNull('matricule')->orderBy('id')->value('matricule') ?: $student->student_id);
    }
}
