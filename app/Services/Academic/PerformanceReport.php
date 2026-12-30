<?php

namespace App\Services\Academic;

/**
 * The performance page as a report: the same sections for the printed copy and
 * the workbook, so the two cannot differ. The printed one keeps to what a
 * meeting reads; the workbook has everybody.
 */
class PerformanceReport
{
    public function __construct(private Performance $of)
    {
    }

    private static function section(string $title, array $head, $rows, array $right = [], ?string $note = null): array
    {
        return ['title' => $title, 'note' => $note, 'head' => $head, 'rows' => collect($rows)->map(fn ($r) => array_values($r))->values()->all(), 'right' => $right];
    }

    private static function percent($v): string
    {
        return $v === null ? '' : $v . '%';
    }

    /** One of the lists of the "Students" tab, as it stands on the screen. */
    public function listed(string $list, ?string $sex): ?array
    {
        $lists = (new PerformanceFindings($this->of))->lists();
        if (!isset($lists[$list])) {
            return null;
        }
        [$title, $own] = $lists[$list];
        $own = ($sex ? $own->where('sex', $sex) : $own)->values();
        $result = $this->of->stage === 'result';
        $why = match (true) {
            $list === 'help' => __('Why'),
            in_array($list, ['carry', 'resit', 'cleared'], true) => __('Courses'),
            default => __('Courses failed'),
        };
        $about = fn ($s) => $list === 'help' ? implode(', ', $s->reasons)
            : (isset($s->standing) ? $s->standing->groupBy('said')->map(fn ($g, $said) => ($said ? $said . ': ' : '') . $g->pluck('code')->implode(', '))->implode('. ') : implode(', ', $s->failed_codes));

        return ['title' => $title . ($sex ? ', ' . Performance::sexName($sex) : ''), 'sections' => [self::section(
            trans_choice('{0} Nobody is on this list.|{1} 1 student|[2,*] :count students', $own->count(), ['count' => $own->count()]),
            [__('No.'), __('Name'), __('Matricule'), __('Sex'), __('Class'), __('Average'), $result ? __('GPA') : __('Passed'), __('Place'), $why],
            $own->map(fn ($s, $i) => [$i + 1, $s->name, $s->code, Performance::sexName($s->sex), $s->programme_name . ', ' . __('Year :n', ['n' => $s->level]), self::percent($s->avg),
                $result ? ($s->gpa === null ? '' : number_format($s->gpa, 2)) : $s->passed . '/' . $s->in, $s->rank ?? '', $about($s)]), [0, 5, 6, 7])]];
    }

    /** One course: its figures, what needs attention, and the class with its marks. */
    public function course(string $key): ?array
    {
        $of = $this->of;
        $c = $of->courses()->firstWhere('key', $key);
        if (!$c) {
            return null;
        }
        $rows = $of->everyRow()->where('course', $key)->sortBy('name')->values();
        $side = fn (string $label, array $m) => [$label, $m['students'], self::percent($m['avg']), self::percent($m['rate']), $m['failed'], self::percent($m['high']), self::percent($m['low'])];
        $lines = (new PerformanceFindings($of))->all()->flatMap(fn ($f) => $f['lines']->where('course', $key)->map(fn ($l) => [$f['title'], $l['text'], $f['about']]));
        $result = $of->stage === 'result';
        $sections = [self::section(__('Summary'), ['', __('Students'), __('Average'), __('Passed'), __('Not passed'), __('Highest'), __('Lowest')],
            [$side(__('All'), (array) $c), $side(__('gender_male'), $c->m), $side(__('gender_female'), $c->f)], range(1, 6),
            __(':n of :all marks are in. Lecturer: :who.', ['n' => $c->n, 'all' => max($c->expected, $c->n), 'who' => collect($c->teachers)->pluck('name')->implode(', ') ?: '–']))];
        if ($lines->isNotEmpty()) {
            $sections[] = self::section(__('What needs attention'), [__('Found'), __('Where'), __('What it means')], $lines);
        }
        if ($c->n) {
            $sections[] = self::section($result ? __('Grades') : __('How the marks are spread'), [$result ? __('Grade') : __('Mark'), __('gender_male'), __('gender_female'), __('Total')],
                $of->spread($rows->where('has', true))->map(fn ($g) => [$g['label'] . ($g['said'] ? ' (' . $g['said'] . ')' : ''), $g['m'], $g['f'], $g['total']]), [1, 2, 3]);
        }
        $sections[] = self::section(__('The class'), [__('No.'), __('Name'), __('Matricule'), __('Sex'), __('Class'), __('CA'), __('Final'), __('Result'), __('Grade'), __('Classes attended')], $rows->map(function ($r, $i) use ($of) {
            $x = $of->cells($r);

            return [$i + 1, $r->name, $r->code, Performance::sexName($r->sex), $r->programme_name . ', ' . __('Year :n', ['n' => $r->level]), $x->ca, $x->final, $x->said, $x->grade ?? '', self::percent($r->attended)];
        }), [0, 5, 6, 7, 9]);

        return ['title' => $c->code . ' ' . $c->title, 'sections' => $sections];
    }

    /** One student: the period's marks, every course of the programme and where it stands, and each semester. */
    public function student(object $s, $rows, array $whole, $semesters, ?object $risk): array
    {
        $of = $this->of;
        $n = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
        $gpa = fn ($v) => $v === null ? '–' : number_format($v, 2);
        $sections = [self::section(__('In short'), ['', ''], array_filter([
            [__('Matricule'), $s->code], [__('Programme'), $s->programme_name . ', ' . __('Year :n', ['n' => $s->level])],
            [__('Average of the period'), self::percent($s->avg) ?: '–'], $of->stage === 'result' ? [__('GPA of the period'), $gpa($s->gpa)] : null,
            [__('GPA of the whole programme'), $gpa($whole['cgpa'])],
            $s->rank ? [__('Place'), __(':c of :m in the class, :n of :all here', ['c' => $s->class_rank, 'm' => $s->class_of, 'n' => $s->rank, 'all' => $s->of])] : null,
            [__('Credits passed so far'), $n($whole['credits_passed'])],
            [__('Courses carried over'), $whole['owed'] . ($whole['owed'] ? ' (' . __(':n credits', ['n' => $n($whole['credits_owed'])]) . ')' : '')],
            [__('Waiting for a resit'), $whole['waiting']], [__('Classes attended'), self::percent($s->attended) ?: '–'], $risk ? [__('Needs attention'), implode(', ', $risk->reasons)] : null,
        ]))];
        $sections[] = self::section($of->scopePeriod(), [__('Course'), __('Title'), __('Credits'), __('CA'), __('Final'), __('Result'), __('Grade'), __('Classes attended'), __('Today')], $rows->map(function ($r) use ($of, $whole) {
            $x = $of->cells($r);
            $c = $whole['courses'][$r->subject] ?? null;

            return [$r->course_code, $r->course_title, (float) $r->credit, $x->ca, $x->final, $x->said, $x->grade ?? '', self::percent($r->attended), $c ? __(CourseStates::STATES[$c->state][0]) : ''];
        }), [2, 3, 4, 5, 7]);
        $sections[] = self::section(__('Every course of the programme so far'), [__('Course'), __('Title'), __('Credits'), __('Each time it was taken'), __('Today'), __('More')], $whole['courses']->map(fn ($c) => [
            $c->code, $c->title, $c->credit, $c->attempts->map(fn ($a) => $a->label . ': ' . ($a->out ? round($a->mark) . '%' . ($a->grade ? ' ' . $a->grade : '') : __('no result yet')))->implode('; '),
            __(CourseStates::STATES[$c->state][0]), $c->said]), [2], __('Published results only, as they stand on the day of printing.'));
        if ($semesters->isNotEmpty()) {
            $sections[] = self::section(__('Each semester'), [__('Semester'), __('Average'), __('GPA'), __('Passed'), __('Place')], $semesters->map(fn ($t) => [$t['label'], self::percent($t['s']->avg) ?: '–', $gpa($t['s']->gpa),
                $t['s']->passed . '/' . $t['s']->in, $t['s']->rank ? $t['s']->rank . '/' . $t['s']->of : '–']), [1, 2, 3, 4]);
        }

        return ['title' => $s->name, 'sections' => $sections];
    }

    /** @return array<int, array{title:string, note:?string, head:string[], rows:array, right:int[]}> right: columns of figures */
    public function sections(bool $printed): array
    {
        $of = $this->of;
        $findings = new PerformanceFindings($of);
        $t = $of->totals();
        $result = $of->stage === 'result';
        $pc = fn ($v) => $v === null ? '' : $v . '%';
        $male = __('gender_male');
        $female = __('gender_female');
        $out = [];
        $add = function (string $title, array $head, $rows, array $right = [], ?string $note = null) use (&$out) {
            $rows = collect($rows)->map(fn ($r) => array_values($r))->all();
            if ($rows) {
                $out[] = compact('title', 'note', 'head', 'rows', 'right');
            }
        };

        $side = fn (string $label, string $key, bool $percent = false) => [$label, $percent ? $pc($t[$key]) : $t[$key], $percent ? $pc($t['m'][$key]) : $t['m'][$key], $percent ? $pc($t['f'][$key]) : $t['f'][$key]];
        $add(__('Summary'), ['', __('All'), $male, $female], [
            $side(__('Students'), 'students'), $side(__('Marks counted'), 'n'), $side(__('Average'), 'avg', true), $side(__('Passed'), 'rate', true), $side(__('Marks not passed'), 'failed'),
        ], [1, 2, 3], __('A mark is one student on one course. :in of :all expected marks are in, in :courses courses.', ['in' => $t['n'], 'all' => $t['expected'], 'courses' => $t['courses']]));

        $lines = [];
        foreach ($findings->all() as $f) {
            foreach ($printed ? $f['lines']->take(8) : $f['lines'] as $i => $l) {
                $lines[] = [$i === 0 ? $f['title'] : '', ($l['code'] ? $l['code'] . ' ' . $l['title'] . ': ' : '') . $l['text'], collect($l['who'])->pluck('name')->implode(', ')];
            }
            if ($printed && $f['lines']->count() > 8) {
                $lines[] = ['', __('and :n more', ['n' => $f['lines']->count() - 8]), ''];
            }
        }
        $add(__('What needs attention'), [__('Found'), __('Where'), __('Lecturer')], $lines);

        $students = $of->students();
        $person = fn ($s) => [$s->rank ?? '', $s->name, $s->code, Performance::sexName($s->sex), $s->programme_name . ', ' . __('Year :n', ['n' => $s->level]), $pc($s->avg), $result ? ($s->gpa === null ? '' : number_format($s->gpa, 2)) : $s->passed . '/' . $s->in];
        $head = [__('Place'), __('Name'), __('Matricule'), __('Sex'), __('Class'), __('Average'), $result ? __('GPA') : __('Passed')];
        $ranked = $students->whereNotNull('rank')->sortBy('rank');
        $rule = __('Ranked: students with marks in at least :n courses and in three quarters of their courses.', ['n' => Performance::RANK_COURSES]);
        if ($printed) {
            $add(__('Best students'), $head, $ranked->take(10)->map($person), [0, 5, 6], $rule);
            foreach (['m' => __('Best male students'), 'f' => __('Best female students')] as $sex => $title) {
                $add($title, $head, $ranked->where('sex', $sex)->take(5)->map($person), [0, 5, 6]);
            }
            $add(__('First in each class'), $head, $ranked->where('class_rank', 1)->sortBy('programme_name')->map($person), [0, 5, 6]);
        } else {
            $add(__('Students'), array_merge($head, [__('Place in class'), __('Courses failed'), __('Failed'), __('Classes attended'), __('Semester before'), __('Change')]),
                $students->map(fn ($s) => array_merge($person($s), [$s->class_rank ?? '', $s->failed, implode(', ', $s->failed_codes), $pc($s->attended), $pc($s->before), $s->change ?? ''])), [0, 5, 6, 7, 8, 10, 11, 12], $rule);
        }
        $add(__('Students who need help'), [__('Name'), __('Matricule'), __('Class'), __('How urgent'), __('Why')], $findings->atRisk()->when($printed, fn ($c) => $c->take(40))
            ->map(fn ($s) => [$s->name, $s->code, $s->programme_name . ', ' . __('Year :n', ['n' => $s->level]), $s->risk === 'high' ? __('Now') : __('Keep an eye'), implode(', ', $s->reasons)]));

        $groupHead = fn (string $first) => [$first, __('Students'), __('Average'), __('Passed'), $male . ', ' . __('average'), $male . ', ' . __('passed'), $female . ', ' . __('average'), $female . ', ' . __('passed')];
        $group = fn ($g) => [$g['label'], $g['students'], $pc($g['avg']), $pc($g['rate']), $pc($g['m']['avg']), $pc($g['m']['rate']), $pc($g['f']['avg']), $pc($g['f']['rate'])];
        $add(__('Male and female, by class'), $groupHead(__('Class')), $of->groups('class')->map($group), range(1, 7));
        $add($result ? __('Grades') : __('How the marks are spread'), [$result ? __('Grade') : __('Mark'), $male, $female, __('Total')],
            $of->spread()->map(fn ($g) => [$g['label'] . ($g['said'] ? ' (' . $g['said'] . ')' : ''), $g['m'], $g['f'], $g['total']]), [1, 2, 3]);

        $add(__('Courses'), [__('Code'), __('Course'), __('Lecturer'), __('Marks in'), __('Average'), __('Passed'), __('Highest'), __('Lowest'), __('Against their other courses')], $of->courses()->map(fn ($c) => [
            $c->code, $c->title, collect($c->teachers)->pluck('name')->implode(', '), $c->n . '/' . max($c->expected, $c->n), $pc($c->avg), $pc($c->rate), $pc($c->high), $pc($c->low), $c->against === null ? '' : ($c->against > 0 ? '+' : '') . $c->against,
        ]), range(3, 8), __('Against their other courses: how many points these students score more or less here than in their other courses.'));
        $add(__('Lecturers'), [__('Lecturer'), __('Courses'), __('Marks'), __('Average'), __('Passed'), __('Against their other courses'), __('Marks missing in')], $of->lecturers()->map(fn ($l) => [
            $l->name, $l->courses->pluck('code')->implode(', '), $l->n, $pc($l->avg), $pc($l->rate), $l->against === null ? '' : ($l->against > 0 ? '+' : '') . $l->against, $l->waiting->pluck('code')->implode(', '),
        ]), range(2, 5));
        $time = $of->overTime();
        if ($time->count() > 1) {
            $add(__('Each semester'), $groupHead(__('Semester')), $time->map($group), range(1, 7));
        }

        return $out;
    }
}
