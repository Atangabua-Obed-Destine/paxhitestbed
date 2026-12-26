<?php

/**
 * Performance page: every figure equals what is behind it and the transcript,
 * marks not published are shown only to whoever checks results, a lecturer sees
 * their own courses, wrong-looking marks are found, marks go back to the
 * lecturer and return, follow-ups open and close, and no message carries a mark.
 * Rolled back: php scripts/performance_test.php
 * With "look": only reads what is there and opens the pages (live sites).
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ExamPublishingState;
use App\Models\Mailbox\Message;
use App\Models\MarksDeadline;
use App\Models\MarksDeadlineExtension;
use App\Models\PerformanceFollowUp as F;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Models\SubjectMarkingExamState as State;
use App\Services\Academic\FollowUps;
use App\Services\Academic\MarksReturn;
use App\Services\Academic\Performance;
use App\Services\Academic\PerformanceFindings;
use App\Services\Academic\PerformanceReport;
use App\Services\Academic\ProgrammeResults;
use App\Services\Academic\ResultsWaiting;
use App\Services\Activity\StaffActivity;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$look = in_array('look', $argv, true);
if (!$look && !str_contains((string) config('app.url'), 'testbed') && !preg_match('/^(127\.0\.0\.1|localhost)$/', (string) config('database.connections.mysql.host'))) {
    exit("Not here: only \"look\".\n");
}
config(['session.driver' => 'array', 'audit.enabled' => false, 'queue.default' => 'sync', 'mail.default' => 'array']);
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed') && !preg_match('/^[\d.]+$|localhost/', $host)) {
    $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host);
}

$ok = 0; $bad = 0;
$check = function (string $what, $got, $want = true) use (&$ok, &$bad) {
    if ($got === $want) { $ok++; return; }
    $bad++; echo "FAIL  $what: got " . json_encode($got) . ', expected ' . json_encode($want) . "\n";
};
$send = function (User $user, string $path, string $method = 'GET', array $with = []) use ($http, $host) {
    Auth::forgetGuards();
    Auth::guard('web')->setUser($user);

    return $http->handle(Request::create('https://' . $host . $path, $method, $with, [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']));
};
$path = fn (string $name, array $with = []) => route('admin.performance.' . $name, $with, false);

DB::beginTransaction();
$admin = User::role('Super Admin')->where('status', '1')->first();

// ---- The figures, for every semester and stage there is
$start = new Performance([], $admin);
foreach ($start->available()->filter(fn ($a) => $a->ca + $a->final + $a->old > 0) as $a) {
    foreach (array_keys(Performance::STAGES) as $stage) {
        $of = new Performance(['year' => $a->session_id, 'period' => $a->period, 'stage' => $stage], $admin);
        $at = $a->session->title . ' ' . $a->period . ' ' . $stage;
        $t = $of->totals();
        $marked = $of->marked();
        $check("$at: male and female and not filled in make the total", $t['m']['n'] + $t['f']['n'] + $marked->where('sex', 'u')->count(), $t['n']);
        $check("$at: passed and failed make the total", $t['passed'] + $t['failed'], $t['n']);
        foreach (['programme', 'level', 'faculty', 'class'] as $by) {
            $check("$at: by $by adds up", $of->groups($by)->sum('n'), $t['n']);
        }
        $check("$at: courses add up", $of->courses()->sum('n'), $t['n']);
        $check("$at: courses each at one step", array_sum($of->pipeline()), $of->courses()->count());
        $check("$at: the spread adds up", $of->spread()->sum('total'), $t['n']);
        $check("$at: students add up", $of->students()->sum('in'), $t['n']);
        $check("$at: no mark over 100 or under 0", $marked->filter(fn ($r) => $r->mark < 0 || $r->mark > 100)->count(), 0);
        $ranked = $of->students()->whereNotNull('rank')->sortBy('rank')->values();
        $check("$at: the first is first", $ranked->isEmpty() || $ranked[0]->rank === 1);
        if ($stage === 'result' && !$of->isResit()) {
            $check("$at: places follow the GPA", $ranked->pluck('gpa')->all(), $ranked->sortByDesc('gpa')->pluck('gpa')->values()->all());
            // the transcript's own figure, for those whose whole semester is published
            $results = app(ProgrammeResults::class);
            $n = $wrong = 0;
            foreach ($of->students()->filter(fn ($s) => $s->in > 0 && $s->in === $s->courses)->take(40) as $s) {
                $enrols = $of->everyRow()->where('student', $s->id)->where('programme', $s->programme);
                if ($enrols->unique('enrol')->count() !== 1 || $enrols->min('step') < 4) { continue; }
                $n++;
                $gpa = $results->semesterGpa(StudentEnroll::find($s->enrol));
                if ($gpa === null || abs($gpa - $s->gpa) > 0.011) { $wrong++; }
            }
            $check("$at: GPA equals the transcript ($n students)", $wrong, 0);
        }
        // the filters only take away
        if ($p = $of->groups('programme')->first()) {
            $one = new Performance(['year' => $a->session_id, 'period' => $a->period, 'stage' => $stage, 'in' => 'p' . $p['key']], $admin);
            $check("$at: one programme alone", [$one->totals()['n'], $one->totals()['avg']], [$p['n'], $p['avg']]);
        }
        $findings = new PerformanceFindings($of);
        foreach ($findings->lists() as $k => [$label, $own]) {
            $check("$at: list $k has nobody twice", $own->pluck('key')->unique()->count(), $own->count());
        }
        $keys = $of->courses()->pluck('key');
        $check("$at: findings name real courses", $findings->all()->pluck('lines')->flatten(1)->pluck('course')->filter()->diff($keys)->count(), 0);
        foreach ([true, false] as $printed) {
            foreach ((new PerformanceReport($of))->sections($printed) as $s) {
                $check("$at: report table \"{$s['title']}\" is straight", collect($s['rows'])->contains(fn ($r) => count($r) !== count($s['head'])), false);
            }
        }
    }
}

// ---- Who may open it
$check('the page opens', $send($admin, $path('index'))->getStatusCode(), 200);
foreach (['students', 'courses', 'lecturers', 'sex'] as $tab) {
    $check("the $tab tab opens", $send($admin, $path('index', ['tab' => $tab]))->getStatusCode(), 200);
}
$check('follow-ups open', $send($admin, $path('follow-ups'))->getStatusCode(), 200);
$first = $start->courses()->first();
if ($first) {
    $check('a course opens', $send($admin, $path('course', ['course' => $first->key]))->getStatusCode(), 200);
    $check('a student opens', $send($admin, $path('student', ['student' => $start->students()->first()->id]))->getStatusCode(), 200);
}
$check('a course that is not there', $send($admin, $path('course', ['course' => 's999999']))->getStatusCode(), 404);
$check('odd values in the address do no harm', $send($admin, $path('index') . '?year[]=x&period=zz&stage[]=1&in=p%27&level=abc&tab[]=x&sex[]=m&list[]=1')->getStatusCode(), 200);
$nobody = User::where('status', '1')->get()->first(fn ($u) => !$u->canAny(array_merge(Performance::SEES, ['exam-marking'])));
if ($nobody) {
    foreach ([$path('index'), $path('print'), $path('excel'), $path('course', ['course' => 's1'])] as $url) {
        $check('no right, no page: ' . $url, $send($nobody, $url)->getStatusCode(), 403);
    }
}
$teacher = null;
foreach ($start->lecturers() as $l) {
    $u = User::find($l->id);
    if ($u && (string) $u->status === '1' && $u->can('exam-marking') && !$u->canAny(Performance::SEES)) { $teacher = $u; break; }
}
if ($teacher) {
    $own = new Performance([], $teacher);
    $check('a lecturer sees only courses they teach', $own->everyRow()->contains(fn ($r) => !in_array((int) $teacher->id, $r->teachers, true)), false);
    $check('and they are not empty', $own->everyRow()->isNotEmpty());
    $check('a lecturer opens the page', $send($teacher, $path('index'))->getStatusCode(), 200);
    $check('not the students of the school', $send($teacher, $path('student', ['student' => $start->students()->first()->id]))->getStatusCode(), 403);
    $check('nor the report', $send($teacher, $path('excel'))->getStatusCode(), 403);
    $other = $start->courses()->first(fn ($c) => !collect($c->teachers)->contains('id', (int) $teacher->id));
    $check("nor another lecturer's course", $send($teacher, $path('course', ['course' => $other->key]))->getStatusCode(), 404);
}

if ($look) {
    DB::rollBack();
    echo "\n$ok passed, $bad failed (look only)\n";
    exit($bad ? 1 : 0);
}

// ---- Marks on their way to being published
$app['env'] = 'testing'; // forms are sent without the page that carries their token
$c = $start->courses()->first(fn ($c) => $c->n >= 8 && count(array_filter($c->teachers, fn ($t) => $t['active'])) >= 1 && $c->status === 'published');
if (!$c) { exit("No published course with 8 marks to try on.\n"); }
$q = ['year' => $start->session->id, 'period' => $start->period];
$rows = $start->everyRow()->where('course', $c->key)->values();
$markings = $rows->pluck('marking');
$finals = DB::table('exam_types')->where('is_final', 1)->pluck('id')->all();
$see = fn (string $stage, ?User $u = null) => new Performance($q + ['stage' => $stage], $u ?? $admin);
$kinds = fn (Performance $of) => (new PerformanceFindings($of))->all()->filter(fn ($f) => $f['lines']->contains('course', $c->key))->pluck('kind')->all();

$check('a published mark cannot be sent back', app(MarksReturn::class)->open($see('final'), $c->key)->count(), 0);
try {
    app(MarksReturn::class)->send($see('final'), $c->key, 'final', null, [$c->teachers[0]['id']], 'x', null, $admin);
    $check('and is refused', false);
} catch (InvalidArgumentException) { $check('and is refused', true); }

$old = now()->subDay();
State::whereIn('subject_marking_id', $markings)->whereIn('exam_type_id', $finals)->update(['workflow_state' => 'checked', 'state_changed_at' => now()]);
SubjectMarking::whereIn('id', $markings)->update(['workflow_state' => 'checked']);
$examIds = $rows->map(fn ($r) => collect($r->exams)->only($finals)->first())->filter()->values();
DB::table('exams')->whereIn('id', $examIds)->update(['updated_at' => $old, 'marks_locked' => 1]);

$of = $see('final');
$check('the course stands at checked', $of->courses()->firstWhere('key', $c->key)->status, 'checked');
$check('its marks are shown to whoever checks', $of->courses()->firstWhere('key', $c->key)->n > 0);

$make = function (array $rights) use ($admin) {
    $u = $admin->replicate(['id']);
    $u->forceFill(['email' => uniqid('pf') . '@test.local', 'staff_id' => 'T' . random_int(100000, 999999), 'is_admin' => 0])->save();
    $u->syncRoles([]);
    $u->givePermissionTo($rights);
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    return User::find($u->id);
};
$reader = $make(['results-summary-view']);
$checker = $make(['exam-publishing-view', 'exam-publishing-check', 'exam-publishing-submit']);
$hidden = $see('final', $reader);
$mine = $hidden->courses()->firstWhere('key', $c->key);
$check('hidden from whoever only reads results', [$mine->n, $hidden->held() > 0], [0, true]);
$check('nothing about them is found either', in_array('low', $kinds($hidden), true), false);
$page = $send($reader, $path('course', ['course' => $c->key] + $q + ['stage' => 'final']));
$html = (string) $page->getContent();
$table = substr($html, (int) strpos($html, 'pf-table'), 60000);
$check('their page opens', $page->getStatusCode(), 200);
$check('with no final mark in it', preg_match('~\d/60<~', $table), 0);
$check('they cannot start a follow-up', $send($reader, $path('follow'), 'POST', ['about' => 'student', 'ids' => ['1:1'], 'action' => 'meet', 'assigned_to' => $admin->id])->getStatusCode(), 403);
$check('nor send marks back', $send($reader, $path('send-back', ['course' => $c->key]), 'POST', ['part' => 'final'])->getStatusCode(), 403);

// ---- Marks that look wrong
$put = fn ($id, array $with) => DB::table('exams')->where('id', $id)->update($with + ['updated_at' => $old]);
$before = DB::table('exams')->whereIn('id', $examIds)->get()->keyBy('id');
$back = function () use ($before, $put) { foreach ($before as $id => $x) { $put($id, ['achieve_marks' => $x->achieve_marks, 'attendance' => $x->attendance]); } };
foreach ($examIds as $id) { $put($id, ['achieve_marks' => 36, 'attendance' => 1]); }
$check('the same mark for everybody is found', in_array('same', $kinds($see('final')), true));
$back();
$put($examIds[0], ['achieve_marks' => 0, 'attendance' => 1]);
$check('a 0 is found', in_array('zero', $kinds($see('final')), true));
$put($examIds[0], ['achieve_marks' => null, 'attendance' => 1]);
$check('a missing mark is found', in_array('missing', $kinds($see('final')), true));
$check('and the course says so', $see('final')->courses()->firstWhere('key', $c->key)->status, 'part');
$back();
DB::table('exams')->where('id', $examIds[0])->update(['updated_at' => now()->addMinute()]);
$check('a mark typed after the check is found', in_array('changed', $kinds($see('final')), true));
$back();

// ---- Sending back
$lecturer = User::find(collect($c->teachers)->firstWhere('active', true)['id']);
$some = $rows->filter(fn ($r) => $r->final_mark !== null)->take(2);
$reason = 'Two scripts were added up wrongly';
$ask = ['of' => $q + ['stage' => 'final'], 'part' => 'final', 'to' => [$lecturer->id], 'which' => 'some', 'enrols' => $some->pluck('enrol')->all(), 'reason' => $reason];
$count = Message::count();
$res = $send($checker, $path('send-back', ['course' => $c->key]), 'POST', array_diff_key($ask, ['reason' => 1]));
$check('no reason, nothing sent back', [$res->getStatusCode(), F::where('action', F::RETURNED)->where('assigned_to', $lecturer->id)->count()], [302, 0]);
$res = $send($checker, $path('send-back', ['course' => $c->key]), 'POST', $ask);
$check('two marks sent back', $res->getStatusCode(), 302);
$someExams = $some->map(fn ($r) => collect($r->exams)->only($finals)->first())->values();
$check('they are open', DB::table('exams')->whereIn('id', $someExams)->where('marks_locked', 1)->count(), 0);
$check('the others stay locked', DB::table('exams')->whereIn('id', $examIds->diff($someExams))->where('marks_locked', 0)->count(), 0);
$check('they are drafts again', State::whereIn('subject_marking_id', $some->pluck('marking'))->whereIn('exam_type_id', $finals)->pluck('workflow_state')->unique()->values()->all(), ['draft']);
$check('the CA stays published', State::whereIn('subject_marking_id', $some->pluck('marking'))->whereNotIn('exam_type_id', $finals)->where('workflow_state', '!=', 'published')->count(), 0);
$check('the marks are kept', DB::table('exams')->whereIn('id', $someExams)->whereNull('achieve_marks')->count(), 0);
$check('it is written down who and why', DB::table('subject_marking_workflow_logs')->where('changed_by', $checker->id)->where('notes', 'like', "%$reason%")->count(), 2);
$f = F::where('action', F::RETURNED)->where('assigned_to', $lecturer->id)->first();
$check('the lecturer has it to do', [$f?->status, $f?->reason], [F::OPEN, $reason]);
$check('one message', Message::count(), $count + 1);
$said = (string) Message::latest('id')->first()->body;
$check('with the reason and the sheet', str_contains($said, $reason) && str_contains($said, '/exam/exam-marking'));
$check('without a mark', preg_match('~\d+(\.\d+)?\s*(/\s*\d+|%)~', preg_replace('~https?://\S+~', '', $said)), 0);
$bubble = collect(app(StaffActivity::class)->items($lecturer));
$check('it is in their bubble', str_contains(json_encode($bubble), 'marks_returned'));
$sheet = MarksReturn::sheetFor($f, $lecturer);
$check('which opens the marks sheet', $lecturer->can('exam-marking') ? $send($lecturer, preg_replace('~^https?://[^/]+~', '', $sheet))->getStatusCode() : 200, 200);
$check('the lecturer sees the follow-up', str_contains((string) $send($lecturer, $path('follow-ups'))->getContent(), $reason));

MarksReturn::submitted($someExams->all(), (int) $lecturer->id);
$check('still open while a mark is open', $f->fresh()->status, F::OPEN);
DB::table('exams')->whereIn('id', $someExams)->update(['marks_locked' => 1]);
MarksReturn::submitted($someExams->all(), (int) $lecturer->id);
$check('closed once they are submitted again', $f->fresh()->status, F::DONE);

// ---- After the deadline
$type = (int) $finals[0];
if (!$start->isResit() && $start->period !== 'y' && !app(App\Services\Academic\MarksDeadlines::class)->manages($lecturer)) {
    $deadline = MarksDeadline::updateOrCreate(['session_id' => $start->session->id, 'semester_type' => (int) $start->period, 'exam_type_id' => $type], ['closes_at' => now()->subMonth(), 'office_extra_days' => 0, 'set_by' => $admin->id]);
    $check('the deadline is over for them', app(MarksReturn::class)->open($see('final'), $c->key)['final']['closed'] ?? null);
    try {
        app(MarksReturn::class)->send($see('final'), $c->key, 'final', null, [$lecturer->id], $reason, null, $checker);
        $check('no new date, refused', false);
    } catch (InvalidArgumentException) { $check('no new date, refused', true); }
    app(MarksReturn::class)->send($see('final'), $c->key, 'final', null, [$lecturer->id], $reason, now()->addDays(2), $checker);
    $check('extra time given', MarksDeadlineExtension::where('marks_deadline_id', $deadline->id)->where('user_id', $lecturer->id)->where('closes_at', '>', now())->exists());
    $check('the whole class is open', DB::table('exams')->whereIn('id', $examIds)->where('marks_locked', 1)->count(), 0);
    $check('nothing is counted as passed on', $see('final')->courses()->firstWhere('key', $c->key)->status, 'in');
    $deadline->delete();
}

// ---- Marks all in, waiting for the office
State::whereIn('subject_marking_id', $markings)->whereIn('exam_type_id', $finals)->update(['workflow_state' => 'draft']);
SubjectMarking::whereIn('id', $markings)->update(['workflow_state' => 'draft']);
DB::table('exams')->whereIn('id', $examIds)->update(['marks_locked' => 1]);
DB::table('sessions')->update(['current' => 0]);
DB::table('sessions')->where('id', $start->session->id)->update(['current' => 1]);
$waiting = app(ResultsWaiting::class);
$code = $rows[0]->course_code;
$has = fn (User $u) => $waiting->toSubmit($u)->contains(fn ($w) => $w->type->is_final && $w->courses->contains($code));
$check('ready to submit is said to whoever submits', $has($checker));
$check('not to others', $has($reader), false);
DB::table('exams')->where('id', $examIds[0])->update(['achieve_marks' => null, 'attendance' => 1]);
$sameClass = $rows[0]->programme . ':' . $rows[0]->semester;
$check('not while a mark is missing', $waiting->toSubmit($checker)->contains(fn ($w) => $w->type->is_final && $w->program->id . ':' . $w->semester->id === $sameClass && $w->courses->contains($code)), false);
$back();

// ---- Follow-ups
$s = $see('result')->students()->where('active', true)->take(3)->values();
$ask = ['of' => $q + ['stage' => 'result'], 'about' => 'student', 'ids' => $s->pluck('key')->all(), 'action' => 'tutor', 'assigned_to' => $lecturer->id, 'due_on' => today()->addDays(3)->format('Y-m-d'), 'note' => 'Saturdays'];
$count = Message::count();
$check('follow-ups start', $send($checker, $path('follow'), 'POST', $ask)->getStatusCode(), 302);
$check('one for each', F::where('action', 'tutor')->where('status', F::OPEN)->where('created_by', $checker->id)->count(), 3);
$check('no message unless asked', Message::count(), $count);
$send($checker, $path('follow'), 'POST', $ask);
$check('not twice', F::where('action', 'tutor')->where('created_by', $checker->id)->count(), 3);
$send($checker, $path('follow'), 'POST', ['action' => 'nonsense'] + $ask);
$send($checker, $path('follow'), 'POST', ['about' => 'x', 'action' => 'meet'] + $ask);
$send($checker, $path('follow'), 'POST', ['action' => 'meet', 'ids' => ['999999:1']] + $ask);
$check('nothing for a wrong action or an unknown student', F::where('created_by', $checker->id)->where('action', '!=', F::RETURNED)->count(), 3);
$send($checker, $path('follow'), 'POST', ['action' => 'meet', 'tell' => 1, 'subject' => 'Please come', 'body' => 'Come and see me.'] + $ask);
$check('the message goes out once', Message::count() > $count);
$last = (string) Message::latest('id')->first()->body;
$check('as it was written', $last, 'Come and see me.');
$one = F::where('action', 'tutor')->where('created_by', $checker->id)->first();
$check('somebody else cannot close it', $send($reader, $path('follow-ups.close', ['followUp' => $one->id]), 'POST', ['how' => 'done', 'outcome' => 'x'])->getStatusCode(), 403);
$send($lecturer, $path('follow-ups.close', ['followUp' => $one->id]), 'POST', ['how' => 'done', 'outcome' => '']);
$check('not without saying what came of it', $one->fresh()->status, F::OPEN);
$send($lecturer, $path('follow-ups.close', ['followUp' => $one->id]), 'POST', ['how' => 'done', 'outcome' => 'Came to four classes']);
$check('whoever does it closes it', [$one->fresh()->status, $one->fresh()->outcome, (int) $one->fresh()->closed_by], [F::DONE, 'Came to four classes', (int) $lecturer->id]);
$check('someone with nothing to do has no list', $send($reader, $path('follow-ups'))->getStatusCode(), 403);
$check('open and closed lists', [$send($checker, $path('follow-ups', ['show' => 'open']))->getStatusCode(), $send($checker, $path('follow-ups', ['show' => 'closed']))->getStatusCode()], [200, 200]);
foreach (['course' => $c->key, 'lecturer' => (string) $lecturer->id] as $about => $id) {
    $send($checker, $path('follow'), 'POST', ['about' => $about, 'ids' => [$id], 'action' => 'meet'] + $ask);
    $check("follow-up about a $about", F::where('about', $about)->where('action', 'meet')->where('created_by', $checker->id)->count(), 1);
}

// ---- Publishing: who may take a step, and passes counted out of the paper's marks
foreach (['check', 'approve', 'publish'] as $step) {
    $u = $make(['exam-publishing-view', 'exam-publishing-' . $step]);
    $state = ExamPublishingState::first();
    if ($state) {
        $check("$step without submit is let in to the step", $send($u, route('admin.exam-publishing.transition', $state->id, false), 'POST', [])->getStatusCode() !== 403);
        $check("$step may not submit", in_array($send($u, route('admin.exam-publishing.transition', $state->id, false), 'POST', ['target_state' => 'submitted'])->getStatusCode(), [302, 403, 422], true));
    }
}

DB::rollBack();
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
