<?php
/**
 * End to end: "Results waiting" in the activity bubble and on Exam Publishing.
 *
 *   A. A stale copy (exam_publishing_states) is not announced; the marks are.
 *   B. The page lists the classes waiting, and each link opens that class with
 *      the same courses at that step; a course with one student behind is not counted.
 *   C. The step is taken from the page and the line goes away.
 *   D. Who sees what: no permission, nothing.
 *   E. Final exam: a CA published without a copy for "all sections" counts as published.
 *   F. Payslips, resits, applications, journal, bills: the button opens on the items counted.
 *
 * Always rolled back.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ExamPublishingState as State;
use App\Models\ExamType;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\ResitRequest;
use App\Services\Academic\ResultsWaiting;
use App\Services\Activity\StaffActivity;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$fail = 0;
$n = 0;
function step(string $label, $ok, string $detail = ''): void
{
    global $fail, $n;
    $n++;
    $fail += $ok ? 0 : 1;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
$send = function (string $method, string $uri, array $params = []) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params);
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$bubble = function (User $user) {
    return collect(app(StaffActivity::class)->items(User::find($user->id)))->keyBy('key');
};

DB::beginTransaction();
try {
    $admin = User::role('Super Admin')->where('status', '1')->first();
    Auth::guard('web')->login($admin);
    $final = ExamType::where('status', '1')->where('is_final', true)->first();
    $ca = ExamType::where('status', '1')->where('is_final', false)->first();
    $svc = app(ResultsWaiting::class);

    echo "A. the count\n";
    DB::table('subject_marking_exam_states')->update(['workflow_state' => 'published']);
    DB::table('exam_publishing_states')->whereNotNull('section_id')->limit(56)->update(['workflow_state' => 'approved', 'publish_date' => null]);
    step('56 stale copies, nothing waiting: the bubble says nothing', !$bubble($admin)->keys()->contains(fn ($k) => str_starts_with($k, 'results_')));
    $page = (string) $send('GET', '/admin/exam/exam-publishing')->getContent();
    step('the page says nothing is waiting', str_contains($page, 'No results are waiting for you'));

    // a class of at least 3 listed courses with marks, at "all sections"
    $class = null;
    foreach (DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')
        ->join('exams as x', fn ($j) => $j->on('x.student_enroll_id', '=', 'e.id')->on('x.subject_id', '=', 'm.subject_id')->where('x.exam_type_id', $ca->id)->whereNotNull('x.achieve_marks')->where('x.attendance', 1))
        ->whereIn('e.status', [1, 2])->groupBy('e.program_id', 'e.session_id', 'e.semester_id')
        ->orderByRaw('count(*) desc')->get(['e.program_id', 'e.session_id', 'e.semester_id']) as $c) {
        $marked = DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')
            ->where('e.program_id', $c->program_id)->where('e.session_id', $c->session_id)->where('e.semester_id', $c->semester_id)
            ->groupBy('m.subject_id')->havingRaw('count(*) > 1')->pluck('m.subject_id');
        $listed = $svc->coursesListed((int) $c->program_id, (int) $c->semester_id)->whereIn('id', $marked)
            ->filter(fn ($s) => DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->where('e.program_id', $c->program_id)->where('e.session_id', $c->session_id)->where('e.semester_id', $c->semester_id)->where('x.subject_id', $s->id)->where('x.exam_type_id', $ca->id)->whereNotNull('x.achieve_marks')->exists())->values();
        if ($listed->count() >= 3) {
            $class = $c;
            break;
        }
    }
    $set = function ($subject, $type, string $state, ?int $only = null) use ($class) {
        $ids = DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')
            ->where('e.program_id', $class->program_id)->where('e.session_id', $class->session_id)->where('e.semester_id', $class->semester_id)
            ->where('m.subject_id', $subject->id)->pluck('m.id');
        foreach ($only ? $ids->take($only) : $ids as $id) {
            DB::table('subject_marking_exam_states')->updateOrInsert(['subject_marking_id' => $id, 'exam_type_id' => $type->id], ['workflow_state' => $state]);
        }
    };
    [$one, $two, $three] = [$listed[0], $listed[1], $listed[2]];
    $set($one, $ca, 'approved');
    $set($two, $ca, 'approved');
    $set($three, $ca, 'approved');
    $set($three, $ca, 'draft', 1);
    $items = $bubble($admin);
    step('two courses approved, with no copy of them: the bubble counts 2', ($items['results_approved']['n'] ?? 0) === 2, $items['results_approved']['title'] ?? '-');
    step('a course with one student still a draft is left out', $svc->forUser($admin)->first()->courses->doesntContain($three->code));
    step('one class: the button goes straight to it', str_contains($items['results_approved']['url'], 'program=' . $class->program_id) && str_contains($items['results_approved']['url'], 'step=approved'), $items['results_approved']['sub']);

    echo "B. the page\n";
    $page = (string) $send('GET', '/admin/exam/exam-publishing')->getContent();
    step('the page names the class and its courses', str_contains($page, 'Publish them') && str_contains($page, e($one->code)) && str_contains($page, 'id="waiting"'));
    $open = $send('GET', $items['results_approved']['url']);
    $html = (string) $open->getContent();
    step('the link opens the class', $open->getStatusCode() === 200 && str_contains($html, 'id="coursesTable"'));
    step('it shows exactly the 2 courses at that step', preg_match_all('/<tr[^>]*data-state="approved"/', $html) === 2, (string) preg_match_all('/<tr[^>]*data-state="approved"/', $html));
    step('and asks for the next step', str_contains($html, 'data-from="approved" data-to="published"'));
    step('a made-up step is ignored', !str_contains((string) $send('GET', str_replace('step=approved', 'step[]=x', $items['results_approved']['url']))->getContent(), 'id="nextStepNote"'));
    $set($two, $ca, 'submitted');
    $items = $bubble($admin);
    step('different steps are different lines', ($items['results_approved']['n'] ?? 0) === 1 && ($items['results_submitted']['n'] ?? 0) === 1);

    $set($two, $ca, 'approved');
    $set($two, $final, 'approved');
    $items = $bubble($admin);
    step('several classes: the button goes to the list', str_ends_with($items['results_approved']['url'], 'exam-publishing#waiting') && $items['results_approved']['n'] === 3, $items['results_approved']['sub']);

    echo "C. taking the step\n";
    $send('GET', $svc->forUser($admin)->firstWhere('type.id', $ca->id)->url);
    $send('POST', '/admin/exam/exam-publishing/bulk-transition', [
        'state' => 'published', 'subject_ids' => [$one->id, $two->id], 'program_id' => $class->program_id, 'session_id' => $class->session_id,
        'semester_id' => $class->semester_id, 'section_id' => '', 'exam_type_id' => $ca->id, 'publish_date' => date('Y-m-d'), 'publish_time' => date('H:i'),
    ]);
    $left = $svc->forUser($admin);
    step('published from the page: the CA line is gone', $left->where('type.id', $ca->id)->isEmpty(), 'left ' . $left->count());

    echo "E. final after CA\n";
    DB::table('exam_publishing_states')->where('program_id', $class->program_id)->where('session_id', $class->session_id)->where('semester_id', $class->semester_id)->where('subject_id', $two->id)->where('exam_type_id', $ca->id)->delete();
    step('CA published, no copy kept: still known as published', $svc->caPublished($class->program_id, $class->session_id, $class->semester_id, null, $two->id));
    $set($two, $ca, 'approved');
    step('CA only approved: not published', !$svc->caPublished($class->program_id, $class->session_id, $class->semester_id, null, $two->id));

    echo "D. who sees it\n";
    $lecturer = User::role('Lecturer')->where('status', '1')->get()->first(fn ($u) => !$u->can('exam-publishing-publish') && !$u->can('exam-publishing-check') && !$u->can('exam-publishing-approve'));
    step('no permission, nothing', $lecturer && $svc->forUser($lecturer)->isEmpty() && !$bubble($lecturer)->has('results_approved'));

    echo "F. the other buttons\n";
    $setting = PayrollSetting::current();
    $staff = User::where('status', '1')->whereNotNull('salary_type')->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Super Admin', 'Admin']))->first();
    Payroll::where('status', '0')->update(['approved_at' => now()]);
    $tpl = (array) DB::table('payrolls')->first();
    unset($tpl['id']);
    DB::table('payrolls')->insert(['user_id' => $staff->id, 'salary_month' => '2019-02-01', 'salary_type' => $staff->salary_type, 'status' => 0, 'approved_at' => null, 'approved_by' => null] + $tpl);
    $setting->forceFill(['require_approval' => false])->save();
    step('approval switched off: no payslip to approve', !$bubble($admin)->keys()->contains(fn ($k) => str_starts_with($k, 'payroll')));
    $setting->forceFill(['require_approval' => true])->save();
    $pay = $bubble($admin)->first(fn ($i) => str_starts_with($i['key'], 'payroll_'));
    $html = (string) $send('GET', $pay['url'] ?? '/')->getContent();
    step('switched on: the button opens on that month, with Approve', $pay && str_contains($pay['sub'], 'February 2019') && str_contains($html, '/payroll-approve/'), $pay['sub'] ?? '-');

    $r = ResitRequest::whereNotNull('student_enroll_id')->orderBy('id')->first();
    ResitRequest::whereIn('workflow_state', ['requested', 'awaiting_payment', 'finance_review'])->update(['workflow_state' => 'cancelled']);
    DB::table('resit_requests')->where('id', $r->id)->update(['workflow_state' => 'awaiting_payment', 'session_id' => DB::table('sessions')->where('current', '!=', 1)->value('id')]);
    $item = $bubble($admin)['resits_awaiting_payment'] ?? null;
    $html = (string) $send('GET', $item['url'] ?? '/')->getContent();
    $name = $r->studentEnroll->student->first_name ?? '';
    step('a resit request of an older year is on the page opened', $item && $name !== '' && str_contains($html, e($name)), $item['sub'] ?? '-');

    foreach ($bubble($admin) as $key => $i) {
        if ($i['url']) {
            $code = $send('GET', $i['url'])->getStatusCode();
            step("the button of \"$key\" opens", $code === 200, (string) $code);
        }
    }
} catch (\Throwable $e) {
    step('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
}

echo "\n" . ($n - $fail) . " of $n passed\n";
exit($fail ? 1 : 0);
