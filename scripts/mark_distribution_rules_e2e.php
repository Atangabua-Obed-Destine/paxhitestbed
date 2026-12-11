<?php
/**
 * End to end: mark distributions per programme and per year.
 *
 *   A. The rule chosen: a programme's own rule before the one for all; the
 *      year's rule (a rule started later does not reach back); with nothing
 *      but the old single rule, everything reads as before.
 *   B. Past records do not move: a past student's screens (subject marking,
 *      course marksheet, results summary, senate preview, exam publishing,
 *      the student's own results and transcript) and stored result are the
 *      same after the course's rule is changed for all and for their
 *      programme, even when their result is recomputed.
 *   C. Two programmes on one course this year: each student's marks carry
 *      their own programme's weights, stored totals follow, and taking a
 *      programme's rule away puts its students back on the rule for all.
 *   D. The page: choosing a programme, the list of a course's rules, the
 *      missing list per programme, setting one faculty's courses at once
 *      (a course it shares with others is set for its programmes only).
 *
 * Rolled back unless E2E_COMMIT=1.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Exam;
use App\Models\ExamType;
use App\Models\ExamTypeContribution;
use App\Models\ResultContribution;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Services\ExamMarksSyncService;
use App\Services\ResultContributionService as Rules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$log = [];
function step(string $section, string $label, $ok, string $detail = ''): void
{
    global $log;
    $ok = (bool) $ok;
    $log[] = compact('section', 'label', 'ok', 'detail');
    echo ($ok ? '  ok    ' : '  FAIL  ') . "[$section] $label" . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
$send = function (string $method, string $uri, array $params = []) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params);
    $request->setLaravelSession($session);
    $request->headers->set('referer', url('/admin/exam/result-contribution'));

    return $kernel->handle($request);
};
// a page as a reader sees it: tokens, clocks and flash messages taken out
$norm = function ($res) {
    $h = (string) $res->getContent();
    $h = preg_replace(['/name="_token" value="[^"]*"/', '/csrf-token" content="[^"]*"/', '/nonce="[^"]*"/', '/\b\d{1,2}:\d{2}(:\d{2})?\s*(AM|PM|am|pm)?/', '/\b\d{4}-\d{2}-\d{2}\b/',
        '/toastr\.[a-z]+\([^)]*\)/', '/flasher[^<]{0,2000}/', '/"timestamp":\d+/', '/data-ts="[^"]*"/', '/\?v=[0-9a-f]+/', '/\b[a-z]{2,6}[_-][0-9a-f]{13}\b/'], '', $h);

    return [$res->getStatusCode(), $h];
};
$diff = function (string $a, string $b) {
    $i = 0;
    $n = min(strlen($a), strlen($b));
    while ($i < $n && $a[$i] === $b[$i]) {
        $i++;
    }

    return $i >= $n && strlen($a) === strlen($b) ? '' : '…' . substr($a, max(0, $i - 80), 160) . ' ≠ ' . substr($b, max(0, $i - 80), 160);
};
$as = function (string $guard, $who) {
    foreach (['web', 'student'] as $g) {
        Auth::guard($g)->logout();
    }
    Auth::guard($guard)->login($who);
};

DB::beginTransaction();
try {
    $admin = App\User::role('Super Admin')->where('status', 1)->firstOrFail();
    $current = (int) Rules::currentSessionId();
    $types = ExamType::where('status', '1')->get();
    $final = $types->firstWhere('is_final', 1);
    $ca = $types->firstWhere('is_final', 0);
    $rule = fn (int $subject, $program = null, $sess = null) => Rules::getSubjectContributions($subject, $program, $sess);
    $w = fn (array $c, $type) => (float) optional($c['exam_types'][$type->id] ?? null)->contribution;
    $post = fn (int $subject, int $scope, float $fin, float $cw, float $att) => $send('POST', '/admin/exam/result-contribution', [
        'subject' => $subject, 'scope' => $scope, 'exams' => [$final->id, $ca->id], 'contributions' => [$fin, $cw], 'attendances' => $att, 'assignments' => 0, 'activities' => 0]);

    // a past result with an attendance share: the student, their course and year
    $past = DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')->join('sessions as s', 's.id', '=', 'e.session_id')
        ->where('e.session_id', '!=', $current)->where('m.attendances', '>', 0)->where('s.start_date', '<', DB::table('sessions')->where('id', $current)->value('start_date'))
        ->orderByDesc('m.id')->first(['m.subject_id', 'e.id as enrol_id', 'e.program_id', 'e.session_id', 'e.semester_id', 'e.section_id', 'e.student_id']);
    $pastFaculty = (int) DB::table('programs')->where('id', $past->program_id)->value('faculty_id');
    $course = (int) $past->subject_id;

    echo "\nA. The rule chosen\n";
    $before = $rule($course);
    step('A', 'a course with one old rule reads the same for any programme and year', $before['configured'] && $rule($course, $past->program_id, $past->session_id)['attendance'] == $before['attendance']
        && $rule($course, 999999, $current)['attendance'] == $before['attendance'], 'attendance ' . (float) $before['attendance']);

    echo "\nB. Past records do not move\n";
    $q = ['faculty' => $pastFaculty, 'program' => $past->program_id, 'session' => $past->session_id, 'semester' => $past->semester_id, 'section' => $past->section_id, 'subject' => $course, 'type' => $ca->id];
    $screens = [
        'subject marking' => '/admin/exam/subject-marking?' . http_build_query($q),
        'course marksheet' => '/admin/exam/results-summary/course-marksheet?' . http_build_query($q),
        'results summary' => '/admin/exam/results-summary/student-results-summary?' . http_build_query($q),
        'senate preview' => '/admin/exam/senate-deliberation/results-preview?' . http_build_query(['faculty' => $pastFaculty, 'session' => $past->session_id]),
        'exam publishing' => '/admin/exam/exam-publishing?' . http_build_query($q),
    ];
    $student = App\Models\Student::find($past->student_id);
    $studentScreens = ['student results' => '/student/exam-results?' . http_build_query(['session' => $past->session_id]), 'transcript' => '/student/transcript'];
    $shoot = function () use ($as, $admin, $student, $send, $norm, $screens, $studentScreens) {
        $out = [];
        $as('web', $admin);
        $send('GET', '/admin/dashboard'); // a notice left by the last save is shown here, not on the pages compared
        foreach ($screens as $name => $url) {
            $out[$name] = $norm($send('GET', $url));
        }
        if ($student) {
            $as('student', $student);
            foreach ($studentScreens as $name => $url) {
                $out[$name] = $norm($send('GET', $url));
            }
        }
        $as('web', $admin);

        return $out;
    };
    $stored = fn () => SubjectMarking::where('student_enroll_id', $past->enrol_id)->where('subject_id', $course)->first(['exam_marks', 'attendances', 'assignments', 'activities', 'total_marks'])->toArray();
    $exams = fn () => Exam::where('student_enroll_id', $past->enrol_id)->where('subject_id', $course)->orderBy('id')->get(['contribution', 'achieve_marks'])->toArray();
    $shots = $shoot();
    $storedBefore = $stored();
    $examsBefore = $exams();
    step('B', 'the past screens open', collect($shots)->every(fn ($s) => $s[0] === 200), collect($shots)->map(fn ($s, $n) => "$n {$s[0]}")->implode(', '));

    // the course changes: for all programmes, then for the student's own programme
    $post($course, 0, 50, 50, 0);
    $post($course, (int) $past->program_id, 40, 40, 20);
    step('B', 'the new rules hold from this year', $w($rule($course, null, $current), $ca) === 50.0 && $w($rule($course, $past->program_id, $current), $ca) === 40.0);
    step('B', 'the past year still reads its old rule', (float) $rule($course, $past->program_id, $past->session_id)['attendance'] === (float) $before['attendance']
        && $w($rule($course, $past->program_id, $past->session_id), $ca) === $w($before, $ca));
    ExamMarksSyncService::sync((int) $past->enrol_id, $course);
    step('B', 'the past result, recomputed, is the same', $stored() == $storedBefore && $exams() == $examsBefore, json_encode($stored()));
    $after = $shoot();
    foreach ($shots as $name => [$code, $html]) {
        $d = $diff($html, $after[$name][1]);
        step('B', "$name: the same as before", $after[$name][0] === $code && $d === '', $d === '' ? strlen($html) . ' bytes' : mb_substr($d, 0, 340));
    }

    echo "\nC. Two programmes on one course this year\n";
    // a course taken this year by students of two programmes
    $shared = DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')->where('e.session_id', $current)->whereIn('e.status', [1, 2])
        ->groupBy('r.subject_id')->havingRaw('count(distinct e.program_id) > 1')->orderByRaw('count(*) desc')->value('r.subject_id');
    $pair = DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')->where('e.session_id', $current)->where('r.subject_id', $shared)
        ->get(['e.id', 'e.program_id'])->unique('program_id')->take(2)->values();
    [$a, $b] = [$pair[0], $pair[1]];
    foreach ([$a, $b] as $e) {
        Exam::where('student_enroll_id', $e->id)->where('subject_id', $shared)->delete();
        DB::table('student_attendances')->where('student_enroll_id', $e->id)->where('subject_id', $shared)->delete();
        DB::table('exams')->insert(['student_enroll_id' => $e->id, 'subject_id' => $shared, 'exam_type_id' => $ca->id, 'attendance' => 1, 'marks' => 30, 'achieve_marks' => 15,
            'contribution' => 0, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    $post($shared, 0, 60, 30, 10);
    $post($shared, (int) $a->program_id, 60, 40, 0);
    $caRow = fn ($e) => (float) Exam::where('student_enroll_id', $e->id)->where('subject_id', $shared)->where('exam_type_id', $ca->id)->value('contribution');
    $total = fn ($e) => (float) SubjectMarking::where('student_enroll_id', $e->id)->where('subject_id', $shared)->value('total_marks');
    step('C', "each student's CA carries their own programme's weight", $caRow($a) === 40.0 && $caRow($b) === 30.0, 'programme ' . $a->program_id . ': ' . $caRow($a) . ', programme ' . $b->program_id . ': ' . $caRow($b));
    step('C', 'and their stored totals follow (15 of 30)', $total($a) === 20.0 && $total($b) === 15.0, $total($a) . ' and ' . $total($b));
    $as('web', $admin);
    $sheetQ = ['faculty' => DB::table('programs')->where('id', $a->program_id)->value('faculty_id'), 'program' => $a->program_id, 'session' => $current, 'semester' => 0, 'section' => 0, 'subject' => $shared, 'type' => $ca->id];
    App\Models\ClassRoutine::create(['teacher_id' => $admin->id, 'subject_id' => $shared, 'session_id' => $current, 'program_id' => $a->program_id,
        'semester_id' => StudentEnroll::find($a->id)->semester_id, 'section_id' => StudentEnroll::find($a->id)->section_id, 'status' => 1]);
    $sheet = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($sheetQ))->getContent();
    step('C', 'the CA sheet of the programme shows its attendance weight (0)', preg_match('/Attendance Weight<\/label>\s*<input[^>]*value="0"/', $sheet) === 1);
    $send('POST', '/admin/exam/result-contribution/remove', ['subject' => $shared, 'program_id' => $a->program_id]);
    step('C', 'taking the programme rule away puts its students back on the rule for all', $caRow($a) === 30.0 && $w($rule($shared, $a->program_id, $current), $ca) === 30.0);

    echo "\nD. The page\n";
    $html = (string) $send('GET', '/admin/exam/result-contribution?' . http_build_query(['faculty' => $sheetQ['faculty'], 'program' => $a->program_id, 'subject' => $shared, 'scope' => $a->program_id]))->getContent();
    step('D', 'a shared course offers "all programmes" or one programme', str_contains($html, 'name="scope"') && str_contains($html, 'All the programmes that take it') && str_contains($html, 'Only '));
    step('D', 'a programme without its own rule is told which one it uses now', str_contains($html, 'has no distribution of its own for this course yet'));
    step('D', "the course's rules are listed with their years", str_contains($html, 'id="course-rules"') && str_contains($html, 'from ' . DB::table('sessions')->where('id', $current)->value('title')));

    // a course both programmes take, with a rule for programme A only: B is missing it
    ResultContribution::where('subject_id', $shared)->delete();
    ExamTypeContribution::where('subject_id', $shared)->delete();
    $post($shared, (int) $a->program_id, 60, 40, 0);
    $miss = Rules::missing($current)->firstWhere('subject_id', $shared);
    step('D', 'with a rule for one programme only, the other is listed as missing', $miss && $miss->programs === [(int) $b->program_id], json_encode($miss->programs ?? null));
    step('D', 'and its students cannot have marks submitted', !Rules::isConfigured($shared, $b->program_id, $current) && Rules::isConfigured($shared, $a->program_id, $current));

    // one faculty at a time: B's faculty, then everything else
    $facB = (int) DB::table('programs')->where('id', $b->program_id)->value('faculty_id');
    $facA = (int) DB::table('programs')->where('id', $a->program_id)->value('faculty_id');
    $send('POST', '/admin/exam/result-contribution/bulk', ['faculty' => $facB, 'program' => 0, 'courses' => [$shared], 'weights' => [$final->id => 70, $ca->id => 30], 'attendances' => 0, 'assignments' => 0, 'activities' => 0]);
    $bRule = $rule($shared, $b->program_id, $current);
    step('D', "setting one faculty's courses at once gives B's programme its own rule", $bRule['configured'] && $w($bRule, $final) === 70.0 && ($facA === $facB || $bRule['program_id'] === (int) $b->program_id),
        $facA === $facB ? 'same faculty' : 'programme rule');
    step('D', "and leaves A's rule alone", $w($rule($shared, $a->program_id, $current), $ca) === 40.0);

    echo "\nE. Marked out of the weight\n";
    // CA typed as 24 out of 30 for both students; then A's programme gets CA 40
    ResultContribution::where('subject_id', $shared)->delete();
    ExamTypeContribution::where('subject_id', $shared)->delete();
    foreach ([$a, $b] as $e) {
        Exam::where('student_enroll_id', $e->id)->where('subject_id', $shared)->delete();
        DB::table('exams')->insert(['student_enroll_id' => $e->id, 'subject_id' => $shared, 'exam_type_id' => $ca->id, 'attendance' => 1, 'marks' => 30, 'achieve_marks' => 24,
            'contribution' => 0, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
    $post($shared, 0, 60, 30, 10);
    $post($shared, (int) $a->program_id, 60, 40, 0);
    $row = fn ($e) => Exam::where('student_enroll_id', $e->id)->where('subject_id', $shared)->where('exam_type_id', $ca->id)->first();
    step('E', "A's CA is now out of 40, and the 24/30 already typed is carried as 32/40", (float) $row($a)->marks === 40.0 && (float) $row($a)->achieve_marks === 32.0,
        $row($a)->achieve_marks . '/' . $row($a)->marks);
    step('E', "B's stays 24 out of 30", (float) $row($b)->marks === 30.0 && (float) $row($b)->achieve_marks === 24.0, $row($b)->achieve_marks . '/' . $row($b)->marks);
    step('E', 'their results: 32 of 40 and 24 of 30', $total($a) === 32.0 && $total($b) === 24.0, $total($a) . ' and ' . $total($b));

    $sheet = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($sheetQ))->getContent();
    step('E', "A's CA sheet says out of 40 and lets no box go above it", preg_match('/<span class="exm-num">\/ 40<\/span>/', $sheet) === 1
        && str_contains($sheet, 'data-v-max="40') && !str_contains($sheet, 'data-v-max="30') && preg_match('/badge-dark">40</', $sheet) === 1);
    $examA = $row($a);
    Exam::where('id', $examA->id)->update(['marks_locked' => 0]);
    $save = fn ($v) => $send('POST', '/admin/exam/exam-marking', $sheetQ + ['exam_type' => $ca->id, 'marks' => [$examA->id => $v]]);
    $save('41');
    step('E', 'a CA of 41 is refused on it', (float) $row($a)->achieve_marks === 32.0, (string) $row($a)->achieve_marks);
    Exam::where('id', $examA->id)->update(['marks_locked' => 0]);
    $save('38');
    step('E', 'a CA of 38 is kept as 38 out of 40, and counts 38', (float) $row($a)->achieve_marks === 38.0 && (float) $row($a)->marks === 40.0 && $total($a) === 38.0,
        $row($a)->achieve_marks . '/' . $row($a)->marks . ' total ' . $total($a));

    // both programmes on one sheet: each box has its own "out of"
    $mixed = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($sheetQ + ['cross_program' => 1]))->getContent();
    step('E', 'a sheet with both programmes says "30 or 40" and each box keeps its own limit', str_contains($mixed, '/ 30 or 40') && str_contains($mixed, 'data-v-max="40')
        && str_contains($mixed, 'data-v-max="30'), str_contains($mixed, 'exm-mark') ? 'sheet open' : 'sheet not shown');

    $res = (string) $send('GET', '/admin/exam/exam-result?' . http_build_query($sheetQ))->getContent();
    step('E', 'the exam result list heads the marks with what they are out of', str_contains($res, '(40)') || str_contains($res, '(30 or 40)') || !str_contains($res, 'field_marks'));

    $pub = (string) $send('GET', '/admin/exam/exam-publishing?' . http_build_query(['semester' => StudentEnroll::find($a->id)->semester_id, 'section' => StudentEnroll::find($a->id)->section_id] + $sheetQ))->getContent();
    if (getenv('E2E_DEBUG')) { file_put_contents(sys_get_temp_dir() . '/pub.html', $pub); }
    $tips = preg_match_all('/title="([\d.]+)\/([\d.]+) \(Pass: ([\d.]+)\)/', $pub, $m, PREG_SET_ORDER) ? collect($m)->map(fn ($x) => "$x[1]/$x[2] pass $x[3]")->unique()->values()->all() : [];
    step('E', 'publishing judges each CA against half of its own "out of"', !empty($m) && collect($m)->every(fn ($x) => abs((float) $x[3] - (float) $x[2] / 2) < 0.01), json_encode(array_slice($tips, 0, 4)));

    // a weight changed back: the typed 38/40 keeps its percentage
    $send('POST', '/admin/exam/result-contribution/remove', ['subject' => $shared, 'program_id' => $a->program_id]);
    step('E', 'taking the CA 40 away turns 38/40 into 28.5/30', (float) $row($a)->marks === 30.0 && (float) $row($a)->achieve_marks === 28.5, $row($a)->achieve_marks . '/' . $row($a)->marks);

    echo "\nF. Classes attended on the CA sheet\n";
    // A's programme: CA 40, no attendance mark; B's: CA 30 + attendance 10
    $post($shared, (int) $a->program_id, 60, 40, 0);
    $cross = $sheetQ + ['cross_program' => 1];
    $html = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($cross))->getContent();
    step('F', 'the sheet asks for classes attended, not absences', str_contains($html, 'Classes attended') && str_contains($html, 'name="presents[') && !str_contains($html, 'name="absences['));
    step('F', "each student's live score uses their own attendance weight (0 and 10)", preg_match('/name="presents\[' . $a->id . '\]"[^>]*data-weight="0"/s', $html) === 1
        && preg_match('/name="presents\[' . $b->id . '\]"[^>]*data-weight="10"/s', $html) === 1 && str_contains($html, 'value="0 or 10"'));

    $progTitle = fn ($e) => DB::table('programs')->where('id', $e->program_id)->value('title');
    step('F', 'the sheet says per programme whether attendance counts: 10% for B, not counted for A',
        str_contains($html, 'Counts for 10% of the mark') && str_contains($html, 'Not counted in the mark') && str_contains($html, e($progTitle($b))) && str_contains($html, e($progTitle($a))));
    step('F', "A's row says Not counted instead of a score, B's shows a score out of 10",
        preg_match('/data-enroll="' . $a->id . '" data-counts="0"[^>]*>Not counted</s', $html) === 1 && preg_match('/att-score[^"]*" data-enroll="' . $b->id . '">0<\/span><span[^>]*> \/ 10</s', $html) === 1);
    if (str_contains($html, 'id="attendance-unrecorded"')) {
        step('F', 'the missing-attendance warning names the 10%, not A\'s 0%', str_contains($html, 'Attendance counts for 10% of their mark'));
    }
    $own = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($sheetQ))->getContent();
    step('F', "A's own sheet: attendance does not count toward the mark", str_contains($own, 'Attendance does not count toward the mark for this course.'));

    $att = fn ($e) => DB::table('student_attendances')->where('student_enroll_id', $e->id)->where('subject_id', $shared)->selectRaw('count(*) n, sum(attendance = 2) absent')->first();
    $range = ['start_date' => '2026-11-02', 'end_date' => '2026-11-30', 'total_classes' => 10];
    Exam::where('student_enroll_id', $b->id)->where('subject_id', $shared)->update(['marks_locked' => 0]);
    $examB = $row($b);
    $send('POST', '/admin/exam/exam-marking', $cross + $range + ['exam_type' => $ca->id, 'marks' => [$examB->id => '24'], 'presents' => [$a->id => '10', $b->id => '8']]);
    if (getenv('E2E_DEBUG')) { echo json_encode(collect($session->all())->filter(fn ($v, $k) => str_contains($k, 'flasher') || $k === 'errors')->map(fn ($v) => is_object($v) && method_exists($v, 'all') ? $v->all() : $v)->all(), JSON_PARTIAL_OUTPUT_ON_ERROR), "\n"; }
    step('F', '8 of 10 attended is saved as 10 classes, 2 of them absent', (int) $att($b)->n === 10 && (int) $att($b)->absent === 2, json_encode($att($b)));
    step('F', 'and 10 of 10 as 10 classes, none absent', (int) $att($a)->n === 10 && (int) $att($a)->absent === 0, json_encode($att($a)));
    $smB = SubjectMarking::where('student_enroll_id', $b->id)->where('subject_id', $shared)->first();
    $smA = SubjectMarking::where('student_enroll_id', $a->id)->where('subject_id', $shared)->first();
    step('F', "B's result: CA 24 + attendance 8 of 10 (10 x 8/10) = 32", (float) $smB->attendances === 8.0 && (float) $total($b) === 32.0, 'attendance ' . $smB->attendances . ', total ' . $total($b));
    step('F', "A's attendance adds nothing (weight 0)", (float) $smA->attendances === 0.0, 'attendance ' . $smA->attendances);

    $html = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($cross + $range))->getContent();
    step('F', 'after saving, the sheet shows 8 and 10 attended, out of 10', preg_match('/name="presents\[' . $b->id . '\]"[^>]*value="8"/s', $html) === 1
        && preg_match('/name="presents\[' . $a->id . '\]"[^>]*value="10"/s', $html) === 1 && str_contains($html, '/ 10</span>'));

    $before = json_encode($att($b));
    $send('POST', '/admin/exam/exam-marking', $cross + $range + ['exam_type' => $ca->id, 'presents' => [$b->id => '11']]);
    step('F', 'more classes attended than were held (11 of 10) is refused and changes nothing', json_encode($att($b)) === $before, $before);
    $send('POST', '/admin/exam/exam-marking', $cross + ['exam_type' => $ca->id, 'presents' => [$b->id => '5']]);
    step('F', 'classes attended without the total classes held is refused', json_encode($att($b)) === $before);

    $examA = $row($a);
    Exam::where('id', $examA->id)->update(['marks_locked' => 0]);
    $send('POST', '/admin/exam/exam-marking/draft', $cross + $range + ['exam_type' => $ca->id, 'marks' => [$examA->id => '30'], 'presents' => [$a->id => '7']]);
    $draft = App\Models\ExamMarkDraft::where('exam_id', $examA->id)->first();
    step('F', 'a draft keeps 7 attended as 3 absences of 10', $draft && ($draft->attendance['absences'] ?? null) === 3 && (int) ($draft->attendance['total'] ?? 0) === 10, json_encode(optional($draft)->attendance));
    $html = (string) $send('GET', '/admin/exam/exam-marking?' . http_build_query($cross))->getContent();
    step('F', 'and the sheet brings it back as 7 attended', preg_match('/name="presents\[' . $a->id . '\]"[^>]*value="7"/s', $html) === 1);

    // the "out of" never moves a past year's marks
    step('E', "after all this, the past year's exams are as they were", $exams() == $examsBefore && $stored() == $storedBefore, json_encode($exams()));
} catch (Throwable $e) {
    step('run', get_class($e) . ': ' . $e->getMessage(), false, basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if (getenv('E2E_COMMIT') === '1') {
        DB::commit();
    } else {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        echo "\n  (rolled back)\n";
    }
}

$failed = collect($log)->where('ok', false)->count();
echo "\n" . (count($log) - $failed) . ' of ' . count($log) . " checks passed\n";
exit($failed ? 1 : 0);
