<?php

namespace App\Services\Academic;

use App\Models\Grade;
use App\Models\Program;
use App\Models\Session;
use App\Models\SubjectMarking;
use App\Services\ResultContributionService;
use App\Services\StaffAssignmentService;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * How the students did: in the continuous assessment, in the final exam paper,
 * or in the whole result, before or after it is published.
 *
 * One student on one course is one row, and every figure (an average, a pass
 * rate, a rank, a lecturer's course, male against female) is counted from those
 * same rows, so a figure always equals the list behind it.
 *
 *  - Everything is a percentage. A CA of 24 out of 30 and one of 32 out of 40
 *    are both 80%, so programmes that weigh the parts differently compare.
 *  - Passed means what the transcript means by it: the rounded mark reaches the
 *    course's pass mark (50 unless the course says otherwise).
 *  - A whole result counts once the final exam has a mark or the student was
 *    recorded absent from it. Until then its total is only the CA.
 *  - Courses of one course group are one course.
 *
 * Read only. Who sees what: a programme head only their programmes
 * (StaffAssignmentService); marks not yet published only whoever checks results;
 * a lecturer who holds neither right only the courses they teach.
 */
class Performance
{
    public const STAGES = ['ca' => 'Continuous assessment', 'final' => 'Final exam paper', 'result' => 'Whole result'];
    public const PERIODS = ['1' => 'First semester', '2' => 'Second semester', 'y' => 'Both semesters', 'r1' => 'First semester resit', 'r2' => 'Second semester resit'];

    /** Any of these: sees the marks of the school (of their programmes, for a head). */
    public const SEES = ['results-summary-view', 'exam-publishing-view', 'senate-deliberation-view'];
    /** Any of these: sees them before they are published. */
    public const SEES_EARLY = ['exam-publishing-view', 'senate-deliberation-view', 'subject-marking', 'subject-result'];

    /** A figure about fewer than this many marks says nothing about a course or a group. */
    public const ENOUGH = 5;
    /** Courses a student needs before they are ranked: one good mark is not a best student. */
    public const RANK_COURSES = 3;

    public const STATUS = [
        'none' => 'No marks yet', 'part' => 'Some marks missing', 'in' => 'Marks in, to be submitted', 'submitted' => 'To be checked',
        'checked' => 'To be approved', 'approved' => 'To be published', 'published' => 'Published',
    ];

    public ?object $session = null;
    public string $period = '1';
    public string $stage = 'result';
    public ?int $faculty = null;
    public ?int $programme = null;
    public ?int $level = null;
    public ?string $sex = null;

    public bool $mine;
    public bool $early;

    /** @var int[]|null programmes this person may see; null = all */
    private ?array $scope;
    private ?Collection $available = null;
    private ?Collection $all = null;
    private array $memo = [];
    private static ?Collection $grades = null;

    public function __construct(array $q, private User $viewer)
    {
        $this->mine = !$viewer->canAny(self::SEES);
        $this->early = $this->mine || $viewer->canAny(self::SEES_EARLY);
        $free = StaffAssignmentService::isSuperAdmin($viewer->id)
            || (!StaffAssignmentService::hasAssignments($viewer->id) && !StaffAssignmentService::isHeadOfDepartment($viewer->id));
        // A lecturer's own courses are theirs whatever programme takes them.
        $this->scope = $free || $this->mine ? null : array_map('intval', StaffAssignmentService::getAccessibleProgramIds($viewer->id));

        $word = fn ($k) => is_string($q[$k] ?? null) || is_int($q[$k] ?? null) ? (string) $q[$k] : '';
        $held = $this->available();
        $year = (int) $word('year');
        $this->session = $held->firstWhere('session_id', $year)?->session ?? $held->first()?->session ?? Session::where('current', 1)->first();

        $here = $held->where('session_id', $this->session?->id);
        $period = $word('period');
        $this->period = isset(self::PERIODS[$period]) && $this->hasPeriod($period) ? $period : (string) ($here->first()?->period ?? '1');

        $now = $here->when($this->period !== 'y', fn ($c) => $c->where('period', $this->period));
        $stage = $word('stage');
        $this->stage = isset(self::STAGES[$stage]) ? $stage : ($now->sum('final') + $now->sum('old') > 0 || $now->sum('ca') == 0 ? 'result' : 'ca');

        $in = $word('in');
        if (preg_match('/^([fp])(\d+)$/', $in, $m)) {
            $m[1] === 'f' ? $this->faculty = (int) $m[2] : $this->programme = (int) $m[2];
        }
        $this->level = (int) $word('level') ?: null;
    }

    /* ── What there is to choose ─────────────────────────────────── */

    /** The school years and semesters that have marks, newest first: {session_id, session, period, ca, final, old}. */
    public function available(): Collection
    {
        if ($this->available) {
            return $this->available;
        }
        $typed = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->join('exam_types as t', 't.id', '=', 'x.exam_type_id')->whereIn('e.status', [1, 2])
            ->groupBy('e.session_id', 'm.semester_type', 'm.is_resit')
            ->selectRaw('e.session_id, m.semester_type, m.is_resit, sum(x.achieve_marks is not null and t.is_final = 0) as ca, sum(x.achieve_marks is not null and t.is_final = 1) as final, 0 as old')->get();
        $old = DB::table('subject_markings as k')->join('student_enrolls as e', 'e.id', '=', 'k.student_enroll_id')->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->where('k.source', SubjectMarking::SOURCE_MIGRATED)->whereIn('e.status', [1, 2])
            ->groupBy('e.session_id', 'm.semester_type', 'm.is_resit')
            ->selectRaw('e.session_id, m.semester_type, m.is_resit, 0 as ca, 0 as final, count(*) as old')->get();
        $sessions = Session::get()->keyBy('id');

        return $this->available = $typed->merge($old)->filter(fn ($r) => isset($sessions[$r->session_id]))
            ->groupBy(fn ($r) => $r->session_id . '|' . ($r->is_resit ? 'r' : '') . $r->semester_type)
            ->map(fn ($g) => (object) [
                'session_id' => (int) $g[0]->session_id, 'session' => $sessions[$g[0]->session_id],
                'period' => ($g[0]->is_resit ? 'r' : '') . $g[0]->semester_type,
                'ca' => (int) $g->sum('ca'), 'final' => (int) $g->sum('final'), 'old' => (int) $g->sum('old'),
            ])
            // a semester nobody has a mark in yet comes after the ones that have
            ->sort(fn ($a, $b) => ($b->ca + $b->final + $b->old > 0) <=> ($a->ca + $a->final + $a->old > 0)
                ?: strcmp((string) $b->session->start_date, (string) $a->session->start_date)
                ?: (str_starts_with($a->period, 'r') <=> str_starts_with($b->period, 'r'))
                ?: strcmp($b->period, $a->period))->values();
    }

    public function hasPeriod(string $period): bool
    {
        $here = $this->available()->where('session_id', $this->session?->id)->pluck('period');

        return $period === 'y' ? $here->contains('1') && $here->contains('2') : $here->contains($period);
    }

    /** @return Collection faculty id => programmes, for the "Faculty or programme" box */
    public function choices(): Collection
    {
        return Program::with('faculty:id,title')->where('status', '1')->when($this->scope !== null, fn ($q) => $q->whereIn('id', $this->scope))
            ->orderBy('title')->get(['id', 'title', 'faculty_id'])->groupBy('faculty_id');
    }

    public function link(array $change = []): array
    {
        return array_filter($change + [
            'year' => $this->session?->id, 'period' => $this->period, 'stage' => $this->stage,
            'in' => $this->faculty ? 'f' . $this->faculty : ($this->programme ? 'p' . $this->programme : null), 'level' => $this->level,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** The performance page for a class, from the screens that name a session, a semester and an exam type. */
    public static function url($session, $semester, $programme = null, $examType = null, $faculty = null): string
    {
        $m = DB::table('semesters')->where('id', (int) $semester)->first(['semester_type', 'is_resit', 'year']);
        $final = $examType ? DB::table('exam_types')->where('id', (int) $examType)->value('is_final') : null;

        return route('admin.performance.index', array_filter([
            'year' => (int) $session, 'period' => $m ? ($m->is_resit ? 'r' : '') . $m->semester_type : null, 'stage' => $final === null ? 'result' : ($final ? 'final' : 'ca'),
            'in' => (int) $programme ? 'p' . (int) $programme : ((int) $faculty ? 'f' . (int) $faculty : null), 'level' => (int) $programme && $m && !$m->is_resit ? $m->year : null,
        ]));
    }

    /** A student's name, leading to their page for whoever may open it: for the screens that list students of a semester. */
    public static function name(?string $name, $student, $programme, $session = null, $semester = null, ?int $most = null): HtmlString
    {
        static $may = [], $periods = null;
        $user = Auth::guard('web')->user();
        $text = e($most ? Str::limit((string) $name, $most) : (string) $name);
        if (!$student || !$user || !($may[$user->id] ??= $user->canAny(self::SEES))) {
            return new HtmlString($text);
        }
        $periods ??= DB::table('semesters')->get(['id', 'semester_type', 'is_resit'])->mapWithKeys(fn ($m) => [$m->id => ($m->is_resit ? 'r' : '') . $m->semester_type]);
        $url = route('admin.performance.student', array_filter(['student' => (int) $student, 'programme' => (int) $programme, 'year' => (int) $session, 'period' => $periods[(int) $semester] ?? null, 'stage' => $session ? 'result' : null]));

        return new HtmlString('<a href="' . e($url) . '" style="color:#1f5fa8" title="' . e(__('How :name is doing', ['name' => $name])) . '">' . $text . '</a>');
    }

    /** A course code, leading to the course's page for whoever may open it. */
    public static function courseLink(?string $code, $subject, $session, $semester): HtmlString
    {
        static $may = [];
        $user = Auth::guard('web')->user();
        if (!$subject || !$user || !($may[$user->id] ??= $user->canAny(self::SEES))) {
            return new HtmlString(e($code));
        }
        parse_str((string) parse_url(self::url($session, $semester), PHP_URL_QUERY), $q);

        return new HtmlString('<a href="' . e(route('admin.performance.course', ['course' => CourseGroups::key((int) $subject)] + $q)) . '" title="' . e(__('How :name went', ['name' => $code])) . '">' . e($code) . '</a>');
    }

    /** The last semester a student has marks in, for a link that names none: {year, period, programme}. */
    public static function lastOf(int $student, ?int $programme = null): array
    {
        $last = DB::table('student_enrolls as e')->join('semesters as m', 'm.id', '=', 'e.semester_id')->leftJoin('sessions as y', 'y.id', '=', 'e.session_id')->where('e.student_id', $student)->whereIn('e.status', [1, 2])
            ->when($programme, fn ($q) => $q->where('e.program_id', $programme))
            ->selectRaw('e.session_id, m.semester_type, m.is_resit, e.program_id, exists(select 1 from subject_markings k where k.student_enroll_id = e.id) as marked')
            ->orderByDesc('marked')->orderBy('m.is_resit')->orderByDesc('y.start_date')->orderByDesc('m.year')->orderByDesc('m.semester_type')->first();

        return $last ? ['year' => (int) $last->session_id, 'period' => ($last->is_resit ? 'r' : '') . $last->semester_type, 'programme' => (int) $last->program_id] : [];
    }

    public function isResit(): bool
    {
        return str_starts_with($this->period, 'r');
    }

    /** "First semester 2025/2026" */
    public function scopePeriod(): string
    {
        return __(self::PERIODS[$this->period]) . ' ' . $this->session?->title;
    }

    /** "First semester 2025/2026, Whole result, Nursing, Year 1" */
    public function scopeLine(): string
    {
        $where = $this->programme ? Program::whereKey($this->programme)->value('title')
            : ($this->faculty ? DB::table('faculties')->where('id', $this->faculty)->value('title') : ($this->mine ? __('the courses you teach') : ($this->scope === null ? __('the whole school') : __('your programmes'))));

        return implode(', ', array_filter([
            __(self::PERIODS[$this->period]) . ' ' . $this->session?->title, __(self::STAGES[$this->stage]), $where, $this->level ? __('Year :n', ['n' => $this->level]) : null,
        ]));
    }

    /* ── The rows ────────────────────────────────────────────────── */

    /** The rows of the chosen faculty, programme and year of study. */
    public function rows(): Collection
    {
        return $this->memo['rows'] ??= $this->everyRow()->filter(fn ($r) => (!$this->programme || $r->programme === $this->programme)
            && (!$this->faculty || $r->faculty === $this->faculty) && (!$this->level || $r->level === $this->level))->values();
    }

    /** Rows with a mark that this person may see. */
    public function marked(): Collection
    {
        return $this->memo['marked'] ??= $this->rows()->where('has', true)->values();
    }

    /** Marks that are in, but not shown to this person because they are not published. */
    public function held(): int
    {
        return $this->rows()->where('held', true)->count();
    }

    /** Every row this person may see in the period, whatever faculty or programme is chosen. */
    public function everyRow(): Collection
    {
        if ($this->all) {
            return $this->all;
        }
        if (!$this->session) {
            return $this->all = collect();
        }
        $types = $this->period === 'y' ? [1, 2] : [(int) substr($this->period, -1)];
        $semesters = DB::table('semesters')->whereIn('semester_type', $types)->where('is_resit', $this->isResit() ? 1 : 0)->get()->keyBy('id');
        if ($semesters->isEmpty()) {
            return $this->all = collect();
        }
        $of = fn ($q) => $q->where('e.session_id', $this->session->id)->whereIn('e.semester_id', $semesters->keys())->whereIn('e.status', [1, 2])
            ->when($this->scope !== null, fn ($w) => $w->whereIn('e.program_id', $this->scope ?: [0]));

        $enrols = $of(DB::table('student_enrolls as e'))->join('students as s', 's.id', '=', 'e.student_id')->join('programs as p', 'p.id', '=', 'e.program_id')
            ->get(['e.id', 'e.student_id', 'e.matricule', 'e.program_id', 'e.semester_id', 'e.section_id', 's.first_name', 's.last_name', 's.student_id as code', 's.gender', 's.status', 'p.title as programme', 'p.faculty_id'])->keyBy('id');
        $marks = $of(DB::table('subject_markings as k')->join('student_enrolls as e', 'e.id', '=', 'k.student_enroll_id'))
            ->get(['k.id', 'k.student_enroll_id as enrol', 'k.subject_id', 'k.total_marks', 'k.attendances', 'k.assignments', 'k.activities', 'k.workflow_state', 'k.source', 'k.state_changed_at'])
            ->keyBy(fn ($r) => $r->enrol . ':' . $r->subject_id);
        $pairs = $of(DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id'))
            ->get(['r.student_enroll_id as enrol', 'r.subject_id'])->merge($marks->values())->unique(fn ($r) => $r->enrol . ':' . $r->subject_id);
        $exams = $of(DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('exam_types as t', 't.id', '=', 'x.exam_type_id'))
            ->get(['x.id', 'x.student_enroll_id as enrol', 'x.subject_id', 'x.exam_type_id', 'x.attendance', 'x.marks', 'x.achieve_marks', 'x.contribution', 'x.marks_locked', 'x.updated_at', 't.is_final', 't.marks as type_marks'])
            ->groupBy(fn ($r) => $r->enrol . ':' . $r->subject_id);
        $steps = $of(DB::table('subject_marking_exam_states as z')->join('subject_markings as k', 'k.id', '=', 'z.subject_marking_id')->join('student_enrolls as e', 'e.id', '=', 'k.student_enroll_id')->join('exam_types as t', 't.id', '=', 'z.exam_type_id'))
            ->get(['z.subject_marking_id', 'z.exam_type_id', 'z.workflow_state', 'z.state_changed_at', 't.is_final'])->groupBy('subject_marking_id');
        $attended = $of(DB::table('student_attendances as a')->join('student_enrolls as e', 'e.id', '=', 'a.student_enroll_id'))->whereIn('a.attendance', [1, 2, 3])
            ->groupBy('a.student_enroll_id', 'a.subject_id')->selectRaw('a.student_enroll_id as enrol, a.subject_id, count(*) as held, sum(a.attendance in (1, 3)) as came')->get()
            ->keyBy(fn ($r) => $r->enrol . ':' . $r->subject_id);

        $ids = $pairs->pluck('subject_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        CourseGroups::load($ids);
        $subjects = DB::table('subjects')->whereIn('id', $ids)->get(['id', 'code', 'title', 'credit_hour', 'passing_marks', 'course_group_id'])->keyBy('id');
        $weights = $this->weights($pairs, $enrols, $ids);
        $teachers = $this->teachers($semesters);
        $names = [];
        foreach ($subjects as $s) {
            $names[CourseGroups::key((int) $s->id)][] = $s->code;
        }
        $names = array_map(fn ($codes) => collect($codes)->unique()->sort()->implode(', '), $names);
        $order = ['draft' => 0, 'submitted' => 1, 'checked' => 2, 'approved' => 3, 'published' => 4];

        $rows = collect();
        foreach ($pairs as $pair) {
            $e = $enrols[$pair->enrol] ?? null;
            $s = $subjects[$pair->subject_id] ?? null;
            if (!$e || !$s) {
                continue;
            }
            $id = $pair->enrol . ':' . $pair->subject_id;
            $k = $marks[$id] ?? null;
            $semester = $semesters[$e->semester_id];
            $key = CourseGroups::key((int) $s->id);
            $who = $this->teachersOf($teachers, $key, $e, (int) $semester->semester_type);
            if ($this->mine && !in_array((int) $this->viewer->id, $who, true)) {
                continue;
            }
            $old = $k && $k->source === SubjectMarking::SOURCE_MIGRATED;
            $sat = $exams[$id] ?? collect();
            $weight = $weights[$s->id . ':' . $e->program_id];
            $a = $attended[$id] ?? null;
            $r = (object) [
                'enrol' => (int) $e->id, 'student' => (int) $e->student_id, 'name' => trim($e->first_name . ' ' . $e->last_name), 'code' => $e->matricule ?: $e->code,
                'sex' => match ((int) $e->gender) { 1 => 'm', 2 => 'f', default => 'u' }, 'active' => (int) $e->status === 1,
                'programme' => (int) $e->program_id, 'programme_name' => $e->programme, 'faculty' => (int) $e->faculty_id, 'level' => (int) $semester->year ?: 1,
                'semester' => (int) $e->semester_id, 'type' => (int) $semester->semester_type, 'section' => (int) $e->section_id,
                'course' => $key, 'subject' => (int) $s->id, 'course_code' => $s->code, 'course_codes' => $names[$key], 'course_title' => $s->title, 'credit' => (float) $s->credit_hour,
                'pass_at' => (float) ($s->passing_marks ?: 50), 'marking' => $k?->id, 'old' => $old, 'teachers' => $who,
                'attended' => $a && $a->held ? (int) round($a->came / $a->held * 100) : null,
                'ca' => $this->part($sat->where('is_final', 0)), 'final' => $this->part($sat->where('is_final', 1)),
                'total' => $k ? (float) $k->total_marks : null, 'exams' => $sat->pluck('id', 'exam_type_id')->all(),
            ];
            $r->ca_out_of = $sat->where('is_final', 0)->sum(fn ($x) => (float) $x->marks ?: (float) $x->type_marks);
            $r->ca_mark = $r->ca->mark;
            // counted in the total next to the CA and the final
            $r->for_classes = (float) $k?->attendances;
            $r->for_other = (float) $k?->assignments + (float) $k?->activities;
            $r->final_out_of = $sat->where('is_final', 1)->sum(fn ($x) => (float) $x->marks ?: (float) $x->type_marks);
            $r->final_mark = $r->final->mark;
            $r->locked = $sat->filter(fn ($x) => $this->stage === 'result' || (bool) $x->is_final === ($this->stage === 'final'))->contains(fn ($x) => (int) $x->marks_locked === 1);
            $r->need = $this->needed($r, $k, $weight);

            $state = $k ? ($steps[$k->id] ?? collect()) : collect();
            $partStep = function (int $final) use ($state, $order, $k, $sat) {
                $own = $state->where('is_final', $final);
                if ($own->isEmpty()) {
                    return $k && $sat->isEmpty() ? $order[$k->workflow_state] ?? 0 : 0;
                }

                return $own->min(fn ($z) => $order[$z->workflow_state] ?? 0);
            };
            $r->ca_step = $old ? 4 : $partStep(0);
            $r->final_step = $old ? 4 : $partStep(1);
            $r->result_step = $k ? ($order[$k->workflow_state] ?? 0) : 0;

            // the chosen stage
            [$r->expected, $value, $r->absent, $r->step] = match ($this->stage) {
                'ca' => [!$old && $weight['ca'] > 0, $r->ca->percent, false, $r->ca_step],
                'final' => [!$old && $weight['final'] > 0 && !$r->final->absent, $r->final->percent, $r->final->absent, $r->final_step],
                default => [true, $this->ready($r, $weight) ? $r->total : null, $r->final->absent, $r->result_step],
            };
            // changed since the step it stands at was reached (a mark unlocked and typed again after the check)
            $since = $state->filter(fn ($z) => $this->stage === 'result' || (bool) $z->is_final === ($this->stage === 'final'))->max('state_changed_at');
            $r->changed_after = $r->step >= 1 && $r->step <= 3 && $since
                && $sat->contains(fn ($x) => $x->achieve_marks !== null && $x->updated_at > $since && ($this->stage === 'result' || (bool) $x->is_final === ($this->stage === 'final')));

            $r->held = $value !== null && $r->step < 4 && !$this->early;
            $r->has = $value !== null && !$r->held;
            $r->mark = $r->has ? round($value, 2) : null;
            $r->passed = $r->has ? round($value) >= $r->pass_at : null;
            // out with a part nobody marked: no mark typed, no absence recorded (the rule of UnfilledMarks)
            $r->empty = $r->has && $r->step === 4 && !$old && ($weight['ca'] > 0 && $this->unmarked($sat->where('is_final', 0)) || $weight['final'] > 0 && $this->unmarked($sat->where('is_final', 1)));
            $rows->push($r);
        }

        return $this->all = $rows;
    }

    /** One part (all CA types together, or the final): the mark, its percentage, and whether the student was absent. */
    private function part(Collection $exams): object
    {
        $given = $exams->filter(fn ($x) => (int) $x->attendance === 1 && $x->achieve_marks !== null);
        $outOf = $given->sum(fn ($x) => (float) $x->marks ?: (float) $x->type_marks);

        return (object) [
            'mark' => $given->isEmpty() ? null : round($given->sum(fn ($x) => (float) $x->achieve_marks), 2),
            'percent' => $given->isEmpty() || $outOf <= 0 ? null : round($given->sum(fn ($x) => (float) $x->achieve_marks) / $outOf * 100, 2),
            'absent' => $given->isEmpty() && $exams->isNotEmpty() && $exams->every(fn ($x) => (int) $x->attendance === 2),
        ];
    }

    private function unmarked(Collection $exams): bool
    {
        // by exam type: an empty second row beside the mark is not a missing mark
        return $exams->isEmpty() ? !$this->isResit()
            : $exams->groupBy('exam_type_id')->contains(fn ($of) => !$of->contains(fn ($x) => $x->achieve_marks !== null || (int) $x->attendance === 2));
    }

    private function ready(object $r, array $weight): bool
    {
        if ($r->old || $r->total === null) {
            return $r->old;
        }

        return $r->result_step === 4 || $r->final->percent !== null || $r->final->absent || $weight['final'] <= 0 && $r->ca->percent !== null;
    }

    /** Percentage of the final paper this student needs for a pass, while the final has no mark yet. Over 100: no longer possible. */
    private function needed(object $r, ?object $k, array $weight): ?float
    {
        if (!$weight['rule'] || $r->old || $r->ca->percent === null || $r->final->percent !== null || $r->final->absent || $weight['final'] <= 0) {
            return null;
        }
        // the transcript rounds, so half a mark under is a pass
        $short = $r->pass_at - 0.5 - $r->ca->percent / 100 * $weight['ca'] - (float) $k?->attendances - (float) $k?->assignments - (float) $k?->activities;

        return max(0, round($short / $weight['final'] * 100, 1));
    }

    /** @return array<string, array{ca: float, final: float}> "subject:programme" => what each part counts for */
    private function weights(Collection $pairs, Collection $enrols, array $subjectIds): array
    {
        $rules = ResultContributionService::versionsMany($subjectIds);
        $final = DB::table('exam_types')->pluck('is_final', 'id');
        $out = [];
        foreach ($pairs as $p) {
            $programme = $enrols[$p->enrol]->program_id ?? null;
            $key = $p->subject_id . ':' . $programme;
            if (!$programme || isset($out[$key])) {
                continue;
            }
            $rule = ResultContributionService::resolve((int) $p->subject_id, (int) $programme, (int) $this->session->id, $rules[$p->subject_id] ?? collect());
            // without a rule both parts are still owed
            $of = fn (int $is) => !$rule || $rule['exams']->isEmpty() ? 1.0 : (float) $rule['exams']->filter(fn ($c, $type) => (int) ($final[$type] ?? 0) === $is)->sum(fn ($c) => (float) $c->contribution);
            $out[$key] = ['ca' => $of(0), 'final' => $of(1), 'rule' => (bool) $rule];
        }

        return $out;
    }

    /** Who teaches what this year. A resit has no classes of its own: its lecturers are the ones of the semester it repeats. */
    private function teachers(Collection $semesters): Collection
    {
        $rows = DB::table('class_routines as c')->join('semesters as m', 'm.id', '=', 'c.semester_id')
            ->where('c.session_id', $this->session->id)->where('c.status', 1)->where('m.is_resit', 0)->whereNotNull('c.teacher_id')
            ->whereIn('m.semester_type', $semesters->pluck('semester_type')->unique())
            ->distinct()->get(['c.subject_id', 'c.teacher_id', 'c.program_id', 'c.semester_id', 'c.section_id', 'm.semester_type']);
        CourseGroups::load($rows->pluck('subject_id')->all());

        return $rows->groupBy(fn ($c) => CourseGroups::key((int) $c->subject_id) . '|' . $c->semester_type);
    }

    /** @return int[] the class's own lecturers; for a student in none of the classes, everybody who teaches the course */
    private function teachersOf(Collection $teachers, string $key, object $e, int $type): array
    {
        $classes = $teachers[$key . '|' . $type] ?? collect();
        $id = $e->program_id . ':' . $e->semester_id;
        $cache = 't' . $key . '|' . $type . '|' . $id . ':' . $e->section_id;

        return $this->memo[$cache] ??= (function () use ($classes, $id, $e) {
            $own = $classes->filter(fn ($c) => $c->program_id . ':' . $c->semester_id === $id);
            $section = $own->where('section_id', $e->section_id);

            return ($section->isNotEmpty() ? $section : ($own->isNotEmpty() ? $own : $classes))->pluck('teacher_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        })();
    }

    /* ── Figures ─────────────────────────────────────────────────── */

    /** @return array{n:int, students:int, avg:?float, passed:int, failed:int, rate:?int, high:?float, low:?float, spread:?float} */
    public static function measure(Collection $rows): array
    {
        $rows = $rows->where('has', true);
        $n = $rows->count();
        $avg = $n ? $rows->avg('mark') : null;
        $passed = $rows->where('passed', true)->count();

        return [
            'n' => $n, 'students' => $rows->unique('student')->count(), 'avg' => $n ? round($avg, 1) : null,
            'passed' => $passed, 'failed' => $n - $passed, 'rate' => $n ? (int) round($passed / $n * 100) : null,
            'high' => $n ? round($rows->max('mark'), 1) : null, 'low' => $n ? round($rows->min('mark'), 1) : null,
            'spread' => $n > 1 ? round(sqrt($rows->avg(fn ($r) => ($r->mark - $avg) ** 2)), 1) : null,
        ];
    }

    /** measure(), and the same for male and female students. */
    public static function bySex(Collection $rows): array
    {
        return self::measure($rows) + ['m' => self::measure($rows->where('sex', 'm')), 'f' => self::measure($rows->where('sex', 'f'))];
    }

    public function totals(): array
    {
        return $this->memo['totals'] ??= self::bySex($this->marked()) + ['expected' => $this->rows()->where('expected', true)->count(), 'courses' => $this->marked()->unique('course')->count()];
    }

    /**
     * Each student on each programme: average, GPA (whole results), courses
     * failed, places, and the same student one semester before.
     */
    public function students(): Collection
    {
        return $this->memo['students'] ??= $this->place($this->rows()->groupBy(fn ($r) => $r->student . ':' . $r->programme)->map(fn ($own) => $this->student($own)));
    }

    /**
     * Where each course of these students stands today (published results only):
     * student key => subject id => CourseStates' row.
     *
     * @return array<string, Collection<int, object>>
     */
    public function states(): array
    {
        return $this->memo['states'] ??= (function () {
            $students = $this->students();
            $of = app(CourseStates::class)->forEnrolments($students->pluck('enrol'));

            return $students->mapWithKeys(fn ($s) => [$s->key => $of[$s->enrol] ?? collect()])->all();
        })();
    }

    /** What a row's CA, final and result cells show; a part not published yet only to whoever checks the results. */
    public function cells(object $r): object
    {
        $n = fn ($v) => $v === null ? '–' : rtrim(rtrim(number_format($v, 2), '0'), '.');
        $ca = $this->early || $r->ca_step === 4;
        $final = $this->early || $r->final_step === 4;
        $total = ($this->early || $r->result_step === 4) && ($r->old || $r->final_mark !== null || $r->final->absent || $r->result_step === 4) ? $r->total : null;

        return (object) [
            'ca' => $ca && $r->ca_mark !== null ? $n($r->ca_mark) . '/' . $n($r->ca_out_of) : '–', 'ca_v' => $ca ? $r->ca->percent ?? -1 : -1,
            'final' => !$final ? '–' : ($r->final->absent ? __('Absent') : ($r->final_mark !== null ? $n($r->final_mark) . '/' . $n($r->final_out_of) : '–')), 'final_v' => $final ? $r->final->percent ?? -1 : -1,
            'total' => $total, 'said' => $total === null ? '–' : $n($total) . '%', 'grade' => self::grade($total)?->title, 'failed' => $total !== null && round($total) < $r->pass_at,
            'need' => !$ca || $r->need === null ? null : $r->need,
        ];
    }

    private function student(Collection $own): object
    {
        $r = $own->last();
        $in = $own->where('has', true);
        $credits = $in->sum(fn ($x) => $x->credit ?: 1);
        $failed = $in->where('passed', false);
        $points = $earned = $graded = 0.0;
        foreach ($this->stage === 'result' ? $in : [] as $x) {
            if ($grade = self::grade($x->mark)) {
                $points += (float) $grade->point * $x->credit;
                $graded += $x->credit;
            }
        }
        $heard = $own->whereNotNull('attended');

        return (object) [
            'id' => $r->student, 'key' => $r->student . ':' . $r->programme, 'enrol' => $r->enrol, 'name' => $r->name, 'code' => $r->code, 'sex' => $r->sex, 'active' => $r->active,
            'programme' => $r->programme, 'programme_name' => $r->programme_name, 'faculty' => $r->faculty, 'level' => $own->max('level'),
            'courses' => $own->where('expected', true)->count(), 'in' => $in->count(), 'passed' => $in->where('passed', true)->count(), 'failed' => $failed->count(),
            'failed_codes' => $failed->sortBy('mark')->pluck('course_code')->values()->all(),
            'credits' => $in->sum('credit'), 'credits_failed' => $failed->sum('credit'),
            'avg' => $credits ? round($in->sum(fn ($x) => $x->mark * ($x->credit ?: 1)) / $credits, 1) : null,
            'gpa' => $graded ? round($points / $graded, 2) : null,
            'best' => $in->max('mark'), 'worst' => $in->min('mark'), 'absent' => $own->where('absent', true)->count(),
            'attended' => $heard->isEmpty() ? null : (int) round($heard->avg('attended')),
            'lost' => $own->filter(fn ($x) => $x->need !== null && $x->need > 100)->pluck('course_code')->values()->all(),
            'hard' => $own->filter(fn ($x) => $x->need !== null && $x->need > 70 && $x->need <= 100)->pluck('course_code')->values()->all(),
            'rank' => null, 'of' => null, 'class_rank' => null, 'class_of' => null, 'before' => null, 'change' => null,
        ];
    }

    /** Ranked by GPA then average (a whole result) or by average; equal figures share a place. */
    private function place(Collection $students): Collection
    {
        if (!$this->isResit() && !$this->mine) {
            $can = $students->filter(fn ($s) => $s->in >= max(self::RANK_COURSES, (int) ceil($s->courses * 0.75)));
            $figure = fn ($s) => sprintf('%08.2f|%06.1f', $this->stage === 'result' ? $s->gpa : 0, $s->avg);
            $rank = function (Collection $group, string $place, string $of) use ($figure) {
                $at = $last = null;
                foreach ($group->sortByDesc($figure)->values() as $i => $s) {
                    $at = $figure($s) === $last ? $at : $i + 1;
                    $last = $figure($s);
                    $s->$place = $at;
                    $s->$of = $group->count();
                }
            };
            $rank($can, 'rank', 'of');
            // the class is the programme and year of study, whatever is chosen above
            $can->groupBy(fn ($s) => $s->programme . ':' . $s->level)->each(fn ($class) => $rank($class, 'class_rank', 'class_of'));
        }
        if ($before = $this->before()) {
            $then = $before->everyRow()->where('has', true)->groupBy('student');
            foreach ($students as $s) {
                $was = $then[$s->id] ?? null;
                if ($was && $s->avg !== null && $was->count() >= self::RANK_COURSES && $s->in >= self::RANK_COURSES) {
                    $credits = $was->sum(fn ($x) => $x->credit ?: 1);
                    $s->before = round($was->sum(fn ($x) => $x->mark * ($x->credit ?: 1)) / $credits, 1);
                    $s->change = round($s->avg - $s->before, 1);
                }
            }
        }

        return $students->sortBy(fn ($s) => sprintf('%05d|%09.2f|%s', $s->rank ?? 99999, 1000 - ($s->avg ?? 0), $s->name))->values();
    }

    /** The semester before this one, at the same stage: what a student or the school is compared with. */
    public function before(): ?self
    {
        if (array_key_exists('before', $this->memo)) {
            return $this->memo['before'];
        }
        $normal = $this->available()->filter(fn ($a) => !str_starts_with($a->period, 'r') && $a->ca + $a->final + $a->old > 0)
            ->sortBy(fn ($a) => $a->session->start_date . $a->period)->values();
        $at = $normal->search(fn ($a) => $a->session_id === (int) $this->session?->id && $a->period === $this->period);
        $was = $at !== false && $at > 0 ? $normal[$at - 1] : null;

        return $this->memo['before'] = $was ? new self($this->link(['year' => $was->session_id, 'period' => $was->period]), $this->viewer) : null;
    }

    /** Each semester that has marks, oldest first: how the school did over time. */
    public function overTime(): Collection
    {
        return $this->available()->filter(fn ($a) => !str_starts_with($a->period, 'r') && $a->ca + $a->final + $a->old > 0)
            ->sortBy(fn ($a) => $a->session->start_date . $a->period)->take(-8)
            ->map(function ($a) {
                $now = $a->session_id === (int) $this->session->id && $a->period === $this->period;
                $p = $now ? $this : new self($this->link(['year' => $a->session_id, 'period' => $a->period]), $this->viewer);

                return ['label' => __(self::PERIODS[$a->period]) . ' ' . $a->session->title, 'now' => $now, 'link' => $this->link(['year' => $a->session_id, 'period' => $a->period])] + self::bySex($p->marked());
            })->filter(fn ($t) => $t['n'] > 0)->values();
    }

    /**
     * Each course: its figures, where its marks stand, who teaches it, and how
     * the same students do in their other courses. That last comparison is the
     * fair one: 45% from a class that averages 44% elsewhere is not the course.
     */
    public function courses(): Collection
    {
        return $this->memo['courses'] ??= (function () {
            $elsewhere = $this->elsewhere();
            $users = $this->names();

            return $this->rows()->groupBy('course')->map(function ($own) use ($elsewhere, $users) {
                $r = $own->first();
                $owed = $own->where('expected', true);
                $in = $own->filter(fn ($x) => $x->has || $x->held);
                $step = $in->isEmpty() ? 0 : $in->min('step');
                $missing = $owed->filter(fn ($x) => !$x->has && !$x->held && !$x->absent);
                $gap = $own->filter(fn ($x) => $x->has && isset($elsewhere[$x->enrol . ':' . $x->subject]))->map(fn ($x) => $x->mark - $elsewhere[$x->enrol . ':' . $x->subject]);
                $both = $own->filter(fn ($x) => ($x->has || $this->early) && $x->ca->percent !== null && $x->final->percent !== null);

                return (object) (self::bySex($own) + [
                    'key' => $r->course, 'subject' => $r->subject, 'code' => $r->course_codes, 'title' => $r->course_title, 'credit' => $r->credit,
                    'programmes' => $own->pluck('programme_name')->unique()->sort()->values()->all(), 'levels' => $own->pluck('level')->unique()->sort()->values()->all(),
                    'registered' => $own->count(), 'expected' => $owed->count(), 'missing' => $missing->values(), 'absent' => $own->where('absent', true)->count(),
                    'status' => $in->isEmpty() ? ($owed->isEmpty() ? 'published' : 'none') : ($step === 4 ? 'published' : ($missing->isNotEmpty() ? 'part' : ['in', 'submitted', 'checked', 'approved'][$step])),
                    'step' => $step, 'teachers' => $own->pluck('teachers')->flatten()->unique()->map(fn ($id) => $users[$id] ?? null)->filter()->values()->all(),
                    // how far these students' marks here are from their marks elsewhere
                    'against' => $gap->count() >= self::ENOUGH ? round($gap->avg(), 1) : null,
                    'ca_avg' => $both->count() >= self::ENOUGH ? round($both->avg(fn ($x) => $x->ca->percent), 1) : null,
                    'final_avg' => $both->count() >= self::ENOUGH ? round($both->avg(fn ($x) => $x->final->percent), 1) : null,
                    'changed_after' => $own->where('changed_after', true)->count(),
                    'attended' => $own->whereNotNull('attended')->isEmpty() ? null : (int) round($own->whereNotNull('attended')->avg('attended')),
                ]);
            })->filter(fn ($c) => $c->expected > 0 || $c->n > 0)->sortBy('code')->values();
        })();
    }

    /** Each lecturer with a course here: their students' figures, and their sheets that are not in. */
    public function lecturers(): Collection
    {
        return $this->memo['lecturers'] ??= (function () {
            $elsewhere = $this->elsewhere();
            $users = $this->names();
            $own = [];
            foreach ($this->rows() as $r) {
                foreach ($r->teachers as $id) {
                    $own[$id][] = $r;
                }
            }

            return collect($own)->map(function ($rows, $id) use ($elsewhere, $users) {
                $rows = collect($rows);
                $gap = $rows->filter(fn ($x) => $x->has && isset($elsewhere[$x->enrol . ':' . $x->subject]))->map(fn ($x) => $x->mark - $elsewhere[$x->enrol . ':' . $x->subject]);
                $courses = $rows->groupBy('course')->map(fn ($c) => (object) (self::measure($c) + [
                    'key' => $c[0]->course, 'code' => $c[0]->course_codes, 'title' => $c[0]->course_title,
                    'missing' => $c->filter(fn ($x) => $x->expected && !$x->has && !$x->held && !$x->absent)->count(),
                ]))->sortBy('code')->values();

                return (object) (self::measure($rows) + [
                    'id' => (int) $id, 'name' => $users[$id]['name'] ?? __('Former staff'), 'active' => $users[$id]['active'] ?? false, 'courses' => $courses,
                    'waiting' => $courses->where('missing', '>', 0)->values(), 'against' => $gap->count() >= self::ENOUGH ? round($gap->avg(), 1) : null,
                    'attended' => $rows->whereNotNull('attended')->isEmpty() ? null : (int) round($rows->whereNotNull('attended')->avg('attended')),
                ]);
            })->sortBy('name')->values();
        })();
    }

    /** Figures of a group of rows for each value of $by ('programme', 'level', 'faculty', 'class'). */
    public function groups(string $by): Collection
    {
        $faculties = $by === 'faculty' ? DB::table('faculties')->pluck('title', 'id') : collect();
        [$key, $label] = match ($by) {
            'level' => [fn ($r) => $r->level, fn ($r) => __('Year :n', ['n' => $r->level])],
            'faculty' => [fn ($r) => $r->faculty, fn ($r) => $faculties[$r->faculty] ?? __('No faculty')],
            'class' => [fn ($r) => $r->programme . ':' . $r->level, fn ($r) => $r->programme_name . ', ' . __('Year :n', ['n' => $r->level])],
            default => [fn ($r) => $r->programme, fn ($r) => $r->programme_name],
        };

        return $this->marked()->groupBy($key)->map(fn ($own, $k) => ['key' => $k, 'label' => $label($own->first())] + self::bySex($own))->sortBy('label')->values();
    }

    /** The marks spread over the grading table (whole results) or over tens: {label, m, f, u, total}. */
    public function spread(?Collection $rows = null): Collection
    {
        $rows ??= $this->marked();
        $count = fn ($own) => ['m' => $own->where('sex', 'm')->count(), 'f' => $own->where('sex', 'f')->count(), 'u' => $own->where('sex', 'u')->count(), 'total' => $own->count()];
        if ($this->stage === 'result') {
            $own = $rows->groupBy(fn ($r) => self::grade($r->mark)?->id);

            return self::grades()->map(fn ($g) => ['label' => $g->title, 'said' => floor($g->min_mark) . ' – ' . floor($g->max_mark)] + $count($own[$g->id] ?? collect()))->values();
        }

        return collect(range(9, 0))->map(fn ($t) => ['label' => $t === 9 ? '90 – 100' : ($t * 10) . ' – ' . ($t * 10 + 9), 'said' => '']
            + $count($rows->filter(fn ($r) => min(9, intdiv((int) round($r->mark), 10)) === $t)));
    }

    /** How many courses stand at each step. */
    public function pipeline(): array
    {
        $at = $this->courses()->countBy('status');

        return collect(self::STATUS)->map(fn ($label, $k) => $at[$k] ?? 0)->all();
    }

    /** "enrol:subject" => this student's average in their other courses, when they have at least two others */
    public function elsewhere(): array
    {
        return $this->memo['elsewhere'] ??= $this->mine ? [] : $this->everyRow()->where('has', true)->groupBy(fn ($r) => $r->student . ':' . $r->programme)
            ->filter(fn ($own) => $own->count() >= 3)
            ->flatMap(fn ($own) => $own->mapWithKeys(fn ($r) => [$r->enrol . ':' . $r->subject => ($own->sum('mark') - $r->mark) / ($own->count() - 1)]))->all();
    }

    /** @return array<int, array{id:int, name:string, active:bool}> */
    private function names(): array
    {
        return $this->memo['names'] ??= User::whereIn('id', $this->everyRow()->pluck('teachers')->flatten()->unique())->get(['id', 'first_name', 'last_name', 'status'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => ['id' => (int) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'active' => (string) $u->status === '1']])->all();
    }

    public static function grades(): Collection
    {
        return self::$grades ??= Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
    }

    /** As the transcript grades: the rounded mark on the grading table. */
    public static function grade(?float $mark): ?object
    {
        return $mark === null ? null : self::grades()->first(fn ($g) => round($mark) >= (float) $g->min_mark && round($mark) <= (float) $g->max_mark);
    }

    public static function sexName(string $sex): string
    {
        return match ($sex) { 'm' => __('gender_male'), 'f' => __('gender_female'), default => __('Not filled in') };
    }
}
