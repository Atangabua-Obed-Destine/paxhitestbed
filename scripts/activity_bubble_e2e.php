<?php
/**
 * End to end: the activity bubble replaces the chat assistant.
 *
 *   A. The chat assistant is gone: routes, tables, permissions, the widget on
 *      every layout, the public website included.
 *   B. Staff: the bubble on every page; the list shows a queue only to who may
 *      act on it (a staff leave request: the HR officer sees it, a lecturer
 *      does not), counts grow, a lecturer's class left open is "not finished".
 *   C. Students: the bubble and its list (an overdue fee, a live class), and
 *      the staff list is out of a student's reach.
 *   D. Applicants: an unfinished application asks to be finished.
 *   E. Ask: off, the daily limit, the answer made safe (escaped, links only
 *      from the person's own list), validation; ASK_LIVE=1 asks Gemini once.
 *   F. The settings screen: shown, saved, closed to those without the right.
 *
 * Rolled back unless E2E_COMMIT=1 (nothing here is meant to be kept).
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ActivitySetting;
use App\Models\Applicant;
use App\Models\Student;
use App\Services\Activity\AskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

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
$send = function (string $method, string $uri, array $params = [], bool $json = false) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params);
    if ($json) {
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$json = fn ($res) => json_decode((string) $res->getContent(), true) ?: [];
$keys = fn ($data) => array_column($data['items'] ?? [], null, 'key');
$as = function (string $guard, $who) {
    foreach (['web', 'student', 'applicant'] as $g) {
        Auth::guard($g)->logout();
    }
    if ($who) {
        Auth::guard($guard)->login($who);
    }
};

DB::beginTransaction();
try {
    $admin = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
    $lecturer = App\User::whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->where('status', 1)
        ->get()->first(fn ($u) => !$u->can('staff-leave-manage-edit'));
    $student = Student::findOrFail(30);
    $student->forceFill(['login' => 1, 'must_change_password' => 0])->save();
    $enroll = $student->currentEnroll;

    echo "\nA. The chat assistant is gone\n";
    step('A', 'no chat routes', !Route::has('chat.message') && !Route::has('admin.chat-setting.index'));
    step('A', 'no chat tables', !Schema::hasTable('chat_settings') && !Schema::hasTable('chat_conversations') && !Schema::hasTable('chat_messages') && !Schema::hasTable('chat_knowledge_entries'));
    step('A', 'no chat permissions', DB::table('permissions')->where('name', 'like', 'chat-%')->count() === 0);
    step('A', 'no chat code left', !is_dir(base_path('app/Services/Chat')) && !file_exists(resource_path('views/components/chat-widget.blade.php')));
    $as('web', null);
    $home = $send('GET', '/');
    step('A', 'the public website has neither the chat nor the bubble', !str_contains((string) $home->getContent(), 'pax-chat') && !str_contains((string) $home->getContent(), 'pax_act'), 'HTTP ' . $home->getStatusCode());
    step('A', 'POST /chat/message is no longer an address', $send('POST', '/chat/message', ['message' => 'hi'], true)->getStatusCode() === 404);

    echo "\nB. Staff\n";
    $as('web', $admin);
    $page = (string) $send('GET', '/admin')->getContent();
    step('B', 'the staff dashboard carries the bubble', str_contains($page, 'id="pax_act"') && str_contains($page, '"portal":"staff"') && !str_contains($page, 'pax-chat'));
    step('B', 'and its script and styles', str_contains($page, 'activity-bubble.js') && str_contains($page, 'activity-bubble.css'));
    Illuminate\Support\Facades\Cache::forget('activity:staff:' . $admin->id);
    $cold = (string) $send('GET', '/admin')->getContent();
    step('B', 'a page never waits for the list: not in the cache, the bubble fetches it after', str_contains($cold, '"pending":true'));

    $type = DB::table('leave_types')->value('id') ?? 1;
    $leaveCount = App\Models\Leave::where('status', 0)->count();
    DB::table('leaves')->insert(['type_id' => $type, 'user_id' => $lecturer->id, 'apply_date' => today(), 'from_date' => today()->addDays(3), 'to_date' => today()->addDays(5), 'reason' => 'E2E', 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $r = $send('GET', '/admin/activity?fresh=1', [], true);
    $d = $json($r);
    $item = $keys($d)['leave_staff'] ?? null;
    step('B', 'GET /admin/activity answers JSON', $r->getStatusCode() === 200 && ($d['on'] ?? false) && isset($d['poll']), 'poll ' . ($d['poll'] ?? '?'));
    step('B', 'a staff leave request needs the HR officer now', $item && $item['group'] === 'now' && $item['n'] === $leaveCount + 1 && str_contains($item['url'], '/admin/leave/leave-manage'), $item['title'] ?? 'missing');
    DB::table('leaves')->insert(['type_id' => $type, 'user_id' => $lecturer->id, 'apply_date' => today(), 'from_date' => today()->addDays(8), 'to_date' => today()->addDays(9), 'reason' => 'E2E 2', 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $item2 = $keys($json($send('GET', '/admin/activity?fresh=1', [], true)))['leave_staff'] ?? null;
    step('B', 'a second request raises the count (the bubble chimes on a count that grows)', $item2 && $item2['n'] === $item['n'] + 1);
    step('B', 'needs counts the "now" lines', ($d['needs'] ?? -1) === count(array_filter($d['items'], fn ($i) => $i['group'] === 'now')));

    $subject = DB::table('class_routines')->where('teacher_id', $lecturer->id)->first() ?? DB::table('class_routines')->first();
    DB::table('class_sessions')->insert(['teacher_id' => $lecturer->id, 'subject_id' => $subject->subject_id, 'program_id' => $subject->program_id,
        'session_id' => $subject->session_id, 'semester_id' => $subject->semester_id, 'date' => today()->subDay(), 'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '10:00:00', 'actual_start_time' => '08:05:00', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
    $as('web', $lecturer);
    $ld = $json($send('GET', '/admin/activity?fresh=1', [], true));
    $lk = $keys($ld);
    $open = collect($ld['items'] ?? [])->first(fn ($i) => str_starts_with($i['key'], 'session_') && $i['group'] === 'unfinished');
    step('B', "a lecturer's class left open yesterday is not finished", (bool) $open, $open['title'] ?? 'missing');
    step('B', 'a lecturer does not see the staff leave queue', !isset($lk['leave_staff']), $lecturer->email);

    echo "\nC. Students\n";
    $as('student', $student);
    $spage = $send('GET', '/student/mailbox');
    $sp = (string) $spage->getContent();
    step('C', 'a student page carries the bubble', str_contains($sp, 'id="pax_act"') && str_contains($sp, '"portal":"student"') && !str_contains($sp, 'pax-chat'), 'HTTP ' . $spage->getStatusCode());
    $cat = DB::table('fees_categories')->value('id');
    DB::table('fees')->insert(['student_enroll_id' => $enroll->id, 'category_id' => $cat, 'fee_amount' => 12345, 'fine_amount' => 0, 'discount_amount' => 0,
        'paid_amount' => 0, 'assign_date' => today()->subMonth(), 'due_date' => today()->subDays(2), 'status' => '0', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('class_sessions')->insert(['teacher_id' => $lecturer->id, 'subject_id' => $subject->subject_id, 'program_id' => $enroll->program_id,
        'session_id' => $enroll->session_id, 'semester_id' => $enroll->semester_id, 'section_id' => null, 'date' => today(), 'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '23:00:00', 'actual_start_time' => '08:00:00', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
    $sd = $json($send('GET', '/student/activity?fresh=1', [], true));
    $sk = $keys($sd);
    step('C', 'GET /student/activity answers JSON', ($sd['on'] ?? false) && isset($sd['items']));
    step('C', 'an overdue fee needs the student now', isset($sk['fees_overdue']) && $sk['fees_overdue']['group'] === 'now', $sk['fees_overdue']['title'] ?? 'missing');
    step('C', 'a class running now in their class group: "Join"', (bool) collect($sd['items'])->first(fn ($i) => str_starts_with($i['key'], 'live_') && $i['label'] === __('Join')));
    step('C', 'no staff queue reaches a student', !isset($sk['leave_staff']) && !isset($sk['results_approved']));
    $sr = $send('GET', '/admin/activity', [], true);
    step('C', "the staff list is out of a student's reach", in_array($sr->getStatusCode(), [302, 401], true), 'HTTP ' . $sr->getStatusCode());

    echo "\nD. Applicants\n";
    $applicant = Applicant::whereHas('applications')->firstOrFail();
    $application = $applicant->applications()->latest('id')->first();
    DB::table('applications')->where('id', $application->id)->update(['stage' => 'draft', 'draft_progress' => 40]);
    DB::table('applications')->where('id', $application->id)->update(['admission_fee_id' => null]);
    $as('applicant', $applicant);
    $ad = $json($send('GET', '/application/activity?fresh=1', [], true));
    $draft = $keys($ad)['app' . $application->id . '_draft'] ?? null;
    step('D', 'an unfinished application asks to be finished', $draft && $draft['group'] === 'unfinished' && str_contains($draft['sub'], '40%'), $draft['title'] ?? json_encode($ad));
    $apage = (string) $send('GET', '/application/dashboard')->getContent();
    step('D', 'the application portal carries the bubble', str_contains($apage, 'id="pax_act"') && str_contains($apage, '"portal":"applicant"') && !str_contains($apage, 'pax-chat'));

    echo "\nE. Ask\n";
    $settings = ActivitySetting::current();
    $settings->update(['ask_student' => false]);
    $as('student', $student);
    $off = $json($send('POST', '/student/activity/ask', ['question' => 'How much do I owe?'], true));
    step('E', 'switched off: no answer, and nothing sent', ($off['ok'] ?? true) === false && str_contains($off['message'] ?? '', 'switched off'));
    $page = (string) $send('GET', '/student/mailbox')->getContent();
    step('E', 'and the bubble shows no Ask box', !str_contains($page, 'id="pax_ask_view"'));
    $settings->update(['ask_student' => true, 'limit_student' => 1]);
    DB::table('ask_questions')->insert(['portal' => 'student', 'person_id' => $student->id, 'answered' => true, 'created_at' => now()]);
    $used = $json($send('POST', '/student/activity/ask', ['question' => 'How much do I owe?'], true));
    $hasKey = (bool) config('services.gemini.api_key');
    step('E', 'the daily limit is kept', ($used['ok'] ?? true) === false && ($used['left'] ?? -1) === 0 && str_contains($used['message'] ?? '', 'today'), $hasKey ? '' : 'no key: switched-off message instead');
    $bad = $send('POST', '/student/activity/ask', ['question' => str_repeat('x', 700)], true);
    step('E', 'a question over 600 characters is refused', $bad->getStatusCode() === 422);

    $svc = app(AskService::class);
    $safe = $svc->parse(json_encode(['answer' => "**Owed:** <script>alert(1)</script>\n- one\n- two", 'links' => ['fees', 'evil', 'http://x'], 'follow_up' => ['Next?']]),
        ['fees' => ['Fees', 'http://localhost/student/fees']]);
    step('E', 'an answer is escaped', !str_contains($safe['html'], '<script>') && str_contains($safe['html'], '&lt;script&gt;') && str_contains($safe['html'], '<b>Owed:</b>'));
    step('E', 'lists come through as lists', str_contains($safe['html'], '<ul><li>one</li><li>two</li></ul>'));
    step('E', 'links only from the allowed keys', $safe['links'] === [['Fees', 'http://localhost/student/fees']]);
    step('E', 'not JSON: the text is still shown, escaped', str_contains($svc->parse('plain <b>text</b>', [])['html'], '&lt;b&gt;'));

    $brief = app(App\Services\Activity\AskBrief::class)->for('staff', $lecturer);
    $offered = collect($brief['facts']['screens_you_can_open'] ?? [])->pluck('screen');
    step('E', "a lecturer's brief offers no screen their role does not open", !$offered->contains('Verify payments') || $lecturer->can('payment-receipt-verify'), $offered->implode(', '));
    $sb = app(App\Services\Activity\AskBrief::class)->for('student', $student);
    step('E', "a student's brief holds their own fees and no other student", collect($sb['facts']['fees'])->contains(fn ($f) => $f['amount'] == 12345) && !str_contains(json_encode($sb), '"matricule":"' . optional(Student::where('id', '!=', $student->id)->first()->currentEnroll)->matricule . '"'));

    if (getenv('ASK_LIVE') === '1' && $hasKey) {
        $settings->update(['limit_student' => 50]);
        $live = $json($send('POST', '/student/activity/ask', ['question' => 'How much do I owe that is overdue?', 'history' => []], true));
        step('E', 'live: Gemini answers from the brief', ($live['ok'] ?? false) && str_contains(str_replace([' ', ',', '.'], '', $live['text'] ?? ''), '12345'), mb_substr($live['text'] ?? ($live['message'] ?? ''), 0, 120));
    }

    echo "\nF. Settings\n";
    $as('web', $admin);
    $set = $send('GET', '/admin/setting/activity');
    step('F', 'the settings screen opens', $set->getStatusCode() === 200 && str_contains((string) $set->getContent(), 'Questions per person per day'), 'HTTP ' . $set->getStatusCode());
    $menu = (string) $send('GET', '/admin')->getContent();
    step('F', 'Settings menu: "Activity bubble", no chat entries', str_contains($menu, 'admin/setting/activity') && !str_contains($menu, 'admin/chat'));
    $send('POST', '/admin/setting/activity', ['ask_staff' => 1, 'limit_staff' => 40, 'limit_student' => 12, 'limit_applicant' => 5]);
    $fresh = ActivitySetting::current()->fresh();
    step('F', 'saving keeps the switches and limits', $fresh->ask_staff && !$fresh->ask_student && !$fresh->ask_applicant && $fresh->limit_staff === 40 && $fresh->limit_student === 12 && $fresh->limit_applicant === 5);
    $as('web', $lecturer);
    $denied = $send('GET', '/admin/setting/activity');
    step('F', 'a lecturer cannot open the settings', $denied->getStatusCode() !== 200 || !str_contains((string) $denied->getContent(), 'Questions per person per day'), 'HTTP ' . $denied->getStatusCode());

    $ws = file_get_contents(public_path('dashboard/js/workspace.js'));
    step('F', 'the staff workspace shows the count in its status bar', str_contains($ws, "'pax:activity'") && !str_contains($ws, 'pax-chat'));
} finally {
    if (getenv('E2E_COMMIT') === '1') {
        DB::commit();
    } else {
        DB::rollBack();
    }
}

$failed = array_filter($log, fn ($l) => !$l['ok']);
echo "\n" . (count($log) - count($failed)) . ' of ' . count($log) . " checks passed\n";
exit($failed ? 1 : 0);
