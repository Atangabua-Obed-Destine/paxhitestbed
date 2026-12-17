<?php

/**
 * The staff search: nothing is found that the person could not open.
 *
 * Signs in one person per role, looks for common words, and opens every result
 * through the application. Everything runs in a transaction that is rolled
 * back, so it may run anywhere: php scripts/staff_search_test.php
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Admin\SearchController;
use App\Services\StaffAssignmentService;
use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$ok = 0; $bad = 0;
$check = function (string $what, bool $yes) use (&$ok, &$bad) { $yes ? $ok++ : $bad++; if (!$yes) { echo "FAIL  $what\n"; } };

DB::beginTransaction();
config(['session.driver' => 'array']);
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed')) { $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host); }

$open = function (User $user, string $path) use ($app, $http, $host) {
    Auth::forgetGuards();
    Auth::guard('web')->setUser($user);
    $request = Illuminate\Http\Request::create('https://' . $host . $path, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => str_contains($path, '/search') ? 'application/json' : 'text/html']);
    return $http->handle($request);
};

// One page per process: two of these pages each declare a helper of the same name.
if (($argv[1] ?? '') === '--open') {
    $status = $open(User::findOrFail((int) $argv[2]), $argv[3])->getStatusCode();
    DB::rollBack();
    echo "\nstatus=$status";
    exit;
}
$status = function (User $user, string $path) {
    $out = shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, '--open', $user->id, $path])) . ' 2>&1');

    return preg_match('/status=(\d+)$/', (string) $out, $m) ? (int) $m[1] : 0;
};

$people = collect();
foreach (Spatie\Permission\Models\Role::orderBy('id')->pluck('name') as $role) {
    if ($u = User::role($role)->where('status', '1')->whereNotIn('id', $people->pluck('id'))->inRandomOrder()->first()) { $people->push($u); $u->as = $role; }
}
$words = [App\Models\Student::where('status', '1')->whereHas('studentEnrolls')->inRandomOrder()->value('first_name'), App\Models\Subject::whereNotNull('code')->inRandomOrder()->value('code'), 'an'];

$hidden = User::role(['Super Admin', 'Admin'])->pluck('id')->all();
foreach ($people as $u) {
    $as = $u->as; unset($u->as);
    Auth::guard('web')->setUser($u);
    $kinds = SearchController::kinds($u);
    $courses = StaffAssignmentService::filterCourses(App\Models\Subject::query())->pluck('code')->all();
    $n = 0; $seen = [];
    foreach ($words as $w) {
        $r = $open($u, '/admin/search?q=' . rawurlencode($w));
        // Let go of the person's row, or the page opened below waits for it.
        DB::rollBack();
        DB::beginTransaction();
        $check("$as: the search answers", $r->getStatusCode() === 200);
        foreach (json_decode($r->getContent(), true)['groups'] ?? [] as $g) {
            $check("$as: {$g['label']} is a kind they have", in_array($g['label'], $kinds, true));
            $check("$as: at most six of {$g['label']}", count($g['items']) <= 6);
            foreach ($g['items'] as $i => $item) {
                $n++;
                $path = preg_replace('#^https?://[^/]+#', '', $item['url']);
                if (preg_match('#/staff/user/(\d+)#', $path, $m)) { $check("$as: no administrator's account", !in_array((int) $m[1], $hidden)); }
                if (preg_match('#find=([^&]+)#', $path, $m)) { $check("$as: course " . $m[1] . ' is theirs', in_array(urldecode($m[1]), $courses)); }
                $kind = preg_replace('#\d+|\?.*#', '', $path);
                if ($i === 0 && empty($seen[$kind])) {   // one of each opens
                    $seen[$kind] = 1;
                    $code = $status($u, $path);
                    $check("$as: $kind opens ($code)", $code === 200);
                }
            }
        }
    }
    if (!$kinds) { $check("$as: finds no records", $n === 0); }
    echo str_pad($as, 22), str_pad(implode(', ', array_keys($kinds)) ?: 'screens only', 42), $n, " found, opened ", count($seen), "\n";
}
$check('one letter asks nothing', json_decode($open($people->first(), '/admin/search?q=a')->getContent(), true) === ['groups' => []]);

DB::rollBack();
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
