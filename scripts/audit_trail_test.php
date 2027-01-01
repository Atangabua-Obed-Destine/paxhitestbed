<?php

/**
 * The audit trail: everything that is written leaves a line, whoever and
 * however wrote it; the line says it in words; nothing secret is in it; and a
 * line that is touched afterwards is noticed. Everything is rolled back.
 *
 *   php scripts/audit_trail_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fee;
use App\Models\JournalEntry;
use App\Models\Student;
use App\Models\SubjectMarking;
use App\Services\Audit\ActionNames;
use App\Services\Audit\Catalogue;
use App\Services\Audit\Narrator;
use App\Services\Audit\Preparer;
use App\Services\Audit\Recorder;
use App\Services\Audit\Seal;
use App\Services\Audit\Secrets;
use App\Services\Audit\Values;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

$passed = $failed = 0;
function check(string $what, bool $ok, $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $what" . (!$ok && $detail !== '' ? ' — ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n";
}
function section(string $t): void { echo "\n$t\n"; }

config(['session.driver' => 'array', 'cache.default' => 'array', 'permission.cache.store' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array', 'app.debug' => false]);
app()->forgetInstance(Spatie\Permission\PermissionRegistrar::class);
// The token is not what is being tested.
app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class { public function handle($r, $n) { return $n($r); } });

$mark = 0;
$since = function () use (&$mark) { return DB::table('audit_logs')->where('id', '>', $mark)->orderBy('id')->get(); };
$from = function () use (&$mark) { $mark = (int) DB::table('audit_logs')->max('id'); };
$lines = fn () => $since()->where('event', '!=', 'action')->values();
$v = fn ($json) => Values::decode($json);
$why = fn ($r) => $r->getStatusCode() . ' ' . (isset($r->exception) && $r->exception ? get_class($r->exception) . ' ' . $r->exception->getMessage() . ' ' . basename($r->exception->getFile()) . ':' . $r->exception->getLine() : '');

/** One page, asked for by this person. */
$streamed = null;
$ask = function (string $method, string $path, array $data = [], $as = null, string $guard = 'web') use ($http, &$streamed) {
    foreach (['web', 'student', 'applicant'] as $g) {
        Auth::guard($g)->forgetUser();
    }
    $request = Request::create($path, $method, $data, [], [], ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0']);
    if ($as) {
        Auth::guard($guard)->setUser($as);
    }
    $response = $http->handle($request);
    $streamed = null;
    if ($response instanceof Symfony\Component\HttpFoundation\StreamedResponse) {
        ob_start();
        $response->sendContent();
        $streamed = ob_get_clean();
    }
    $http->terminate($request, $response);

    return $response;
};

DB::beginTransaction();
try {
    $admin = User::where('status', '1')->where('is_admin', 1)->firstOrFail();
    $other = User::where('status', '1')->where('id', '!=', $admin->id)->firstOrFail();
    $student = Student::whereHas('studentEnrolls')->where('status', '1')->firstOrFail();
    $recorder = app(Recorder::class);

    // ─────────────────────────────────────────────────────────────────────
    section('Every way of writing leaves a line');

    $cat = ExpenseCategory::firstOrFail();
    $from();
    $cat2 = ExpenseCategory::create(['title' => 'Audit test type', 'slug' => 'audit-test-type', 'status' => 1]);
    $l = $lines()->where('table_name', 'expense_categories')->first();
    check('Adding a record', $l && $l->event === 'created' && $v($l->new_values)['title'] === 'Audit test type' && (int) $l->auditable_id === (int) $cat2->id, $l);

    $from();
    $cat2->update(['title' => 'Audit test type B']);
    $l = $lines()->first();
    check('Changing it, with before and after', $l && $l->event === 'updated' && $v($l->old_values) === ['title' => 'Audit test type'] && $v($l->new_values) === ['title' => 'Audit test type B'], $l);

    $from();
    $cat2->update(['title' => 'Audit test type B']);
    $cat2->touch();
    check('Saving without a change leaves none', $lines()->isEmpty(), $lines());

    $from();
    $cat2->title = 'Quiet';
    $cat2->saveQuietly();
    $l = $lines()->first();
    check('Saved "quietly" is recorded too', $l && $l->event === 'updated' && $v($l->old_values)['title'] === 'Audit test type B' && $l->auditable_type === ExpenseCategory::class, $l);

    $from();
    DB::table('expense_categories')->where('id', $cat2->id)->update(['title' => 'Direct']);
    $l = $lines()->first();
    check('Changed straight in the table, with before and after', $l && $v($l->old_values)['title'] === 'Quiet' && $v($l->new_values)['title'] === 'Direct', $l);

    $ids = DB::table('expense_categories')->limit(5)->pluck('id');
    $from();
    ExpenseCategory::whereIn('id', $ids)->update(['description' => 'all of them ' . uniqid()]);
    check('Several changed in one statement are as many lines', $ids->count() > 1 && $lines()->count() === $ids->count() && $lines()->pluck('auditable_id')->sort()->values()->all() == $ids->sort()->values()->all(), $lines()->count());

    config(['audit.row_limit' => 1]);
    $from();
    ExpenseCategory::whereIn('id', $ids)->update(['description' => 'too many ' . uniqid()]);
    $l = $lines();
    check('Too many are one line that says how many', $l->count() === 1 && (int) $l[0]->changes === $ids->count() && isset($v($l[0]->new_values)['description']), $l);
    config(['audit.row_limit' => 200]);

    $from();
    DB::table('expense_categories')->insert([['title' => 'P1', 'slug' => 'p1-a', 'status' => 1], ['title' => 'P2', 'slug' => 'p2-a', 'status' => 1]]);
    check('Two added in one statement are two lines', $lines()->where('event', 'created')->count() === 2, $lines());
    $from();
    DB::table('expense_categories')->whereIn('slug', ['p1-a', 'p2-a'])->delete();
    check('Deleted straight from the table, with what they were', $lines()->where('event', 'deleted')->count() === 2 && $v($lines()[0]->old_values)['title'] === 'P1', $lines());

    $from();
    DB::table('security_settings')->updateOrInsert(['key' => 'audit_test'], ['value' => '1', 'type' => 'string']);
    DB::table('security_settings')->updateOrInsert(['key' => 'audit_test'], ['value' => '2', 'type' => 'string']);
    check('"Change it or add it" is recorded both ways', $lines()->pluck('event')->all() === ['created', 'updated'] && $v($lines()[1]->old_values)['value'] === '1', $lines());

    $fee = Fee::whereNotNull('fee_amount')->firstOrFail();
    $was = (float) $fee->fine_amount;
    $from();
    $fee->increment('fine_amount', 2);
    $l = $lines()->first();
    check('"Add two to it" says what came out', $l && (float) $v($l->old_values)['fine_amount'] === $was && (float) $v($l->new_values)['fine_amount'] === $was + 2, $l);
    $from();
    DB::table('fees')->where('id', $fee->id)->increment('fine_amount', 1);
    $l = $lines()->first();
    check('The same straight in the table', $l && (float) $v($l->new_values)['fine_amount'] === $was + 3, $l);

    $program = \App\Models\Program::firstOrFail();
    $batch = \App\Models\Batch::first() ?? \App\Models\Batch::create(['title' => 'B', 'slug' => 'b', 'start_date' => now(), 'status' => 1]);
    $had = DB::table('batch_program')->where('batch_id', $batch->id)->pluck('program_id')->all(); // also links to programmes that are gone
    $from();
    $batch->programs()->sync([]);
    $batch->programs()->sync([$program->id]);
    $l = $lines()->where('table_name', 'batch_program');
    check('Links between records are recorded', $l->where('event', 'created')->count() === 1 && (int) $v($l->where('event', 'created')->first()->new_values)['program_id'] === (int) $program->id && $l->where('event', 'deleted')->count() === count($had), $l);

    $say = new Narrator();
    $entry = JournalEntry::first();
    if ($entry && method_exists($entry, 'restore')) {
        $from();
        $entry->deleteQuietly();
        $l = $lines()->where('table_name', 'journal_entries')->first();
        check('A record only marked as deleted counts as deleted', $l && $l->event === 'deleted', $l);
        $from();
        $entry->restoreQuietly();
        $l = $lines()->where('table_name', 'journal_entries')->first();
        check('Bringing it back is said so', $l && str_starts_with($say->what(AuditLog::find($l->id)), 'Brought back'), $l ? $say->what(AuditLog::find($l->id)) : 'no line');
    }

    // MySQL removes these by itself
    if (Schema::hasTable('payment_plan_installments')) {
        $plan = DB::table('payment_plans')->first();
        if ($plan) {
            $n = DB::table('payment_plan_installments')->where('payment_plan_id', $plan->id)->count();
            $from();
            \App\Models\PaymentPlan::withoutEvents(fn () => \App\Models\PaymentPlan::find($plan->id)->delete());
            $gone = $n - DB::table('payment_plan_installments')->where('payment_plan_id', $plan->id)->count();
            $l = $lines();
            check("What the database removes along with it is recorded too ($gone)", $l->where('table_name', 'payment_plan_installments')->where('event', 'deleted')->count() === $gone && $l->where('table_name', 'payment_plans')->count() === 1, $l->countBy('table_name'));
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    section('What does not belong in it');

    $from();
    $admin->update(['last_seen_at' => now()->subMinutes(3)]);
    check('"Last seen" leaves no line', $since()->isEmpty(), $since());
    DB::table('jobs')->insert(['queue' => 'x', 'payload' => '{}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);
    DB::table('notifications')->insert(['id' => 'audit-test', 'type' => 'x', 'notifiable_type' => 'x', 'notifiable_id' => 1, 'data' => '{}', 'created_at' => now()]);
    check('Nor does the machinery', $since()->isEmpty(), $since());

    $from();
    $other->password = bcrypt('Brand-New-Pass-9');
    $other->password_text = Illuminate\Support\Facades\Crypt::encryptString('Brand-New-Pass-9');
    $other->save();
    $l = $lines()->first();
    $both = $l ? $l->old_values . $l->new_values : '';
    check('A new password is recorded as changed, and never shown', $l && ($v($l->new_values)['password'] ?? null) === Secrets::HIDDEN && !str_contains($both, '$2y$') && !str_contains($both, substr($other->password_text, 0, 20)), $l);
    check('A reset link in an address is hidden', !str_contains(Secrets::url('https://x.org/student/password/reset/' . str_repeat('a', 64) . '?email=a@b.c'), 'aaaaaaaa') && !str_contains(Secrets::url('https://x.org/p?token=abcdef&page=2'), 'abcdef') && str_contains(Secrets::url('https://x.org/p?token=abcdef&page=2'), 'page=2'), [Secrets::url('https://x.org/student/password/reset/' . str_repeat('a', 64)), Secrets::url('https://x.org/p?token=abcdef&page=2')]);
    check('An exam script code stays anonymous', Secrets::is('anonymous_code') && !Secrets::is('must_change_password') && !Secrets::is('postcode') && !Secrets::is('is_pinned'));

    check('5000 and 5,000.00 are the same money', Values::same('5000.00', 5000) && Values::same(null, '') && Values::same('2026-01-02', '2026-01-02 00:00:00') && Values::same(true, '1'));
    check('0677 and 677 are not the same number', !Values::same('0677', '677') && !Values::same('0', null) && !Values::same('1', '2'));

    // ─────────────────────────────────────────────────────────────────────
    section('Taken back by the database');

    $from();
    try {
        DB::transaction(function () use ($cat) {
            $cat->update(['title' => 'Half way']);
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException $e) {
    }
    $cat->refresh();
    check('A change that was undone leaves no line', $lines()->isEmpty(), $lines());
    $from();
    $cat->update(['description' => 'after the undo ' . uniqid()]);
    $l = $lines()->first();
    check('The next change still finds its place', $l && (!$l->action_id || DB::table('audit_logs')->where('id', $l->action_id)->exists()), $l);

    $missed = Recorder::missedFile();
    $size = is_file($missed) ? filesize($missed) : null;
    $recorder->add('created', 'expenses', Expense::class, 1, null, ['x' => 1], null, ['no_such_column' => 1]);
    clearstatcache();
    check('A line that cannot be written stops nothing, and is kept in a file', is_file($missed) && filesize($missed) > (int) $size);
    if (is_file($missed)) {
        $size === null ? @unlink($missed) : file_put_contents($missed, substr(file_get_contents($missed), 0, $size));
    }

    // ─────────────────────────────────────────────────────────────────────
    section('A page is one action');

    while ($recorder->busy()) {
        $recorder->end();
    }
    $from();
    $r = $ask('POST', '/admin/account/expense-category', ['title' => 'From the page', 'description' => 'x'], $admin);
    $lead = $since()->where('event', 'action')->first();
    check('Saving a form is one action of that person', $since()->where('lead', 1)->count() === 1 && $lead && (int) $lead->user_id === (int) $admin->id && $lead->who === trim($admin->first_name . ' ' . $admin->last_name), [$why($r), $since()]);
    check('With where it came from and how it ended', $lead && $lead->ip_address === '10.1.2.3' && $lead->method === 'POST' && $lead->route === 'admin.expense-category.store' && $lead->outcome === 'done', $lead);
    check('What it changed is under it', $lead && $lines()->where('table_name', 'expense_categories')->where('action_id', $lead->id)->count() === 1, $since());
    check('Summed up when the page was sent', $lead && $lead->prepared && !$lead->routine && $lead->areas === ',money,' && $lead->kinds === ',created,' && (int) $lead->changes === 1 && $lead->subject === 'From the page', $lead);
    $head = $lead ? $say->headline(AuditLog::find($lead->id)) : '';
    check("In words: $head", stripos($head, 'expense categor') !== false && !preg_match('/[_.]/', $head));

    $from();
    $r = $ask('POST', '/admin/account/expense-category', ['title' => ''], $admin);
    $lead = $since()->where('event', 'action')->first();
    check('A form that was sent back is kept as not done, with the reason', $lead && $lead->outcome === 'stopped' && $lead->note && $lead->routine, $lead);

    $from();
    $ask('GET', '/admin/account/expense-category', [], $admin);
    check('Reading a page leaves no line', $since()->isEmpty(), $since());

    $plain = User::where('status', '1')->where('is_admin', '!=', 1)->whereDoesntHave('roles')->first();
    if (!$plain) {
        $plain = $other;
        $plain->is_admin = 0;
        $plain->save();
        $plain->syncRoles([]);
    }
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    $from();
    $r = $ask('GET', '/admin/audit-log', [], $plain);
    $r2 = $ask('GET', '/admin/audit-log', [], $plain);
    $l = $since()->where('event', 'refused')->values();
    check('A door that stayed shut is recorded, once', $r->getStatusCode() === 403 && $r2->getStatusCode() === 403 && $l->count() === 1 && $l[0]->flags === ',refused,' && !$l[0]->routine && (int) $l[0]->user_id === (int) $plain->id, [$why($r), $l]);
    $head = $l->count() ? $say->headline(AuditLog::find($l[0]->id)) : '';
    check("And reads well: $head", str_contains($head, 'not allowed'));

    $from();
    $r = $ask('GET', '/admin/audit-log/export', ['period' => 'today'], $admin);
    $csv = (string) $streamed;
    $l = $since()->where('event', 'downloaded')->first();
    check('Taking a file out is recorded, with its name', $l && str_starts_with((string) $l->note, 'audit_trail_') && !$l->routine && $l->kinds === ',downloaded,', [$why($r), $since()]);
    check('The Excel file has the changes', str_contains($csv, 'From the page'), substr($csv, 0, 400));

    // ─────────────────────────────────────────────────────────────────────
    section('Whoever it was');

    $from();
    $r = $ask('POST', '/admin/login', ['email' => 'nobody@audit.test', 'password' => 'Wrong-Pass-123']);
    $l = $since();
    check('A failed sign-in is one line, with the address that was tried', $l->count() === 1 && $l[0]->event === 'failed_login' && $l[0]->lead && $l[0]->subject === 'nobody@audit.test' && $l[0]->areas === ',access,', [$why($r), $l]);
    check('Without the password', !str_contains(json_encode($l), 'Wrong-Pass'));

    $applicant = Applicant::create(['first_name' => 'Audit', 'last_name' => 'Applicant', 'email' => 'audit@applicant.test', 'password' => bcrypt('Good-Pass-1')]);
    $login = collect(app('router')->getRoutes())->first(fn ($x) => in_array('POST', $x->methods()) && str_contains($x->uri(), 'application') && str_ends_with($x->uri(), 'login'));
    $from();
    $r = $ask('POST', '/' . $login->uri(), ['email' => 'audit@applicant.test', 'password' => 'Bad-Pass-1']);
    $r2 = $ask('POST', '/' . $login->uri(), ['email' => 'audit@applicant.test', 'password' => 'Good-Pass-1']);
    $l = $since()->where('lead', 1)->values();
    check('Applicants signing in are recorded', $l->pluck('event')->all() === ['failed_login', 'logged_in'] && $l[1]->user_type === Applicant::class && $l[1]->who === 'Audit Applicant', [$why($r), $why($r2), $l]);

    $imp = collect(app('router')->getRoutes())->first(fn ($x) => str_ends_with($x->getActionName(), 'StudentController@impersonate'));
    $from();
    $r = $ask($imp->methods()[0], '/' . str_replace(['{id}', '{student}'], $student->id, $imp->uri()), [], $admin);
    $l = $lines()->where('event', 'impersonated')->first();
    check('Staff signing in as a student is recorded, under their own name', $l && (int) $l->user_id === (int) $admin->id && (int) $l->auditable_id === (int) $student->id, [$why($r), $since()]);
    $lead = $since()->where('lead', 1)->first();
    check('And can be found under both', $lead && str_contains((string) $lead->kinds, ',signed_as,') && $lead->about_type === 'student' && (int) $lead->about_id === (int) $student->id, $lead);

    // done by staff inside a student's account
    $request = Request::create('/student/profile', 'PUT');
    $session = app('session')->driver('array');
    $session->put('impersonate_admin_id', $admin->id);
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    Auth::guard('web')->forgetUser();
    Auth::guard('student')->setUser($student);
    $from();
    $recorder->begin($request);
    $student->update(['phone' => '600000001']);
    $recorder->afterwards($recorder->end());
    $lead = $since()->where('lead', 1)->first();
    check('What staff do inside a student’s account names them', $lead && (int) $lead->acting_admin_id === (int) $admin->id && (int) $lead->user_id === (int) $student->id && $lead->flags === ',as_other,', $lead);
    if ($lead) {
        $n = new Narrator();
        $row = AuditLog::find($lead->id);
        $n->prepare([$row]);
        $w = $n->who($row);
        check('In words', str_starts_with($w['name'], trim($admin->first_name)) && str_contains((string) ($w['as'] ?? ''), trim($student->first_name)), $w);
    }
    $session->forget('impersonate_admin_id');
    Auth::guard('student')->forgetUser();

    $from();
    $recorder->beginTask('fees:remind');
    $cat->update(['description' => 'by a task ' . uniqid()]);
    $recorder->afterwards($recorder->end());
    $lead = $since()->where('lead', 1)->first();
    $n = new Narrator();
    $row = $lead ? AuditLog::find($lead->id) : null;
    check('A task is not a person', $row && $n->who($row)['name'] === 'The system' && str_contains($n->headline($row), 'fees remind'), $row ? [$n->who($row), $n->headline($row)] : $since());

    // ─────────────────────────────────────────────────────────────────────
    section('Worth a look');

    $asPerson = function (callable $do) use ($recorder, $admin, $from, $session) {
        $request = Request::create('/admin/account/expense', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0']);
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        Auth::guard('student')->forgetUser();
        Auth::guard('web')->setUser($admin);
        $from();
        $recorder->begin($request);
        $do();
        $id = $recorder->end();
        $recorder->afterwards($id);

        return $id ? DB::table('audit_logs')->find($id) : null;
    };
    $flags = fn ($lead) => array_values(array_filter(explode(',', (string) ($lead->flags ?? ''))));

    $expense = null;
    $new = fn (array $more = []) => tap(new Expense(), fn ($e) => $e->forceFill($more + ['category_id' => $cat->id, 'title' => 'Fuel', 'amount' => 5000, 'date' => now()->toDateString(), 'payment_method' => 1, 'status' => 1])->saveQuietly());
    $lead = $asPerson(function () use (&$expense, $new) { $expense = $new(); });
    check('An ordinary expense is not worth a look', $lead && $flags($lead) === [], $lead);
    $lead = $asPerson(fn () => $expense->forceFill(['amount' => 50000])->saveQuietly());
    check('An amount changed afterwards is', $flags($lead) === ['money_changed'], $lead);
    $lead = $asPerson(fn () => $expense->forceFill(['note' => 'just a note'])->saveQuietly());
    check('A note is not', $lead && $flags($lead) === [], $lead);
    $lead = $asPerson(fn () => $new(['title' => 'Old', 'date' => now()->subDays(60)->toDateString()]));
    check('Dated two months back is', $flags($lead) === ['backdated'], $lead);
    $lead = $asPerson(fn () => DB::table('expenses')->where('id', $expense->id)->delete());
    check('Deleted is', $flags($lead) === ['deleted'] && $lead->subject === 'Fuel', $lead);

    $unpaid = Fee::whereHas('studentEnroll')->firstOrFail();
    DB::table('fees')->where('id', $unpaid->id)->update(['paid_amount' => 0, 'status' => 0]);
    $unpaid->refresh();
    $lead = $asPerson(fn () => $unpaid->forceFill(['paid_amount' => 1000, 'status' => 1])->saveQuietly());
    check('A fee being paid is not', $lead && $flags($lead) === [] && $lead->about_type === 'student', $lead);
    $lead = $asPerson(fn () => $unpaid->forceFill(['paid_amount' => 0, 'status' => 0])->saveQuietly());
    check('A paid fee made unpaid is', $flags($lead) === ['money_changed'], $lead);
    $row = AuditLog::where('action_id', $lead->id)->first() ?? AuditLog::find($lead->id);
    $n = new Narrator();
    $n->prepare([$row]);
    $brief = $n->brief($row);
    check('In money and words', str_contains($brief, '1,000') && str_contains($brief, 'Paid → Unpaid'), $brief);

    $sm = SubjectMarking::whereNotNull('total_marks')->where('total_marks', '>', 0)->first();
    if ($sm) {
        DB::table('subject_markings')->where('id', $sm->id)->update(['workflow_state' => 'published']);
        $lead = $asPerson(fn () => DB::table('subject_markings')->where('id', $sm->id)->update(['total_marks' => $sm->total_marks + 5]));
        check('A result changed after publishing is', $flags($lead) === ['mark_after_publish'] && $lead->areas === ',marks,', $lead);
    }
    $lead = $asPerson(function () use ($student) { $student->password = bcrypt('x' . uniqid()); $student->save(); });
    check('A password set by somebody else is', $flags($lead) === ['password_set_by_other'], $lead);
    $role = Spatie\Permission\Models\Role::where('name', '!=', 'Super Admin')->first();
    $right = Spatie\Permission\Models\Permission::whereNotIn('id', $role->permissions->pluck('id'))->first();
    $lead = $asPerson(fn () => $role->givePermissionTo($right));
    check('A right given is', $flags($lead) === ['rights_changed'] && str_contains((string) $lead->subject, $role->name), $lead);

    // ─────────────────────────────────────────────────────────────────────
    section('The older lines');

    $old = fn (array $more) => DB::table('audit_logs')->insertGetId($more + ['user_id' => $admin->id, 'user_type' => 'App\User', 'event' => 'updated', 'auditable_type' => 'App\User', 'auditable_id' => $admin->id, 'ip_address' => '1.1.1.1',
        'user_agent' => 'Mozilla', 'url' => 'https://paxhi.org/admin/admission/fees-student/pay', 'description' => 'User was updated', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()]);
    $noise = $old(['new_values' => json_encode(json_encode(['last_seen_at' => '2026-01-01'])), 'old_values' => json_encode(json_encode(['last_seen_at' => null])), 'url' => 'https://paxhi.org/admin/dashboard']);
    $a = $old(['auditable_type' => 'App\Models\Fee', 'auditable_id' => $unpaid->id, 'old_values' => json_encode(json_encode(['status' => 0])), 'new_values' => json_encode(json_encode(['status' => 1]))]);
    $b = $old(['event' => 'created', 'auditable_type' => 'App\Models\Transaction', 'auditable_id' => 1, 'new_values' => json_encode(json_encode(['amount' => 5000]))]);
    $asWas = fn () => DB::table('audit_logs')->whereIn('id', [$noise, $a, $b])->get(['id', 'old_values', 'new_values', 'description', 'created_at', 'updated_at', 'user_id'])->toJson();
    $before = $asWas();
    (new Preparer())->backlog();
    [$nl, $al, $bl] = array_map(fn ($id) => DB::table('audit_logs')->find($id), [$noise, $a, $b]);
    check('"User was updated" that says nothing is put aside', $nl->routine && $nl->lead, $nl);
    check('What was done together is one action', !$al->routine && $al->lead && !$bl->lead && (int) $bl->action_id === $a && (int) $al->changes === 2, [$al, $bl]);
    check('Nothing that was recorded has changed', $before === $asWas());

    // ─────────────────────────────────────────────────────────────────────
    section('The page');

    $page = fn (array $q) => $ask('GET', '/admin/audit-log', $q, $admin);
    $r = $page([]);
    check('It opens', $r->getStatusCode() === 200, $why($r));
    foreach ([['area' => 'money', 'kind' => 'created', 'period' => '7'], ['flag' => 'any'], ['flag' => 'deleted', 'night' => 1], ['who' => 'staff:' . $admin->id, 'q' => 'fuel 5000'], ['who' => 'system'], ['who' => 'students'], ['who' => 'applicants'],
        ['about' => 'student:' . $student->id], ['about' => 'staff:' . $other->id], ['record' => 'expense_categories:' . $cat->id], ['period' => 'dates', 'from' => '2026-12-31', 'to' => '2026-01-01'], ['q' => '#' . $a], ['all' => 1, 'period' => 'all'],
        ['period' => ['x'], 'q' => ['y'], 'who' => ['z'], 'about' => 'student:1 or 1', 'record' => "a'b:1"], ['page' => 9999], ['person' => 'zzzzzz'], ['q' => "%_'\\"]] as $q) {
        $r = $page($q);
        check('With ' . urldecode(http_build_query($q)), $r->getStatusCode() === 200, $why($r));
    }
    $r = $page(['person' => $student->student_id]);
    check('A matricule goes straight to that student', $r->isRedirection() && str_contains(urldecode((string) $r->headers->get('Location')), 'about=student:' . $student->id), $why($r) . $r->headers->get('Location'));
    $html = $page(['q' => '#' . $a])->getContent();
    check('A line can be found by its number', str_contains($html, '/audit-log/show/' . $a), substr_count($html, '/audit-log/show/'));
    $r = $ask('GET', '/admin/audit-log/show/' . $a, [], $admin);
    check('An action opens with all it changed', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'Unpaid') && str_contains($r->getContent(), 'line-' . $b), $why($r));
    $r = $ask('GET', '/admin/audit-log/show/' . $b, [], $admin);
    check('A change leads to its action', $r->isRedirection() && str_ends_with((string) $r->headers->get('Location'), '/' . $a . '#line-' . $b), $why($r) . $r->headers->get('Location'));
    $r = $ask('GET', '/admin/audit-log/print', ['period' => 'today'], $admin);
    check('It prints', $r->getStatusCode() === 200, $why($r));
    foreach (['GET /admin/audit-log', 'GET /admin/audit-log/show/' . $a, 'GET /admin/audit-log/print', 'GET /admin/audit-log/export', 'POST /admin/audit-log/check'] as $door) {
        [$m, $p] = explode(' ', $door);
        check("Shut without the right: $door", $ask($m, $p, [], $plain)->getStatusCode() === 403);
    }

    $every = DB::table('audit_logs')->selectRaw('min(id) as id')->groupBy('event', 'table_name')->pluck('id');
    $bad = [];
    foreach ($every as $id) {
        $r = $ask('GET', '/admin/audit-log/show/' . $id, [], $admin);
        if ($r->getStatusCode() >= 400) {
            $bad[$id] = $why($r);
        }
    }
    check('Every kind of line there is can be opened (' . $every->count() . ')', !$bad, $bad);

    // ─────────────────────────────────────────────────────────────────────
    section('The trail guards itself');

    $line = AuditLog::find($a);
    foreach (['changed' => fn () => $line->update(['event' => 'created']), 'deleted' => fn () => $line->delete()] as $how => $try) {
        try {
            $try();
            $stopped = false;
        } catch (LogicException $e) {
            $stopped = true;
        }
        check("The program refuses to have a line $how", $stopped);
    }

    DB::table('audit_seals')->delete();
    DB::table('audit_logs')->where('created_at', '<', now()->subDays(3))->delete();
    $y1 = $old(['created_at' => now()->subDay()->setTime(10, 0), 'new_values' => json_encode(['status' => 1])]);
    $y2 = $old(['created_at' => now()->subDay()->setTime(11, 0), 'new_values' => json_encode(['password' => '$2y$old', 'status' => 1])]);
    $seal = new Seal();
    check('Finished days are sealed, today is not', $seal->sealUpToYesterday() >= 1 && substr((string) DB::table('audit_seals')->max('day'), 0, 10) === now()->subDay()->toDateString(), DB::table('audit_seals')->get());
    check('Untouched, everything agrees', $seal->check() === 0 && $seal->sealUpToYesterday() === 0);
    DB::table('audit_logs')->where('id', $y1)->update(['areas' => ',money,', 'prepared' => 1, 'subject' => 'x']);
    DB::table('audit_logs')->where('id', $y2)->update(['new_values' => json_encode(['password' => Secrets::HIDDEN, 'status' => 1])]);
    check('Names, areas and hidden passwords do not break a seal', $seal->check() === 0);
    DB::table('audit_logs')->where('id', $y1)->update(['new_values' => json_encode(['status' => 0])]);
    check('A line changed behind its back is noticed', $seal->check() === 1);
    $warned = $page([])->getContent();
    DB::table('audit_logs')->where('id', $y1)->update(['new_values' => json_encode(['status' => 1])]);
    check('Put back, it agrees again', $seal->check() === 0);
    check('And the page says so only while it is broken', $warned !== '' && str_contains($warned, 'touched') && !str_contains($page([])->getContent(), 'touched the audit trail'));
    DB::table('audit_logs')->where('id', $y1)->delete();
    check('A line taken out is noticed', $seal->check(35) === 1);
    $r = $ask('POST', '/admin/audit-log/check', [], $admin);
    check('The button checks too', $r->isRedirection() && DB::table('audit_seals')->where('intact', 0)->count() === 1, $why($r));
    DB::table('audit_seals')->where('day', now()->subDay()->toDateString())->update(['line_count' => 1, 'digest' => str_repeat('a', 64)]);
    check('A seal written over is noticed', $seal->check() === 1);

    // ─────────────────────────────────────────────────────────────────────
    section('Nothing without a name');

    $tables = array_map(fn ($r) => array_values((array) $r)[0], DB::select("select table_name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'"));
    $unnamed = array_values(array_diff($tables, array_keys(Catalogue::tables()), Catalogue::ignored()));
    check('Every table has its name and its part of the school (Catalogue)', !$unnamed, $unnamed);
    $wrong = array_filter(Catalogue::tables(), fn ($t) => !isset(Catalogue::AREAS[$t['area']]));
    check('In a part that exists', !$wrong, array_keys($wrong));
    $sentences = (new ReflectionClass(ActionNames::class))->getConstant('SENTENCES');
    $lost = array_filter(array_keys($sentences), fn ($r) => !str_contains($r, ':') && $r !== 'migrate' && !Route::has($r));
    check('Every action with its own sentence still exists', !$lost, array_values($lost));
    $words = [];
    foreach (app('router')->getRoutes() as $route) {
        if ($route->getName() && array_intersect(['POST', 'PUT', 'DELETE'], $route->methods())) {
            $words[$route->getName()] = ActionNames::of($route->getName());
        }
    }
    $odd = array_filter($words, fn ($w) => !$w || preg_match('/[_.]|\d{3}/', $w));
    check('Every page that saves reads as words (' . count($words) . ')', !$odd, array_slice($odd, 0, 10));
} catch (Throwable $e) {
    $failed++;
    echo '  STOPPED  ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n" . substr($e->getTraceAsString(), 0, 1800) . "\n";
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
