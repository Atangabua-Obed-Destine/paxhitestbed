<?php
/**
 * The flood limit: an office working all day on one connection is never locked
 * out; a real flood is, for ten minutes, and nobody else with it.
 *
 * Uses a cache in memory and rolls its database work back.
 *
 * Run: php scripts/flood_limit_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Middleware\DDoSProtection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

config(['cache.default' => 'array', 'app.env' => 'production', 'security.ddos.max_requests_per_minute' => 500, 'logging.default' => 'null']);

$passed = $failed = 0;
function check(string $what, bool $ok, string $why = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $why ? "\n        " . $why : '') . "\n";
}

$clock = Carbon::parse('2026-12-16 09:00:00');
$at = function (float $seconds) use ($clock) { Carbon::setTestNow($clock->copy()->addMilliseconds((int) ($seconds * 1000))); };
$visit = function (string $ip, string $agent = 'Mozilla/5.0 Chrome/140') {
    $request = Request::create('https://staff.paxhi.org/admin/fees', 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent]);

    return (new DDoSProtection())->handle($request, fn () => response('ok'))->getStatusCode();
};

Illuminate\Support\Facades\DB::beginTransaction();
try {
    // Eight hours at 75 a minute, the busiest an office has been.
    $refused = 0;
    for ($i = 0; $i < 8 * 60 * 75; $i++) {
        $at($i * 0.8);
        $refused += $visit('203.0.113.10') === 200 ? 0 : 1;
    }
    check('an office at its busiest, all day, is never refused', $refused === 0, $refused . ' refused');

    $start = 40000;
    $codes = [];
    for ($i = 0; $i < 600; $i++) {
        $at($start + $i * 0.05);
        $codes[] = $visit('203.0.113.66');
    }
    check('a flood gets its 500 and no more', count(array_keys($codes, 200)) === 500, json_encode(array_count_values($codes)));
    check('it is told once it has gone too far, then refused', $codes[500] === 429 && $codes[501] === 403);
    check('the office is not locked out with it', $visit('203.0.113.10') === 200);
    check('the block is on the security page', App\Models\FailedLoginAttempt::where('ip_address', '203.0.113.66')->where('email', 'ddos_attack')->exists());
    $at($start + 9 * 60);
    check('nine minutes later it is still refused', $visit('203.0.113.66') === 403);
    $at($start + 11 * 60);
    check('after ten it may come back', $visit('203.0.113.66') === 200);

    $start = 50000;
    $slow = 0;
    for ($i = 0; $i < 600; $i++) {
        $at($start + $i * 6);
        $slow += $visit('203.0.113.77', 'Googlebot/2.1') === 200 ? 0 : 1;
    }
    check('a search engine at ten a minute for an hour is left alone', $slow === 0, $slow . ' refused');
    $fast = 0;
    for ($i = 0; $i < 200; $i++) {
        $at($start + 5000 + $i);
        $fast += $visit('203.0.113.78', 'scraper') === 200 ? 0 : 1;
    }
    check('a robot taking 200 pages in a few minutes is stopped', $fast > 0);

    // What the old version left in the cache when this one arrives.
    Illuminate\Support\Facades\Cache::put('ddos_protection:203.0.113.99', 480, 60);
    check('a count left by the old version does no harm', $visit('203.0.113.99') === 200);
} finally {
    Illuminate\Support\Facades\DB::rollBack();
    Carbon::setTestNow();
}

echo "\npassed $passed, failed $failed\n";
exit($failed ? 1 : 0);
