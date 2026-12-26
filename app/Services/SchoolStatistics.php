<?php

namespace App\Services;

use App\Models\Faculty;
use App\Models\Program;
use App\Models\Religion;
use App\Models\Session;
use App\Models\Student;
use App\Support\TypedNames;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * How many students and staff the school has, and who they are.
 *
 * Everybody becomes one row; every figure, and the list of names behind it,
 * is counted from those same rows, so a figure always equals its list.
 *
 * A student counts in a school year when they have an enrolment in it that was
 * not switched off (1 = running, 2 = completed), and counts once, in the
 * highest year of study reached.
 */
class SchoolStatistics
{
    public const STUDENT_GROUPS = [
        'faculty' => 'Faculty', 'programme' => 'Programme', 'level' => 'Year of study', 'both' => 'Programme and year of study',
        'age' => 'Age', 'religion' => 'Religion', 'region' => 'Region where they live', 'home' => 'Region of permanent address', 'nationality' => 'Nationality',
    ];
    public const STAFF_GROUPS = ['department' => 'Department', 'designation' => 'Position', 'contract' => 'Contract', 'age' => 'Age'];

    /** Records that keep somebody out of a figure, or put them in the wrong one. */
    public const CHECKS = [
        'sex' => 'Sex not filled in',
        'dob' => 'Date of birth missing or impossible',
        'religion' => 'Religion not filled in',
        'region' => 'Region where they live missing or not clear',
        'nationality' => 'Nationality not filled in',
        'notenrolled' => 'Active, but not enrolled this year (not counted above)',
    ];

    private const AGES = ['a' => ['Under 18', 0, 17], 'b' => ['18 to 20', 18, 20], 'c' => ['21 to 25', 21, 25], 'd' => ['26 to 30', 26, 30], 'e' => ['Over 30', 31, 200]];
    private const STAFF_AGES = ['a' => ['Under 30', 0, 29], 'b' => ['30 to 39', 30, 39], 'c' => ['40 to 49', 40, 49], 'd' => ['50 to 59', 50, 59], 'e' => ['60 and over', 60, 200]];

    public Collection $years;
    public ?Session $year;
    public ?int $faculty = null;
    public ?int $programme = null;
    public ?int $level = null;
    /** The day ages are counted on. */
    public Carbon $on;

    private array $religions;
    private array $provinces;
    private Collection $programmes;
    private Collection $faculties;
    private ?array $enrolments = null;
    private ?Collection $people = null;
    private ?Collection $staff = null;

    public function __construct(array $ask = [])
    {
        $number = fn ($k) => is_scalar($ask[$k] ?? null) && ctype_digit((string) $ask[$k]) && (int) $ask[$k] > 0 ? (int) $ask[$k] : null;

        $this->years = Session::orderByDesc('start_date')->orderByDesc('id')->get();
        $this->year = $this->years->firstWhere('id', $number('year'))
            ?? $this->years->firstWhere('current', 1) ?? $this->years->first();
        $this->level = $number('level');
        if (is_string($ask['in'] ?? null) && preg_match('/^([fp])(\d+)$/', $ask['in'], $m)) {
            $m[1] === 'f' ? $this->faculty = (int) $m[2] : $this->programme = (int) $m[2];
        }

        $end = $this->year?->end_date ? Carbon::parse($this->year->end_date)->startOfDay() : null;
        $this->on = $end && !$this->isCurrent() && $end->isPast() ? $end : today();

        $this->religions = Religion::pluck('title', 'id')->all();
        $this->provinces = DB::table('provinces')->pluck('title', 'id')->all();
        $this->programmes = Program::get(['id', 'title', 'faculty_id'])->keyBy('id');
        $this->faculties = Faculty::pluck('title', 'id');
    }

    public function isCurrent(): bool
    {
        return $this->year && (int) $this->year->current === 1;
    }

    /** The choices as an address, with changes. */
    public function link(array $change = []): array
    {
        return array_filter(array_merge([
            'year' => $this->year?->id,
            'in' => $this->faculty ? 'f' . $this->faculty : ($this->programme ? 'p' . $this->programme : null),
            'level' => $this->level,
        ], $change), fn ($v) => $v !== null && $v !== '');
    }

    /** What is being counted, in words. */
    public function scope(): string
    {
        return implode(', ', array_filter([
            $this->year ? __('School year :year', ['year' => $this->year->title]) : __('No school year'),
            $this->faculty ? ($this->faculties[$this->faculty] ?? '') : null,
            $this->programme ? ($this->programmes[$this->programme]->title ?? '') : null,
            $this->level ? __('Year :n', ['n' => $this->level]) : null,
        ]));
    }

    /** Faculties and their programmes that have students in the chosen year. */
    public function choices(): Collection
    {
        $ids = collect($this->enrolments()[$this->year?->id] ?? [])->pluck('program_id')->unique();

        return $this->programmes->only($ids->all())->sortBy('title')
            ->groupBy(fn ($p) => $p->faculty_id)
            ->sortBy(fn ($list, $faculty) => $this->faculties[$faculty] ?? '');
    }

    public function facultyName($id): string
    {
        return $this->faculties[$id] ?? __('No faculty');
    }

    public function levels(): Collection
    {
        return collect($this->enrolments()[$this->year?->id] ?? [])->pluck('level')->filter()->unique()->sort()->values();
    }

    /** year => student => their enrolment that year. */
    private function enrolments(): array
    {
        if ($this->enrolments === null) {
            $this->enrolments = [];
            DB::table('student_enrolls as e')->leftJoin('semesters as s', 's.id', '=', 'e.semester_id')
                ->whereIn('e.status', [1, 2])
                ->orderBy('s.year')->orderBy('e.id')
                ->get(['e.student_id', 'e.session_id', 'e.program_id', 's.year as level'])
                ->each(function ($e) {
                    $this->enrolments[$e->session_id][$e->student_id] = $e;
                });
        }

        return $this->enrolments;
    }

    private function wanted(object $e): bool
    {
        return (!$this->level || (int) $e->level === $this->level)
            && (!$this->programme || (int) $e->program_id === $this->programme)
            && (!$this->faculty || (int) ($this->programmes[$e->program_id]->faculty_id ?? 0) === $this->faculty);
    }

    /** @return Collection one row for each student of the chosen year */
    public function students(): Collection
    {
        if ($this->people === null) {
            $of = array_filter($this->enrolments()[$this->year?->id] ?? [], fn ($e) => $this->wanted($e));
            $this->people = $this->studentRows(array_keys($of), $of, $this->isCurrent());
        }

        return $this->people;
    }

    /** Active students with no enrolment this year. Only asked of the whole school, this year. */
    public function notEnrolled(): Collection
    {
        if (!$this->isCurrent() || $this->faculty || $this->programme || $this->level) {
            return collect();
        }
        $in = $this->enrolments()[$this->year->id] ?? [];
        $ids = Student::where('status', '1')->pluck('id')->reject(fn ($id) => isset($in[$id]))->values()->all();
        $last = [];
        foreach ($this->years->reverse() as $y) {
            $last = array_intersect_key($this->enrolments()[$y->id] ?? [], array_flip($ids)) + $last;
        }

        return $this->studentRows($ids, $last, true);
    }

    private function studentRows(array $ids, array $enrolments, bool $activeOnly): Collection
    {
        $rows = collect();
        foreach (array_chunk($ids, 1000) as $some) {
            $rows = $rows->concat(DB::table('students')->whereIn('id', $some)->when($activeOnly, fn ($q) => $q->where('status', '1'))
                ->get(['id', 'student_id', 'first_name', 'last_name', 'gender', 'dob', 'religion', 'present_province', 'permanent_province', 'nationality', 'program_id']));
        }

        return $rows->map(function ($s) use ($enrolments) {
            $e = $enrolments[$s->id] ?? null;
            $programme = $this->programmes[$e->program_id ?? $s->program_id] ?? null;
            $level = $e && $e->level ? (int) $e->level : null;
            [$age, $band] = $this->age($s->dob, self::AGES, 13, 75);
            $religion = TypedNames::religion($s->religion, $this->religions);
            $region = TypedNames::region($s->present_province, $this->provinces);
            $home = TypedNames::region($s->permanent_province, $this->provinces);
            $nationality = TypedNames::nationality($s->nationality);
            $typed = fn ($v) => trim((string) ($this->provinces[$v] ?? $v));
            $year = $level ? __('Year :n', ['n' => $level]) : null;

            return (object) [
                'id' => $s->id, 'code' => $s->student_id, 'name' => trim($s->first_name . ' ' . $s->last_name), 'sex' => $this->sex($s->gender),
                'dob' => $s->dob, 'agenow' => $age, 'typed_region' => $typed($s->present_province), 'typed_home' => $typed($s->permanent_province),
                // group => [key, label, place in the order]
                'faculty' => $this->named($programme?->faculty_id, $this->faculties[$programme?->faculty_id] ?? null),
                'programme' => $this->named($programme?->id, $programme?->title),
                'level' => $this->named($level, $year, $level),
                'both' => $this->named(($programme->id ?? 0) . '-' . ($level ?? 0), $programme ? $programme->title . ', ' . ($year ?? __('year not known')) : null, $programme?->title . sprintf(' %03d', $level)),
                'age' => $band,
                'religion' => $this->named($religion ? TypedNames::religionKey($religion) : null, $religion),
                'region' => $this->place($region, $typed($s->present_province)),
                'home' => $this->place($home, $typed($s->permanent_province)),
                'nationality' => $this->named($nationality ? Str::slug($nationality) : null, $nationality),
            ];
        })->sortBy(fn ($s) => mb_strtolower($s->name))->values();
    }

    /** @return Collection one row for each active member of staff, as of today */
    public function staff(): Collection
    {
        return $this->staff ??= DB::table('users as u')->leftJoin('departments as d', 'd.id', '=', 'u.department_id')->leftJoin('designations as g', 'g.id', '=', 'u.designation_id')
            ->where('u.status', '1')
            ->get(['u.id', 'u.staff_id', 'u.first_name', 'u.last_name', 'u.gender', 'u.dob', 'u.contract_type', 'd.id as did', 'd.title as department', 'g.id as gid', 'g.title as designation'])
            ->map(function ($u) {
                [$age, $band] = $this->age($u->dob, self::STAFF_AGES, 16, 90, today());
                $contract = [1 => __('contract_type_full_time'), 2 => __('contract_type_part_time')][(int) $u->contract_type] ?? null;

                return (object) [
                    'id' => $u->id, 'code' => $u->staff_id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'sex' => $this->sex($u->gender),
                    'dob' => $u->dob, 'agenow' => $age,
                    'department' => $this->named($u->did, $u->department),
                    'designation' => $this->named($u->gid, $u->designation),
                    'contract' => $this->named($contract ? (int) $u->contract_type : null, $contract, (int) $u->contract_type),
                    'age' => $band,
                ];
            })->sortBy(fn ($u) => mb_strtolower($u->name))->values();
    }

    /** m, f, u (other or not filled in), total of some rows. */
    public static function count(Collection $rows): array
    {
        $by = $rows->countBy('sex');

        return ['m' => $by[1] ?? 0, 'f' => $by[2] ?? 0, 'u' => $by[0] ?? 0, 'total' => $rows->count()];
    }

    /**
     * One table: a line for each group. Groups with an order of their own (age,
     * year of study) keep it, the others go largest first; "not filled in" last.
     */
    public function table(Collection $rows, string $by): Collection
    {
        return $rows->groupBy(fn ($r) => $r->$by[0])
            ->map(fn ($some, $key) => ['key' => (string) $key, 'label' => $some[0]->$by[1], 'order' => $some[0]->$by[2]] + self::count($some))
            ->sort(fn ($a, $b) => [self::last($a['key']), $a['order'] ?? '', -$a['total'], $a['label']] <=> [self::last($b['key']), $b['order'] ?? '', -$b['total'], $b['label']])
            ->values();
    }

    private static function last(string $key): int
    {
        return ['none' => 2, 'unclear' => 1][$key] ?? 0;
    }

    /** The tables worth showing: a table of one line says nothing. */
    public function studentTables(): array
    {
        $tables = [];
        foreach (self::STUDENT_GROUPS as $by => $title) {
            $table = $this->table($this->students(), $by);
            if ($table->isEmpty() || (in_array($by, ['faculty', 'both', 'level'], true) && $table->count() < 2) || ($by === 'both' && $this->levels()->count() < 2)) {
                continue;
            }
            $tables[$by] = ['title' => __($title), 'rows' => $table];
        }

        return $tables;
    }

    public function staffTables(): array
    {
        $tables = [];
        foreach (self::STAFF_GROUPS as $by => $title) {
            $tables[$by] = ['title' => __($title), 'rows' => $this->table($this->staff(), $by)];
        }

        return $tables;
    }

    /** Every school year, with the same faculty, programme and year of study. */
    public function overTheYears(): Collection
    {
        $sex = DB::table('students')->pluck('gender', 'id');
        $active = DB::table('students')->where('status', '1')->pluck('id')->flip();

        return $this->years->map(function ($y) use ($sex, $active) {
            $rows = collect($this->enrolments()[$y->id] ?? [])
                ->filter(fn ($e) => $this->wanted($e) && $sex->has($e->student_id) && ((int) $y->current !== 1 || $active->has($e->student_id)))
                ->map(fn ($e) => (object) ['sex' => $this->sex($sex[$e->student_id])]);

            return ['key' => $y->id, 'label' => $y->title] + self::count($rows->values());
        })->filter(fn ($y) => $y['total'] > 0)->values();
    }

    public function check(string $which): Collection
    {
        return match ($which) {
            'sex' => $this->students()->where('sex', 0),
            'dob' => $this->students()->filter(fn ($s) => $s->age[0] === 'none'),
            'religion', 'nationality' => $this->students()->filter(fn ($s) => $s->$which[0] === 'none'),
            'region' => $this->students()->filter(fn ($s) => in_array($s->region[0], ['none', 'unclear'], true)),
            'notenrolled' => $this->notEnrolled(),
            default => collect(),
        };
    }

    /**
     * The people behind a figure.
     *
     * @return array{title: string, rows: Collection}|null null when nothing is called that
     */
    public function behind(string $of, ?string $by, ?string $is, ?string $sex): ?array
    {
        $groups = $of === 'staff' ? self::STAFF_GROUPS : self::STUDENT_GROUPS;
        $title = $of === 'staff' ? __('Staff') : __('Students');

        if ($by === 'check' && $of === 'students' && isset(self::CHECKS[$is])) {
            $rows = $this->check($is);
            $title = __(self::CHECKS[$is]);
        } else {
            $rows = $of === 'staff' ? $this->staff() : $this->students();
            if ($by !== null) {
                if (!isset($groups[$by])) {
                    return null;
                }
                $rows = $rows->filter(fn ($r) => (string) $r->$by[0] === (string) $is);
                $title .= ': ' . __($groups[$by]) . ', ' . ($rows->first()?->$by[1] ?? __('nobody'));
            }
        }
        if (in_array($sex, ['0', '1', '2'], true)) {
            $rows = $rows->where('sex', (int) $sex);
            $title .= ', ' . mb_strtolower(self::sexName((int) $sex));
        }

        return ['title' => $title, 'rows' => $rows->values()];
    }

    public static function sexName(int $sex): string
    {
        return [1 => __('gender_male'), 2 => __('gender_female')][$sex] ?? __('Other or not filled in');
    }

    private function sex($code): int
    {
        return in_array((int) $code, [1, 2], true) ? (int) $code : 0;
    }

    private function named($key, ?string $label, $order = null): array
    {
        return $label === null || trim($label) === '' ? ['none', __('Not filled in'), null] : [(string) $key, trim($label), $order];
    }

    private function place(?string $region, string $typed): array
    {
        return $region ? [Str::slug($region), $region, null]
            : ($typed === '' || $typed === '0' ? ['none', __('Not filled in'), null] : ['unclear', __('Not clear from what was typed'), null]);
    }

    /** @return array{0: ?int, 1: array} the age, and its band; an impossible age has neither */
    private function age(?string $dob, array $bands, int $youngest, int $oldest, ?Carbon $on = null): array
    {
        $none = [null, ['none', __('Missing or impossible date of birth'), null]];
        if (!$dob || str_starts_with($dob, '0000')) {
            return $none;
        }
        $born = Carbon::parse($dob);
        $on ??= $this->on;
        $age = $born->gt($on) ? -1 : (int) $born->diffInYears($on);
        if ($age < $youngest || $age > $oldest) {
            return $none;
        }
        foreach ($bands as $key => [$label, $from, $to]) {
            if ($age >= $from && $age <= $to) {
                return [$age, [$key, __($label), $key]];
            }
        }

        return $none;
    }
}
