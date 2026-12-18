<?php

namespace App\Services\Academic;

use App\Models\StaffDuty;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Duties a member of staff does for courses that are not their own.
 *
 * A lecturer works on the courses they teach (the class routine says so). A
 * duty ADDS courses for one kind of work: the records office typing the marks
 * of paper mark sheets, someone filling the student exam codes, someone taking
 * exam or class attendance. It never takes a lecturer's own courses away, and
 * it opens nothing else: a person given marks sees the extra courses on the
 * marks sheets only.
 *
 * A duty reaches a whole faculty, a programme, or one course (with the other
 * codes of its course group). For marks it also says whether the course's own
 * lecturer may still type marks (lecturer_keeps_entry).
 *
 * Exam codes are the exception: once anyone is given that duty, only those
 * people (and Super Admins) fill exam codes, as the school has said who does it.
 */
class StaffDuties
{
    public const MARKS = 'marks';
    public const EXAM_CODES = 'exam_codes';
    public const EXAM_ATTENDANCE = 'exam_attendance';
    public const CLASS_ATTENDANCE = 'class_attendance';

    /** @var array<int, Collection> */
    protected static array $rows = [];

    /** @var array<string, array> */
    protected static array $scopes = [];

    protected static ?Collection $locks = null;

    /** @var array<string, bool> */
    protected static array $anyone = [];

    /**
     * Each duty: its label, what it lets the person do, and the page
     * permission it opens for them even if their role does not have it.
     */
    public static function all(): array
    {
        return [
            self::MARKS => ['label' => __('Enter CA and Final marks'), 'help' => __('Type the marks of these courses on the CA and Final exam sheets (e.g. the records office, from the paper mark sheets).'), 'permissions' => ['exam-marking']],
            self::EXAM_CODES => ['label' => __('Fill student exam codes'), 'help' => __('Fill the anonymous exam codes of these courses\' students. Once anyone has this duty, only they (and Super Admins) fill exam codes.'), 'permissions' => ['exam-marking']],
            self::EXAM_ATTENDANCE => ['label' => __('Take exam attendance'), 'help' => __('Take the sign-in and sign-out of these courses\' exams.'), 'permissions' => ['exam-attendance']],
            self::CLASS_ATTENDANCE => ['label' => __('Take class attendance'), 'help' => __('Take class attendance in the register for these courses.'), 'permissions' => ['student-attendance-action']],
        ];
    }

    public static function label(string $duty): string
    {
        return static::all()[$duty]['label'] ?? $duty;
    }

    public static function flush(): void
    {
        static::$rows = [];
        static::$scopes = [];
        static::$locks = null;
        static::$anyone = [];
    }

    /** This person's duties. */
    public static function of(?int $userId): Collection
    {
        if (!$userId) {
            return collect();
        }

        return static::$rows[$userId] ??= StaffDuty::where('user_id', $userId)->get();
    }

    public static function has(?int $userId, string $duty): bool
    {
        return static::of($userId)->where('duty', $duty)->isNotEmpty();
    }

    /** Has anyone been given this duty? */
    public static function anyone(string $duty): bool
    {
        return static::$anyone[$duty] ??= StaffDuty::where('duty', $duty)->exists();
    }

    /**
     * What one person's duty reaches: programme ids (faculties count as all
     * their programmes) and course ids (with their course groups).
     *
     * @return array{programs: int[], subjects: int[]}
     */
    public static function scope(?int $userId, string $duty): array
    {
        return static::$scopes[$userId . ':' . $duty] ??= static::expand(static::of($userId)->where('duty', $duty));
    }

    /** @param Collection<int, StaffDuty> $rows */
    protected static function expand(Collection $rows): array
    {
        $programs = $rows->where('scope_type', 'program')->pluck('scope_id')->map(fn ($id) => (int) $id);
        $faculties = $rows->where('scope_type', 'faculty')->pluck('scope_id')->map(fn ($id) => (int) $id)->all();
        if ($faculties) {
            $programs = $programs->merge(DB::table('programs')->whereIn('faculty_id', $faculties)->pluck('id')->map(fn ($id) => (int) $id));
        }
        $subjects = $rows->where('scope_type', 'subject')->pluck('scope_id')
            ->flatMap(fn ($id) => CourseGroups::memberIds((int) $id))->map(fn ($id) => (int) $id);

        return ['programs' => $programs->unique()->values()->all(), 'subjects' => $subjects->unique()->values()->all()];
    }

    /**
     * Narrow a query on class_routines (e.g. inside whereHas('classes')) to
     * this person's own classes and the ones their duty reaches.
     */
    /**
     * May this person open a course's mark sheet for a session? The rule of
     * the Exam Marking screen: their own classes or those their records duty
     * reaches; a Super Admin, staff with assignments and whoever manages the
     * marks deadlines may open any.
     */
    public static function mayOpenMarkSheet(?\App\User $user, int $subjectId, ?int $sessionId): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->hasRole('Super Admin') || \App\Models\StaffAssignment::where('user_id', $user->id)->exists()
            || $user->can(MarksDeadlines::PERMISSION)) {
            return true;
        }

        return \App\Models\Subject::where('id', $subjectId)->whereHas('classes', function ($q) use ($user, $sessionId) {
            if ($sessionId) {
                $q->where('session_id', $sessionId);
            }
            static::constrainClasses($q, $user->id, self::MARKS);
        })->exists();
    }

    public static function constrainClasses($query, ?int $userId, string $duty): void
    {
        $s = static::scope($userId, $duty);
        $table = $query->getModel()->getTable();
        $query->where(function ($w) use ($userId, $s, $table) {
            $w->where($table . '.teacher_id', $userId);
            if ($s['programs']) {
                $w->orWhereIn($table . '.program_id', $s['programs']);
            }
            if ($s['subjects']) {
                $w->orWhereIn($table . '.subject_id', $s['subjects']);
            }
        });
    }

    /**
     * Does this person's duty reach this course? With a programme, for that
     * programme's students; without one, for any programme that takes it.
     */
    public static function covers(?int $userId, string $duty, int $subjectId, ?int $programId = null): bool
    {
        if (!$userId || !static::has($userId, $duty)) {
            return false;
        }

        return static::reaches(static::scope($userId, $duty), $subjectId, $programId);
    }

    protected static function reaches(array $s, int $subjectId, ?int $programId): bool
    {
        if (in_array($subjectId, $s['subjects'], true)) {
            return true;
        }
        if (!$s['programs']) {
            return false;
        }
        if ($programId) {
            return in_array($programId, $s['programs'], true);
        }

        return DB::table('program_subject')->where('subject_id', $subjectId)->whereIn('program_id', $s['programs'])->exists()
            || DB::table('class_routines')->where('subject_id', $subjectId)->whereIn('program_id', $s['programs'])->exists();
    }

    /**
     * The courses a duty adds for a programme's filters: the course ids taken
     * in this programme that the duty reaches.
     *
     * @return int[]
     */
    public static function subjectIdsFor(?int $userId, string $duty, ?int $programId): array
    {
        if (!$userId || !static::has($userId, $duty)) {
            return [];
        }
        $s = static::scope($userId, $duty);
        $ids = collect($s['subjects']);
        if ($programId && in_array($programId, $s['programs'], true)) {
            $ids = $ids->merge(DB::table('program_subject')->where('program_id', $programId)->pluck('subject_id'))
                ->merge(DB::table('class_routines')->where('program_id', $programId)->pluck('subject_id'));
        }

        return $ids->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * When the marks of a course are typed by the records office only: the
     * person whose duty says so, else null. The course's own lecturer then
     * sees the sheet but cannot type on it.
     */
    public static function marksLockedBy(int $subjectId, ?int $programId): ?User
    {
        static::$locks ??= StaffDuty::with('user')->where('duty', self::MARKS)->where('lecturer_keeps_entry', false)->get()
            ->groupBy('user_id')->map(fn ($rows) => ['user' => $rows->first()->user, 'scope' => static::expand($rows)]);
        foreach (static::$locks as $lock) {
            if (static::reaches($lock['scope'], $subjectId, $programId)) {
                return $lock['user'];
            }
        }

        return null;
    }

    /**
     * May this person type marks for this course and programme? False only
     * for the course's own lecturer when the records office types them.
     * Whoever reaches it otherwise (Super Admin, a supervisor with staff
     * assignments, whoever manages marks deadlines, a delegate) may.
     */
    public static function mayTypeMarks(?User $user, int $subjectId, ?int $programId): bool
    {
        if (!$user || !static::marksLockedBy($subjectId, $programId)) {
            return true;
        }

        return $user->hasRole('Super Admin')
            || static::covers($user->id, self::MARKS, $subjectId, $programId)
            || \App\Models\StaffAssignment::where('user_id', $user->id)->exists()
            || $user->can(MarksDeadlines::PERMISSION);
    }

    /**
     * Two duties one person should not hold over the same courses: filling
     * the anonymous exam codes and typing the final marks lets them tell whose
     * script is whose. Returns the overlapping scopes, for a warning.
     *
     * @return string[]
     */
    public static function codesAndMarksOverlap(int $userId): array
    {
        $codes = static::of($userId)->where('duty', self::EXAM_CODES);
        $marks = static::of($userId)->where('duty', self::MARKS);
        if ($codes->isEmpty() || $marks->isEmpty()) {
            return [];
        }
        $c = static::expand($codes);
        $m = static::expand($marks);
        $out = [];
        if (array_intersect($c['programs'], $m['programs'])) {
            $out[] = __('the same programmes');
        }
        if (array_intersect($c['subjects'], $m['subjects'])
            || ($c['subjects'] && $m['programs'] && DB::table('program_subject')->whereIn('subject_id', $c['subjects'])->whereIn('program_id', $m['programs'])->exists())
            || ($m['subjects'] && $c['programs'] && DB::table('program_subject')->whereIn('subject_id', $m['subjects'])->whereIn('program_id', $c['programs'])->exists())) {
            $out[] = __('the same courses');
        }

        return $out;
    }
}
