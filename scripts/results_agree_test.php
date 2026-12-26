<?php

/**
 * The results pages say the same about the same student: the GPA and the courses
 * failed (performance, student results summary, senate preview, transcript), and
 * where each failed course stands (performance, senate preview, standings, the
 * carry-over rule). Every page and printed report opens, and the names lead on.
 * Only reads: php scripts/results_agree_test.php (live sites too)
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Admin\ResultsSummaryController;
use App\Http\Controllers\Admin\SenateDeliberationController;
use App\Models\AcademicStanding;
use App\Models\Grade;
use App\Models\Program;
use App\Models\StudentEnroll;
use App\Services\Academic\CourseStates;
use App\Services\Academic\OutstandingCourses;
use App\Services\Academic\Performance;
use App\Services\Academic\ProgrammeResults;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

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
$send = function (User $user, string $url) use ($http, $host) {
    Auth::forgetGuards();
    Auth::guard('web')->setUser($user);
    $q = parse_url($url, PHP_URL_QUERY);

    return $http->handle(Request::create('https://' . $host . parse_url($url, PHP_URL_PATH) . ($q ? '?' . $q : ''), 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']));
};
$call = fn ($o, string $m, ...$a) => (new ReflectionMethod($o, $m))->invoke($o, ...$a);

DB::beginTransaction();
$admin = User::role('Super Admin')->where('status', '1')->first();
Auth::guard('web')->setUser($admin);
$grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
$summary = app(ResultsSummaryController::class);
$senate = app(SenateDeliberationController::class);
$states = app(CourseStates::class);
$rule = app(OutstandingCourses::class);
$gpa = function ($rows) {
    $points = $credits = 0;
    foreach ($rows->where('has', true) as $r) {
        if ($g = Performance::grade($r->mark)) { $points += (float) $g->point * $r->credit; $credits += $r->credit; }
    }

    return $credits ? round($points / $credits, 2) : null;
};

// ---- Every class of every semester, student by student
$performance = [];
$n = array_fill_keys(['summary', 'preview', 'courses', 'standings', 'whole', 'empty'], 0);
foreach (DB::table('student_enrolls')->whereIn('status', [1, 2])->distinct()->get(['session_id', 'semester_id', 'program_id']) as $g) {
    $semester = DB::table('semesters')->find($g->semester_id);
    $programme = Program::with(['faculty', 'academicDepartment', 'degreeType'])->find($g->program_id);
    if (!$semester || !$programme) { continue; }
    $period = ($semester->is_resit ? 'r' : '') . $semester->semester_type;
    $of = $performance[$g->session_id . $period] ??= new Performance(['year' => $g->session_id, 'period' => $period, 'stage' => 'result'], $admin);
    if ((int) $of->session?->id !== (int) $g->session_id || $of->period !== $period) { continue; }
    $rows = $of->everyRow()->where('semester', $g->semester_id)->where('programme', $g->program_id)->groupBy('enrol');
    $sheet = collect($call($summary, 'generateStudentResultsSummary', $programme->faculty_id, $g->program_id, $g->session_id, $g->semester_id, '0')['student_results'])->keyBy('matricule');
    $matrix = collect($call($senate, 'programMatrix', $programme, (int) $g->session_id, (int) $g->semester_id, $grades)['students'] ?? [])->keyBy('enroll_id');
    $today = $states->forEnrolments($rows->keys());
    foreach ($rows as $enrol => $own) {
        $who = $own[0]->code . ' ' . $semester->title;
        $out = $own->where('result_step', 4);
        if (($mine = $gpa($out)) !== null && isset($sheet[$own[0]->code])) {
            $n['summary']++;
            $s = $sheet[$own[0]->code]['summary'];
            $check("$who: GPA on the student results summary", round((float) $s['gpa'], 2), $mine);
            $check("$who: courses failed on it", $s['courses_failed'], $out->where('passed', false)->count());
        }
        if (($mine = $gpa($own)) !== null && isset($matrix[$enrol])) {
            $n['preview']++;
            $s = $matrix[$enrol]['summary'];
            $empty = $own->where('empty', true)->count(); // the preview says "not submitted" for these
            $n['empty'] += $empty;
            $check("$who: GPA on the senate preview", round((float) $s['gpa'], 2), $mine);
            $check("$who: courses failed on it", $s['courses_failed'] + $empty, $own->where('passed', false)->count());
        }
        $owed = $rule->forEnrollment(StudentEnroll::find($enrol));
        $check("$who: carried over, as the rule says", $today[$enrol]->where('state', 'owed')->keys()->sort()->values()->all(), $owed->where('awaiting_resit', false)->keys()->sort()->values()->all());
        $check("$who: waiting for a resit, as the rule says", $today[$enrol]->whereIn('state', CourseStates::WAITING)->keys()->sort()->values()->all(), $owed->where('awaiting_resit', true)->keys()->sort()->values()->all());
        foreach ($matrix[$enrol]['courses'] ?? [] as $subject => $c) {
            if (!empty($c['registered']) && $c['decision_code']) {
                $n['courses']++;
                $check("$who: the senate's letters for course $subject", $c['decision_code'], CourseStates::STATES[$today[$enrol][$subject]->state][1]);
            }
        }
    }
}
$standings = AcademicStanding::with('enrollment.student')->get();
$call($senate, 'attachCarryOverMetrics', $standings);
foreach ($standings->filter(fn ($s) => $s->enrollment) as $s) {
    $n['standings']++;
    $check($s->enrollment->matricule . ': carried over on the standings', $s->carry_over_courses, $rule->carryOvers($s->enrollment)->count());
}
$moves = (bool) DB::table('marksheet_settings')->where('status', '1')->value('resit_replaces_original');
$last = StudentEnroll::with('student')->whereIn('status', [1, 2])->whereHas('subjectMarks')->orderByDesc('id')->get()->unique(fn ($e) => $e->student_id . ':' . $e->program_id);
foreach ($last->take(60) as $e) {
    $whole = $states->forStudent($e->id);
    if (!$moves && StudentEnroll::where('student_id', $e->student_id)->where('program_id', $e->program_id)->distinct()->count('matricule') === 1 && !DB::table('transfer_credits')->where('student_id', $e->student_id)->exists()) {
        $n['whole']++;
        $check($e->matricule . ': GPA of the whole programme', $whole['cgpa'], app(ProgrammeResults::class)->summary($e->student, (int) $e->program_id)['cgpa']);
    }
    $check($e->matricule . ': every course is in one state', $whole['passed'] + $whole['owed'] + $whole['waiting'] + $whole['now'], $whole['courses']->count());
}

// ---- Every page opens and leads to the others
$example = $last->sortByDesc(fn ($e) => $e->subjectMarks()->count())->first();
if ($example) {
    $id = $example->student_id; $prog = $example->program_id;
    $faculty = Program::whereKey($prog)->value('faculty_id');
    $class = ['faculty' => $faculty, 'program' => $prog, 'session' => $example->session_id, 'semester' => $example->semester_id];
    $page = $send($admin, route('admin.performance.student', ['student' => $id, 'programme' => $prog], false));
    $html = (string) $page->getContent();
    $check('student page without a period', $page->getStatusCode(), 200);
    foreach (['Every course so far', 'marksheet/' . $id, 'student-results-summary', 'results-preview', 'exam/performance/print'] as $in) {
        $check("student page has $in", str_contains($html, $in));
    }
    preg_match_all('~href="([^"]*(?:student/' . $id . '\?|marksheet/' . $id . '|results-summary|results-preview|resit-enrolment\?|resit-requests)[^"]*)"~', $html, $links);
    foreach (array_unique($links[1]) as $url) {
        $check('leads to ' . parse_url($url, PHP_URL_PATH), $send($admin, html_entity_decode($url))->getStatusCode(), 200);
    }
    $to = 'exam/performance/student/' . $id . '?';
    foreach (['results-summary.student-results-summary' => $class, 'senate-deliberation.results-preview' => $class, 'senate-deliberation.academic-standings' => $class, 'marksheet.show' => ['marksheet' => $id], 'student.show' => ['student' => $id]] as $name => $with) {
        $r = $send($admin, route('admin.' . $name, $with, false));
        $check("$name opens", $r->getStatusCode(), 200);
        $check("$name leads to the student", str_contains((string) $r->getContent(), $to) || ($name === 'senate-deliberation.academic-standings' && $standings->isEmpty()));
    }
    foreach (['results-summary.index', 'results-summary.department-report', 'results-summary.faculty-report'] as $name) {
        $r = $send($admin, route('admin.' . $name, $class, false));
        $check("$name opens and leads to the performance page", $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'admin/exam/performance?'));
    }
    $of = new Performance(['year' => $example->session_id] + Performance::lastOf($id, $prog), $admin);
    $course = $of->courses()->sortByDesc('n')->first();
    $lists = ['carry', 'resit', 'cleared', 'best', 'help', 'all'];
    foreach ($lists as $list) {
        $check("list $list", $send($admin, route('admin.performance.index', ['tab' => 'students', 'list' => $list] + $of->link(), false))->getStatusCode(), 200);
    }
    foreach ([['student' => $id, 'programme' => $prog], ['course' => $course->key], ['list' => 'carry'], ['list' => 'best', 'sex' => 'f'], []] as $what) {
        $r = $send($admin, route('admin.performance.print', $what + $of->link(), false));
        $check('print ' . json_encode($what), $r->getStatusCode() === 200 && str_starts_with((string) $r->getContent(), '%PDF'));
        $check('Excel ' . json_encode($what), $send($admin, route('admin.performance.excel', $what + $of->link(), false))->getStatusCode(), 200);
    }
    $check('no such list', $send($admin, route('admin.performance.print', ['list' => 'nothing'] + $of->link(), false))->getStatusCode(), 404);
    // somebody who marks only: no list and no student, their own course yes
    $lecturer = User::where('status', '1')->get()->first(fn ($u) => $u->can('exam-marking') && !$u->canAny(Performance::SEES) && (new Performance([], $u))->courses()->isNotEmpty());
    if ($lecturer) {
        $own = new Performance([], $lecturer);
        foreach ([['student' => $id], ['list' => 'carry'], []] as $what) {
            $check('a lecturer may not print ' . json_encode($what), $send($lecturer, route('admin.performance.print', $what + $own->link(), false))->getStatusCode(), 403);
        }
        $check('a lecturer prints their own course', $send($lecturer, route('admin.performance.print', ['course' => $own->courses()->first()->key] + $own->link(), false))->getStatusCode(), 200);
        $check('a lecturer has no student page', in_array($send($lecturer, route('admin.performance.student', ['student' => $id], false))->getStatusCode(), [302, 403], true));
    }
}
DB::rollBack();
echo 'Compared: ' . json_encode($n) . "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
