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
