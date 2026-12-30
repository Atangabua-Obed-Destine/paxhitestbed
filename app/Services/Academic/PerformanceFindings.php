<?php

namespace App\Services\Academic;

use Illuminate\Support\Collection;

/**
 * What the figures of Performance say needs a person's attention, in words,
 * worst first: marks that look wrong before they are published, courses out of
 * line with the same students' other courses, and students who need help.
 *
 * Each rule is plain and is stated with its figures, so whoever reads it can
 * check it. It never changes anything and never judges: it says what was found
 * and leaves the reason and the action to the school.
 */
class PerformanceFindings
{
    /** Marks this far from the same students' other courses are out of line. */
    public const OUT_OF_LINE = 12;
    /** CA and final exam averages this far apart on one course. */
    public const CA_FINAL_GAP = 20;
    /** One student's two parts this far apart: a possible slip in typing. */
    public const SLIP = 45;
    public const SEX_GAP = 10;

    /**
     * kind => [group, tone, heading, what it means and what to look at].
     * Groups: marks (put right before publishing), courses, students, good.
     */
    public const KINDS = [
        'empty' => ['marks', 'bad', 'Published without a mark', 'Nobody typed the CA or the final exam mark, or recorded an absence, so that part counts as 0 in the result. Type the mark and publish it again.'],
        'changed' => ['marks', 'bad', 'Marks changed after they were passed on', 'Typed again after the sheet was submitted or checked. Check them again before they go further.'],
        'same' => ['marks', 'bad', 'Many students with the same mark', 'A copied column looks like this. Compare with the scripts.'],
        'missing' => ['marks', 'warn', 'Marks missing', 'Published like this, these students have no result in the course.'],
        'zero' => ['marks', 'warn', 'Students with 0', 'If they did not sit it, it should be recorded as an absence.'],
        'slip' => ['marks', 'warn', 'One student, two very different marks', 'The CA and the final exam are far apart for this student only. One of them may have been typed wrongly.'],
        'flat' => ['marks', 'warn', 'All marks nearly the same', 'The marks do not tell a strong student from a weak one.'],
        'help' => ['students', 'bad', 'Students who need help now', 'Several courses failed, or absences on top of it. Speak to them before the next exams.'],
        'low' => ['courses', 'bad', 'Courses most students failed', 'Find out why before the results go out: the teaching, the paper, the marking, or the class.'],
        'below' => ['courses', 'warn', 'Far below the same students\' other courses', 'These students do better elsewhere, so it is not simply a weak class. Look at the teaching, the paper or the marking.'],
        'apart' => ['courses', 'warn', 'CA and final exam far apart', 'A high CA and a low exam: the CA was marked generously, or the exam covered what was not taught. The other way round: the CA was hard or the exam easy.'],
        'absent' => ['courses', 'warn', 'Many absent from the final exam', 'So many absences usually have one cause: the timetable, fees, or attendance.'],
        'above' => ['courses', 'warn', 'Far above the same students\' other courses', 'It may be very good teaching, or marking that is too easy.'],
        'carry' => ['students', 'warn', 'Students carrying 3 courses or more', 'Failed and not passed since, whatever the semester, with no resit still to be sat. They have to be taken again.'],
        'down' => ['students', 'warn', 'Students who dropped by 10 points or more', 'Compared with the semester before.'],
        'near' => ['students', 'warn', 'Marks just under the pass mark', 'One or two points short. The senate usually asks about these.'],
        'sexgap' => ['students', 'warn', 'Male and female students far apart', 'Classes where one group is 10 points or more behind the other.'],
        'coursegap' => ['courses', 'warn', 'Male and female students far apart in a course', 'A gap of 15 points or more.'],
        'one' => ['students', 'warn', 'Failed one course only', 'One resit, or a little support, clears all of it.'],
        'up' => ['good', 'good', 'Students who went up by 10 points or more', 'Compared with the semester before. Worth a word of praise.'],
    ];
    public const GROUPS = ['marks' => 'Check before publishing', 'students' => 'Students', 'courses' => 'Courses', 'good' => 'Good news'];

    /** @var array<string, array> */
    private array $found = [];
    private ?Collection $atRisk = null;

    public function __construct(private Performance $of)
    {
    }

    /**
     * Each kind found, worst first, with its lines.
     *
     * @return Collection<int, array{kind:string, group:string, tone:string, title:string, about:string, weight:int, list:?string,
     *     lines: Collection<int, array{weight:int, text:string, course:?string, code:?string, who:array}>}>
     *     list: the "students" list behind it; who: the course's lecturers
     */
    public function all(): Collection
    {
        $this->found = [];
        foreach ($this->of->courses() as $c) {
            $this->marksOf($c);
            $this->courseOf($c);
        }
        if (!$this->of->mine) {
            $this->students();
            $this->sexes();
        }
        $order = array_flip(array_keys(self::KINDS));

        return collect($this->found)->map(function ($lines, $kind) {
            [$group, $tone, $title, $about] = self::KINDS[$kind];

            return [
                'kind' => $kind, 'group' => $group, 'tone' => $tone, 'title' => __($title), 'about' => __($about),
                'list' => in_array($kind, ['help', 'carry', 'down', 'near', 'one', 'up'], true) ? $kind : null, 'lines' => collect($lines)->sortByDesc('weight')->values(),
            ];
        })->sortBy(fn ($f) => $order[$f['kind']])->values();
    }

    private function add(string $kind, float $weight, string $text, ?object $course = null, int $count = 1): void
    {
        $this->found[$kind][] = ['weight' => $weight, 'text' => $text, 'course' => $course?->key, 'code' => $course?->code, 'title' => $course?->title, 'who' => $course?->teachers ?? [], 'count' => $count];
    }

    /** Marks to look at again. Only while they can still be put right without withdrawing a published result. */
    private function marksOf(object $c): void
    {
        $empty = $this->of->marked()->where('course', $c->key)->where('empty', true);
        if ($empty->isNotEmpty()) {
            $this->add('empty', $empty->count(), $this->names($empty), $c);
        }
        if ($c->status === 'published') {
            return;
        }
        $missing = $c->missing->count();
        if ($c->n > 0 && $missing > 0) {
            $this->add('missing', $missing, __(':n of :all missing: :names', ['n' => $missing, 'all' => $c->expected, 'names' => $this->names($c->missing)]), $c);
        }
        if ($c->changed_after > 0) {
            $this->add('changed', $c->changed_after, trans_choice('{1} 1 mark|[2,*] :count marks', $c->changed_after, ['count' => $c->changed_after]), $c);
        }
        if ($c->n < Performance::ENOUGH) {
            return;
        }
        $marks = $this->of->marked()->where('course', $c->key);
        $same = $marks->countBy(fn ($r) => (string) $r->mark)->sortDesc();
        if ($same->first() >= max(4, $c->n * 0.6)) {
            $this->add('same', $same->first(), __(':n of :all have :mark%', ['n' => $same->first(), 'all' => $c->n, 'mark' => (float) $same->keys()->first()]), $c);
        } elseif ($c->spread !== null && $c->spread < 3) {
            $this->add('flat', $c->n, __('from :low% to :high% for :n students', ['low' => $c->low, 'high' => $c->high, 'n' => $c->n]), $c);
        }
        $zeros = $marks->filter(fn ($r) => $r->mark == 0 && !$r->absent);
        if ($zeros->isNotEmpty()) {
            $this->add('zero', $zeros->count(), $this->names($zeros), $c);
        }
        // one or two students whose parts do not go together, in a class where they usually do
        $slips = $marks->filter(fn ($r) => $r->ca->percent !== null && $r->final->percent !== null && abs($r->ca->percent - $r->final->percent) >= self::SLIP);
        if ($slips->isNotEmpty() && $slips->count() <= max(2, $c->n * 0.15)) {
            foreach ($slips as $r) {
                $this->add('slip', abs($r->ca->percent - $r->final->percent), __(':name has :ca% in the CA and :final% in the final exam', ['name' => $r->name, 'ca' => round($r->ca->percent), 'final' => round($r->final->percent)]), $c);
            }
        }
    }

    private function courseOf(object $c): void
    {
        if ($c->n < Performance::ENOUGH) {
            return;
        }
        if ($c->rate < 50) {
            $fair = match (true) {
                $c->against === null || ($c->against > -8 && $c->against < -5) => '',
                $c->against <= -8 => ' ' . __('The same students score :n points more in their other courses.', ['n' => abs($c->against)]),
                default => ' ' . __('The same students are weak in their other courses too.'),
            };
            $this->add('low', 100 - $c->rate, __(':rate% passed (:failed of :n failed), average :avg%.', ['rate' => $c->rate, 'failed' => $c->failed, 'n' => $c->n, 'avg' => $c->avg]) . $fair, $c);
        } elseif ($c->against !== null && $c->against <= -self::OUT_OF_LINE) {
            $this->add('below', -$c->against, __('average :avg%, :n points below', ['avg' => $c->avg, 'n' => abs($c->against)]), $c);
        } elseif ($c->against !== null && $c->against >= self::OUT_OF_LINE + 3) {
            $this->add('above', $c->against, __('average :avg%, :n points above', ['avg' => $c->avg, 'n' => $c->against]), $c);
        }
        if ($this->of->stage !== 'ca' && $c->ca_avg !== null && abs($c->ca_avg - $c->final_avg) >= self::CA_FINAL_GAP) {
            $this->add('apart', abs($c->ca_avg - $c->final_avg), __('CA :ca%, final exam :final%', ['ca' => $c->ca_avg, 'final' => $c->final_avg]), $c);
        }
        if ($this->of->stage !== 'ca' && $c->absent >= max(3, $c->registered * 0.15)) {
            $this->add('absent', $c->absent, __(':n of :all students', ['n' => $c->absent, 'all' => $c->registered]), $c);
        }
        if ($c->m['n'] >= Performance::ENOUGH && $c->f['n'] >= Performance::ENOUGH && abs($c->m['avg'] - $c->f['avg']) >= self::SEX_GAP + 5) {
            $this->add('coursegap', abs($c->m['avg'] - $c->f['avg']), $this->sides($c->m, $c->f), $c);
        }
    }

    private function students(): void
    {
        $students = $this->of->students();
        foreach ($this->atRisk()->where('risk', 'high') as $s) {
            $this->add('help', $s->points, $s->name . ', ' . $s->programme_name . ': ' . implode(', ', array_slice($s->reasons, 0, 3)));
        }
        if ($this->of->stage === 'result') {
            foreach ($this->near() as $r) {
                $this->add('near', $r->mark, $r->name . ', ' . $r->course_code . ' ' . round($r->mark) . '%');
            }
        }
        foreach ($this->standing('owed') as $s) {
            if ($s->standing->count() >= 3) {
                $this->add('carry', $s->standing->sum('credit'), $s->name . ', ' . $s->programme_name . ': ' . $s->standing->pluck('code')->implode(', '));
            }
        }
        foreach ($students as $s) {
            if ($s->failed === 1 && $s->in >= Performance::RANK_COURSES) {
                $this->add('one', $s->avg, $s->name . ', ' . $s->failed_codes[0]);
            }
            if ($s->change !== null && abs($s->change) >= 10) {
                $this->add($s->change < 0 ? 'down' : 'up', abs($s->change), $s->name . ', ' . $s->before . '% → ' . $s->avg . '%');
            }
        }
    }

    private function sexes(): void
    {
        foreach ($this->of->groups('class') as $g) {
            if ($g['m']['students'] >= 3 && $g['f']['students'] >= 3 && abs($g['m']['avg'] - $g['f']['avg']) >= self::SEX_GAP) {
                $this->add('sexgap', abs($g['m']['avg'] - $g['f']['avg']), $g['label'] . ': ' . $this->sides($g['m'], $g['f']));
            }
        }
    }

    private function sides(array $m, array $f): string
    {
        return __('male :m%, female :f%', ['m' => $m['avg'], 'f' => $f['avg']]);
    }

    private function names(Collection $rows, int $most = 4): string
    {
        return $rows->take($most)->pluck('name')->implode(', ') . ($rows->count() > $most ? ' ' . __('and :n more', ['n' => $rows->count() - $most]) : '');
    }

    /** Marks one or two points under the pass mark. */
    public function near(): Collection
    {
        return $this->of->marked()->filter(fn ($r) => !$r->passed && round($r->mark) >= $r->pass_at - 2)->sortByDesc('mark')->values();
    }

    /**
     * Students who need help, most urgent first, each with the reasons. The
     * points only order them; what counts is the sentence.
     */
    public function atRisk(): Collection
    {
        if ($this->atRisk) {
            return $this->atRisk;
        }
        $states = $this->of->states();
        $here = $this->of->rows()->groupBy(fn ($r) => $r->student . ':' . $r->programme)->map(fn ($own) => $own->pluck('subject')->flip());

        return $this->atRisk = $this->of->students()->map(function ($s) use ($states, $here) {
            $points = 0;
            $why = [];
            $say = function (int $p, string $text) use (&$points, &$why) {
                $points += $p;
                $why[] = $text;
            };
            if ($s->in === 0) {
                return null;
            }
            if ($s->failed > 0) {
                $share = $s->credits > 0 ? $s->credits_failed / $s->credits : 0;
                $say(min(5, $s->failed) + ($share >= 0.5 ? 3 : ($share >= 0.3 ? 1 : 0)), __('failed :n of :all courses', ['n' => $s->failed, 'all' => $s->in]));
            }
            // on top of this period's courses
            $old = $states[$s->key]->where('state', 'owed')->reject(fn ($c) => isset($here[$s->key][$c->subject]));
            if ($old->isNotEmpty()) {
                $say(min(2, $old->count()), trans_choice('{1} still owes 1 course from another semester|[2,*] still owes :count courses from other semesters', $old->count(), ['count' => $old->count()]));
            }
            if ($s->avg < 50) {
                $say(2, __('average :n%', ['n' => $s->avg]));
            }
            if ($s->lost) {
                $say(2, __('can no longer pass :courses with the final exam alone', ['courses' => implode(', ', $s->lost)]));
            }
            if ($s->absent > 0 && $this->of->stage !== 'ca') {
                $say(min(3, $s->absent), $s->absent > 1 && $s->absent >= $s->courses ? __('absent from every final exam (have they left?)')
                    : trans_choice('{1} absent from 1 final exam|[2,*] absent from :count final exams', $s->absent, ['count' => $s->absent]));
            }
            if ($s->change !== null && $s->change <= -10) {
                $say(2, __('down :n points since last semester', ['n' => abs($s->change)]));
            }
            if ($s->attended !== null && $s->attended < 75) {
                $say($s->attended < 50 ? 2 : 1, __('came to :n% of classes', ['n' => $s->attended]));
            }
            $risk = $points >= 6 ? 'high' : ($points >= 3 ? 'watch' : null);

            return $risk ? (object) ((array) $s + ['risk' => $risk, 'points' => $points, 'reasons' => $why]) : null;
        })->filter()->sort(fn ($a, $b) => $b->points <=> $a->points ?: $a->avg <=> $b->avg)->values();
    }

    /**
     * Students with courses in one of these states today, most credits first;
     * ->standing holds those courses.
     */
    public function standing(string ...$states): Collection
    {
        $of = $this->of->states();

        return $this->of->students()->map(fn ($s) => (object) ((array) $s + ['standing' => $of[$s->key]->whereIn('state', $states)->values()]))
            ->filter(fn ($s) => $s->standing->isNotEmpty())->sort(fn ($a, $b) => $b->standing->sum('credit') <=> $a->standing->sum('credit') ?: strcmp($a->name, $b->name))->values();
    }

    /** The lists the "Students" tab can open. */
    public function lists(): array
    {
        $students = $this->of->students();
        $ranked = $students->whereNotNull('rank');

        return [
            'best' => [__('Best students'), $ranked->sortBy('rank')->values()],
            'help' => [__('Need help'), $this->atRisk()],
            'one' => [__('Failed one course'), $students->filter(fn ($s) => $s->failed === 1 && $s->in >= Performance::RANK_COURSES)->values()],
            'carry' => [__('Carrying courses'), $this->standing('owed')],
            'resit' => [__('Waiting for a resit'), $this->standing(...CourseStates::WAITING)],
            'cleared' => [__('Passed a failed course later'), $this->standing(...CourseStates::CLEARED)],
            'near' => [__('Just under the pass mark'), $students->whereIn('key', $this->near()->map(fn ($r) => $r->student . ':' . $r->programme)->unique())->values()],
            'up' => [__('Went up'), $students->filter(fn ($s) => $s->change !== null && $s->change >= 5)->sortByDesc('change')->values()],
            'down' => [__('Went down'), $students->filter(fn ($s) => $s->change !== null && $s->change <= -5)->sortBy('change')->values()],
            'all' => [__('Everybody'), $students],
        ];
    }
}
