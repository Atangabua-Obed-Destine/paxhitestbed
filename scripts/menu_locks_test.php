<?php

/**
 * Pages whose right used to control only the menu, or that asked for none: without it they stay shut,
 * with it they open. Rolled back: php scripts/menu_locks_test.php
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

config(['session.driver' => 'array', 'cache.default' => 'array', 'permission.cache.store' => 'array']);
app()->forgetInstance(Spatie\Permission\PermissionRegistrar::class);
// The token is not what is being tested.
app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class { public function handle($r, $n) { return $n($r); } });

$pages = [
    'student-form-a2-view' => ['GET student-form-a2.index', 'GET student-form-a2.preview', 'GET student-form-a2.download', 'POST student-form-a2.bulk'],
    'student-form-a3-view' => ['GET student-form-a3.index', 'GET student-form-a3.preview', 'GET student-form-a3.download', 'POST student-form-a3.bulk', 'POST student-form-a3.toggle-result-access'],
    'form-a2-setting-view' => ['GET form-a2-setting.index', 'POST form-a2-setting.update'],
    'form-a3-setting-view' => ['GET form-a3-setting.index', 'POST form-a3-setting.update'],
    'form-a2-access-view' => ['GET form-a2-access.index', 'POST form-a2-access.update', 'POST form-a2-access.bulk-update'],
    'partial-payment-report-view' => ['GET partial-payment-report.index', 'GET partial-payment-report.export'],
    'payment-account-report-cashflow' => ['GET payment-account-report.cashflow'],
    'payment-account-report-summary' => ['GET payment-account-report.summary'],
    'fees-student-report' => ['GET student-credits.index', 'GET student-credits.show'],
    'fees-student-quick-received' => ['POST student-credits.request-refund', 'POST student-credits.approve-refund', 'POST student-credits.reject-refund', 'POST student-credits.process-refund', 'POST student-credits.apply-to-fee'],
    'payment-receipt-verify' => ['GET installment-payment-verification.show', 'POST installment-payment-verification.approve', 'POST installment-payment-verification.reject'],
    'fixed-asset-list' => ['GET fixed-assets.register', 'GET fixed-assets.depreciation-report', 'GET fixed-assets.depreciation-summary'],
    'fixed-asset-dispose' => ['POST fixed-assets.dispose'],
    // Posting it is not tried with the right: on a live site it would really be worked out.
    'fixed-asset-depreciation' => ['POST fixed-assets.calculate-depreciation', 'POST fixed-assets.post-depreciation'],
    'income-view' => ['GET income.report'],
    'expense-view' => ['GET expense.report'],
    'payment-account-report-statement' => ['GET payment-account-report.unlinked', 'GET payment-account-report.statement', 'POST payment-account-report.link'],
];

// The live sites serve staff on staff.<school>; the testbed has one address for all.
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed')) { $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host); }

$ok = 0; $bad = 0;
$check = function (string $what, bool $yes) use (&$ok, &$bad) { $yes ? $ok++ : $bad++; if (!$yes) { echo "FAIL  $what\n"; } };

// ── Every staff address asks for a right, or is on this list for a reason ──
// A new page without a lock fails here.
$known = [
    // signing in, the app, and what belongs to the person
    '2fa.verify', '2fa.verify.submit', '2fa.resend', 'pwa.manifest', 'pwa.offline', 'pwa.sw', '', 'dashboard.index', 'search',
    'my-payslips.index', 'my-payslips.show', 'my-payslips.pdf', 'staff-daily-attendance.my-attendance',
    // the person's own yes or no to messages from the school
    'profile.whatsapp.mine', 'profile.whatsapp',
    // mail to oneself; who may write to whom is checked in the mailbox service
    'mailbox.index', 'mailbox.search', 'mailbox.audience', 'mailbox.broadcast',
    // the activity bubble: each task checks the right of the screen it stands for
    'activity', 'activity.ask', 'activity.task.payment.students', 'activity.task.payment.student', 'activity.task.payment.spread', 'activity.task.payment.save', 'activity.task.receipts',
    // runs the action itself, with its own lock, and takes it back
    'review.dry-run',
    // lists and numbers the forms fill themselves with
    'program-semester-fee.get-programs', 'program-semester-fee.get-semester-types', 'program-semester-fee.get-semesters', 'program-semester-fee.get-fee-categories',
    'chart-of-accounts.by-class', 'student.generate-id', 'user.generate-id', 'exam-attendance.check-status', 'exam-marking.check-status', 'editor.upload-image',
    // each step of the marks asks for its right in SubjectMarkingWorkflowService
    'subject-marking.bulk-transition', 'subject-marking.unpublish', 'subject-marking.republish',
    // do nothing
    'student-transfer-in.destroy', 'student-transfer-out.destroy', 'student-leave-manage.create', 'student-leave-manage.store', 'student-leave-manage.edit',
];
$asks = '/->can\(|canAny|hasRole|hasPermission|authorize|abort\(403|abort_unless|abort_if|403/';
foreach (app('router')->getRoutes() as $route) {
    $name = (string) $route->getName();
    if (!str_starts_with($name, 'admin.') || !str_contains($route->getActionName(), '@')) { continue; }
    [$class, $method] = explode('@', $route->getActionName());
    if (!method_exists($class, $method)) { continue; }
    if (preg_match('/permission:/', implode(' ', array_filter($route->gatherMiddleware(), 'is_string')))) { continue; }
    $m = new ReflectionMethod($class, $method);
    $body = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    if (preg_match($asks, $body)) { continue; }
    $check(substr($name, 6) . ' asks for a right', in_array(substr($name, 6), $known, true));
}

// ── The right each of these asks for ──
$asksFor = [
    'fiscal-years.close' => 'accounting-period-close', 'fiscal-years.reopen' => 'accounting-period-reopen', 'fiscal-years.set-active' => 'accounting-period-edit',
    'tax-group.bracket.store' => 'tax-setting-create', 'tax-group.bracket.update' => 'tax-setting-edit', 'tax-group.bracket.destroy' => 'tax-setting-delete',
    'general-ledger.account' => 'general-ledger-view', 'general-ledger.by-class' => 'general-ledger-view', 'general-ledger.export-pdf' => 'general-ledger-export', 'general-ledger.export-excel' => 'trial-balance-export',
    'general-ledger.financial-report' => 'balance-sheet-export',
    'general-ledger.balance-sheet-pdf' => 'balance-sheet-export', 'general-ledger.balance-sheet-excel' => 'balance-sheet-export',
    'general-ledger.income-statement-pdf' => 'income-statement-export', 'general-ledger.income-statement-excel' => 'income-statement-export',
    'exam-publishing.download-pdf' => 'exam-publishing-view', 'exam-publishing.download-marks-pdf' => 'exam-publishing-view', 'exam-publishing.export-draft-results' => 'exam-publishing-view', 'exam-publishing.history' => 'exam-publishing-view',
    'resit-requests.toggle-window' => 'resit-request-transition', 'resit-requests.sync-stuck' => 'resit-request-transition', 'resit-requests.sync-stuck.execute' => 'resit-request-transition',
    'catholic-student.export' => 'catholic-student-view', 'catholic-student.print' => 'catholic-student-view',
    'application.preview' => 'application-view', 'application.status-update' => 'application-edit', 'application.acceptance-letter.download' => 'application-edit', 'application.acceptance-letter.resend' => 'application-edit',
    'class-routine.joint' => 'class-routine-create', 'class-routine.joint.store' => 'class-routine-create', 'exam-routine.joint' => 'exam-routine-create', 'exam-routine.joint.store' => 'exam-routine-create', 'exam-routine.schedule-overview' => 'exam-routine-view',
    'exam-marking.attendance-migration' => 'exam-marking', 'subject-marking.history' => 'subject-marking', 'results-summary.course-marksheet' => 'results-summary-view', 'results-summary.export-course-marksheet' => 'results-summary-view',
    'budget.submit' => 'budget-edit', 'budget.allocations-data' => 'budget-view', 'recurring-entries.duplicate' => 'recurring-entry-create', 'recurring-entries.upcoming' => 'recurring-entry-list', 'year-end-closing.preview' => 'year-end-closing-list',
    'translation.update.json' => 'translations-create', 'translation.update.json.key' => 'translations-create', 'marketing.dynamic-popup.toggle-pinned' => 'dynamic-popup-edit', 'marksheet.bulk' => 'marksheet-view',
    'audit-log.print' => 'audit-log-export', 'audit-log.export' => 'audit-log-export', 'audit-log.check' => 'audit-log-view', 'audit-log.show' => 'audit-log-view', 'resource.download' => 'resource-view', 'payment-plan.get-student-fees' => 'payment-plan.create',
];
foreach ($asksFor as $name => $right) {
    $route = app('router')->getRoutes()->getByName("admin.$name");
    $asked = $route ? implode(' ', array_filter($route->gatherMiddleware(), 'is_string')) : '';
    $check("$name asks for $right", (bool) preg_match('/permission:(\S*\|)?' . preg_quote($right, '/') . '(\||\s|$)/', $asked));
    $check("$right exists", DB::table('permissions')->where('name', $right)->exists());
}

DB::beginTransaction();
$person = User::where('is_admin', 0)->where('status', '1')->get()->first(fn ($u) => !$u->canAny(array_keys($pages)));
if (!$person) { echo "nobody without these rights to test with\n"; exit(1); }

$open = function (string $page) use ($app, $http, $person, $host) {
    [$method, $name] = explode(' ', $page);
    $route = app('router')->getRoutes()->getByName('admin.' . $name);
    // No record has the number 0: the lock must answer before the record is looked for.
    $url = "https://$host/" . preg_replace('/\{\w+\}/', '0', $route->uri());
    Auth::forgetGuards();
    Auth::guard('web')->setUser(User::find($person->id));
    $request = Illuminate\Http\Request::create($url, $method, $method === 'POST' ? ['reviewed' => 1] : [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']);
    $session = app('session')->driver('array'); $session->flush(); $session->start(); $request->setLaravelSession($session);
    $level = ob_get_level(); ob_start();
    $code = $http->handle($request)->getStatusCode();
    while (ob_get_level() > $level) { ob_end_clean(); }

    return $code;
};

foreach ($pages as $right => $list) {
    foreach ($list as $page) {
        if ($page === 'POST fixed-assets.dispose') { // the asset is looked for first, so ask the route itself
            $check('fixed-assets.dispose asks for its right', in_array("permission:$right", app('router')->getRoutes()->getByName('admin.fixed-assets.dispose')->gatherMiddleware(), true));
            continue;
        }
        $code = $open($page); $check("without $right: $page gave $code", $code === 403);
    }
}

foreach ($asksFor as $name => $right) {
    $route = app('router')->getRoutes()->getByName("admin.$name");
    if (str_contains($route->uri(), '{') || User::find($person->id)->canAny([$right, 'exam-routine-create', 'exam-routine-print'])) { continue; }
    $code = $open(array_values(array_diff($route->methods(), ['HEAD']))[0] . ' ' . $name);
    $check("without $right: $name gave $code", $code === 403);
}

// The same person, given each right directly, gets in (an empty form is sent back, record 0 is not found).
foreach ($pages as $right => $list) {
    DB::table('model_has_permissions')->insert(['permission_id' => DB::table('permissions')->where('name', $right)->value('id'), 'model_type' => User::class, 'model_id' => $person->id]);
}
app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
foreach ($pages as $right => $list) {
    foreach ($list as $page) { if ($right === 'fixed-asset-depreciation') { continue; } $code = $open($page); $check("with $right: $page gave $code", in_array($code, str_ends_with($page, '.summary') ? [200, 500] : [200, 302, 404], true)); } // the summary page was never built
}
DB::rollBack();

Auth::forgetGuards();
$r = $http->handle(Illuminate\Http\Request::create(url('verify-form-a3/no-such-code'), 'GET'));
$check('the public check of a printed Form A3 stays open (' . $r->getStatusCode() . ')', $r->getStatusCode() === 200);

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
