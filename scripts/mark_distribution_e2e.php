<?php
/**
 * End to end: courses with students and no mark distribution.
 *
 *   A. Found: the course is listed on the Mark distribution page and in the
 *      activity bubble of who can set it up; a lecturer's bubble stays quiet.
 *   B. Set for several at once: refused unless the parts make 100%, a course
 *      that already has one is never changed through the list, then saved,
 *      this year's marks carry the new weights, and the line goes away.
 *   C. One course alone: decimals like 33.33 + 33.33 + 33.34 are accepted.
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
use App\Services\Activity\StaffActivity;
use App\Services\ResultContributionService as RC;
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
$page = fn ($res) => (string) $res->getContent();
$line = fn ($user) => collect((new StaffActivity())->items($user))->firstWhere('key', 'mark_distribution');
$as = fn ($who) => Auth::guard('web')->login($who);

DB::beginTransaction();
try {
    $admin = App\User::role('Super Admin')->where('status', 1)->firstOrFail();
    $lecturer = App\User::whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->where('status', 1)->get()->first(fn ($u) => !$u->can('result-contribution-view'));
    $year = App\Models\Session::where('current', 1)->firstOrFail();
    $types = ExamType::where('status', '1')->orderBy('id')->get();
    $final = $types->firstWhere('is_final', 1);
    $ca = $types->firstWhere('is_final', 0);

    // two courses with students this year, their distributions taken away
    $taken = DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')->join('students as st', 'st.id', '=', 'e.student_id')
        ->join('semesters as m', 'm.id', '=', 'e.semester_id')->where('m.is_resit', 0)->where('st.status', 1)
        ->where('e.session_id', $year->id)->whereIn('e.status', [1, 2])->groupBy('r.subject_id')->orderByRaw('count(*) desc')->limit(2)->pluck('r.subject_id')->map(fn ($id) => (int) $id);
    // a CA mark this year for the second course, to see its weight follow
    $enrolId = DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')->where('e.session_id', $year->id)->where('r.subject_id', $taken[1])->value('e.id');
    DB::table('exams')->insert(['student_enroll_id' => $enrolId, 'subject_id' => $taken[1], 'exam_type_id' => ExamType::where('status', '1')->where('is_final', 0)->value('id'),
        'attendance' => 1, 'marks' => 30, 'achieve_marks' => 20, 'contribution' => 0, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $before = RC::missing((int) $year->id)->pluck('subject_id');
    ResultContribution::whereIn('subject_id', $taken)->delete();
    ExamTypeContribution::whereIn('subject_id', $taken)->delete();
    [$one, $two] = $taken->all();
    $codes = App\Models\Subject::whereIn('id', $taken)->pluck('code', 'id');

    echo "\nA. Found\n";
    $missing = RC::missing((int) $year->id);
    step('A', 'both courses are listed as missing a distribution', $missing->pluck('subject_id')->intersect($taken)->count() === 2, $codes->implode(', ') . ' + ' . $before->count() . ' already missing');
    step('A', 'with their student counts', $missing->firstWhere('subject_id', $one)->students > 0);
    $as($admin);
    $html = $page($send('GET', '/admin/exam/result-contribution'));
    step('A', 'the page shows them, ticked, with one form for all', str_contains($html, 'id="missing"') && str_contains($html, 'value="' . $one . '" data-course checked') && str_contains($html, 'Set for the ticked courses'));
    $suggested = RC::mostUsed();
    step('A', 'filled in with the distribution most courses use', $suggested && abs(array_sum($suggested['exams']) + $suggested['attendances'] + $suggested['assignments'] + $suggested['activities'] - 100) < 0.01, json_encode($suggested));
    $item = $line($admin);
    step('A', 'the office sees it in the activity bubble', $item && (int) $item['n'] === $missing->count() && str_contains($item['url'], '#missing'), $item['title'] ?? 'none');
    step('A', 'a lecturer does not', !$lecturer || !$line($lecturer), $lecturer->name ?? 'no lecturer');
    step('A', 'the lecturer of such a course cannot submit marks (as before)', !RC::isConfigured($one));

    echo "\nB. Set for several at once\n";
    $weights = [$final->id => 60, $ca->id => 30];
    $post = fn (array $courses, array $w, $att = 10) => $send('POST', '/admin/exam/result-contribution/bulk', ['courses' => $courses, 'weights' => $w, 'attendances' => $att, 'assignments' => 0, 'activities' => 0]);
    $post([$one, $two], [$final->id => 60, $ca->id => 20]);
    step('B', 'parts making 90% are refused', !RC::isConfigured($one) && !RC::isConfigured($two));
    $kept = DB::table('exam_type_contributions')->whereNotIn('subject_id', $taken)->first();
    $keptRow = $kept ? DB::table('exam_type_contributions')->where('subject_id', $kept->subject_id)->orderBy('exam_type_id')->pluck('contribution')->all() : null;
    $post([$one, (int) $kept->subject_id], [$final->id => 50, $ca->id => 50], 0);
    step('B', 'a course that already has one is not changed through the list', DB::table('exam_type_contributions')->where('subject_id', $kept->subject_id)->orderBy('exam_type_id')->pluck('contribution')->all() === $keptRow);
    step('B', 'the ticked course still in the list is saved', RC::isConfigured($one) && (float) ExamTypeContribution::where('subject_id', $one)->where('exam_type_id', $ca->id)->value('contribution') === 50.0);
    $post([$two], $weights);
    $c = RC::getSubjectContributions($two);
    step('B', 'saved: Final 60, CA 30, attendance 10', $c['configured'] && (float) $c['exam_types'][$final->id]->contribution === 60.0 && (float) $c['exam_types'][$ca->id]->contribution === 30.0 && (float) $c['attendance'] === 10.0);
    $rows = Exam::where('subject_id', $two)->where('exam_type_id', $ca->id)->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $year->id));
    step('B', "this year's CA marks carry the new weight", $rows->count() > 0 && (clone $rows)->where('contribution', '!=', 30)->doesntExist(), $rows->count() . ' marks');
    step('B', 'both courses leave the list', RC::missing((int) $year->id)->pluck('subject_id')->intersect($taken)->isEmpty());
    $item = $line($admin);
    step('B', 'and the bubble count drops back', ($item ? (int) $item['n'] : 0) === $before->count());
    $as($lecturer);
    step('B', 'someone without the right cannot use it', $post([$one], $weights)->getStatusCode() === 403);
    $as($admin);

    echo "\nC. One course alone\n";
    $exams = $types->pluck('id')->all();
    $send('POST', '/admin/exam/result-contribution', ['id' => -1, 'subject' => $one, 'exams' => $exams,
        'contributions' => collect($exams)->map(fn ($id) => $id == $final->id ? 33.33 : ($id == $ca->id ? 33.33 : 0))->all(), 'attendances' => 33.34, 'assignments' => 0, 'activities' => 0]);
    step('C', '33.33 + 33.33 + 33.34 is accepted', (float) ResultContribution::where('subject_id', $one)->value('attendances') === 33.34);
    $html = $page($send('GET', '/admin/exam/result-contribution?' . http_build_query(['faculty' => 0, 'program' => 0, 'subject' => $one])));
    step('C', 'the form shows a running total and says what Assignment and Activities do', str_contains($html, 'data-total') && str_contains($html, 'Not calculated by the system'));

    echo "\nD. The CA sheet warns when attendance counts but none is recorded\n";
    $enrol = App\Models\StudentEnroll::find($enrolId);
    App\Models\StudentAttendance::where('student_enroll_id', $enrolId)->where('subject_id', $two)->delete();
    $sheet = '/admin/exam/exam-marking?' . http_build_query(['faculty' => DB::table('programs')->where('id', $enrol->program_id)->value('faculty_id'), 'program' => $enrol->program_id,
        'session' => $year->id, 'semester' => 0, 'section' => 0, 'subject' => $two, 'type' => $ca->id]);
    // the sheet opens for a course somebody teaches this year
    App\Models\ClassRoutine::create(['teacher_id' => $admin->id, 'subject_id' => $two, 'session_id' => $year->id, 'program_id' => $enrol->program_id,
        'semester_id' => $enrol->semester_id, 'section_id' => $enrol->section_id, 'status' => 1]);
    $html = $page($send('GET', $sheet));
    step('D', 'the warning is shown, with the weight', str_contains($html, 'id="attendance-unrecorded"') && str_contains($html, 'without it they get 0 of the 10'));
    App\Models\StudentAttendance::create(['student_enroll_id' => $enrolId, 'subject_id' => $two, 'date' => now()->toDateString(), 'attendance' => 1, 'created_by' => $admin->id]);
    DB::table('student_enroll_subject as r')->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')->where('e.session_id', $year->id)->where('r.subject_id', $two)->where('e.id', '!=', $enrolId)
        ->pluck('e.id')->each(fn ($id) => App\Models\StudentAttendance::create(['student_enroll_id' => $id, 'subject_id' => $two, 'date' => now()->toDateString(), 'attendance' => 2, 'created_by' => $admin->id]));
    step('D', 'and goes once attendance is recorded', !str_contains($page($send('GET', $sheet)), 'id="attendance-unrecorded"'));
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
