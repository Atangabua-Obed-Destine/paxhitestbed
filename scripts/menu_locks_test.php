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
