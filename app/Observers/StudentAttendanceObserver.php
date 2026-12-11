<?php

namespace App\Observers;

use App\Models\StudentAttendance;
use App\Models\SubjectMarking;
use App\Services\ExamMarksSyncService;

/**
 * Attendance is part of a course's result (its attendance mark), so a result
 * must follow its attendance. Several screens write attendance (the register,
 * its import, class sessions, a resit inheriting its first sitting's) and none
 * of them recalculated the result: on paxhi.org 48 published results had
 * fallen behind attendance recorded after them.
 *
 * Each changed (enrolment, course) is noted and recalculated once, when the
 * request (or command) ends. Only a result that already exists and is not
 * published yet is recalculated: attendance alone never creates a result, and
 * a published result is never changed behind the students' backs; the senate
 * results preview flags it as out of date for the office to recalculate.
 */
class StudentAttendanceObserver
{
    /** @var array<string, array{0: int, 1: int}> */
    protected static array $pending = [];

    protected static bool $hooked = false;

    public function saved(StudentAttendance $attendance): void
    {
        static::note($attendance);
    }

    public function deleted(StudentAttendance $attendance): void
    {
        static::note($attendance);
    }

    protected static function note(StudentAttendance $attendance): void
    {
        if (!$attendance->student_enroll_id || !$attendance->subject_id) {
            return;
        }
        static::$pending[$attendance->student_enroll_id . ':' . $attendance->subject_id] = [(int) $attendance->student_enroll_id, (int) $attendance->subject_id];
        if (!static::$hooked) {
            static::$hooked = true;
            app()->terminating(fn () => static::flush());
        }
    }

    /**
     * Recalculate what is waiting. Returns how many results were recalculated.
     */
    public static function flush(): int
    {
        $pairs = static::$pending;
        static::$pending = [];
        $done = 0;
        foreach ($pairs as [$enrolId, $subjectId]) {
            $result = SubjectMarking::where('student_enroll_id', $enrolId)->where('subject_id', $subjectId)->first();
            if (!$result || $result->workflow_state === SubjectMarking::STATE_PUBLISHED || $result->source === SubjectMarking::SOURCE_MIGRATED) {
                continue;
            }
            try {
                ExamMarksSyncService::sync($enrolId, $subjectId);
                $done++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $done;
    }
}
