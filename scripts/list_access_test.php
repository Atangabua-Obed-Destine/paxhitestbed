<?php

/**
 * The student and course lists open for everyone who may view them, and show
 * view-only people nothing to do there. Rolled back, safe anywhere:
 * php scripts/list_access_test.php
 */

$root = getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

config(['session.driver' => 'array']);
$host = parse_url(config('app.url'), PHP_URL_HOST);
if (!str_contains($host, 'testbed')) { $host = 'staff.' . preg_replace('/^(www|staff)\./', '', $host); }

$ok = 0; $bad = 0;
$check = function (string $what, bool $yes) use (&$ok, &$bad) { $yes ? $ok++ : $bad++; if (!$yes) { echo "FAIL  $what\n"; } };
$open = function (User $user, string $path) use ($http, $host) {
    DB::beginTransaction();
    Auth::forgetGuards();
    Auth::guard('web')->setUser($user);
    $r = $http->handle(Illuminate\Http\Request::create('https://' . $host . $path, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']));
    DB::rollBack();

    return $r;
};

$lists = [
    'student' => ['/admin/admission/student', ['view', 'create', 'edit', 'delete', 'card'], '/admin/admission/student-import'],
    'subject' => ['/admin/academic/subject', ['view', 'create', 'edit', 'delete'], '/admin/academic/subject-import'],
];
// What must not be on the page without its right.
$guarded = [
    'student' => ['/impersonate' => ['edit'], 'student-print-password' => ['password-print'], 'student-card/' => ['card'],
        'student-import' => ['import'], 'deleteModal-' => ['delete'], 'changePasswordModal-' => ['password-change'],
        'student-send-password' => ['password-print', 'password-change', 'edit', 'import']],
    'subject' => ['subject-import' => ['import'], 'deleteModal-' => ['delete'], '/edit"' => ['edit']],
];

$tried = [];
foreach (User::where('status', '1')->inRandomOrder()->get() as $u) {
    foreach ($lists as $kind => [$path, $rights, $import]) {
        $may = fn (array $r) => $u->canAny(array_map(fn ($x) => "$kind-$x", $r));
        // One person for each different set of rights.
        $set = $kind . implode('', array_map(fn ($x) => (int) $may([$x]), ['view', 'create', 'edit', 'delete', 'card', 'import', 'password-print', 'password-change']));
        if (isset($tried[$set])) { continue; }
        $tried[$set] = 1;

        $r = $open($u, $path);
        $who = $u->getRoleNames()->implode('/') . " #{$u->id}";
        $check("$who: $kind list is " . ($may($rights) ? 'open' : 'closed') . ' (' . $r->getStatusCode() . ')', $r->getStatusCode() === ($may($rights) ? 200 : 403));
        if ($r->getStatusCode() === 200) {
            $html = $r->getContent();
            // The menu around the page has links of its own, each with its own right.
            $html = substr($html, (int) strpos($html, 'pcoded-main-container'));
            foreach ($guarded[$kind] as $mark => $needs) {
                if (!$may($needs)) { $check("$who: no $mark on the $kind list", !str_contains($html, $mark)); }
            }
        }
        if (!$may(['import'])) { $check("$who: $kind import stays closed", $open($u, $import)->getStatusCode() === 403); }
        echo str_pad($who, 34), str_pad($kind, 9), $r->getStatusCode(), $may(['import']) ? '' : '  view without import', "\n";
    }
}
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
