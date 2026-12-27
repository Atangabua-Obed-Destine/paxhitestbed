<?php

/**
 * The season's greeting: when it shows, which half leads, and that it stops.
 * Reads only; changes nothing.  php scripts/festive_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Festive;
use Carbon\Carbon;

$ok = 0; $bad = 0;
$is = function (string $what, bool $true) use (&$ok, &$bad) {
    $true ? $ok++ : $bad++;
    echo ($true ? '  ok   ' : '  FAIL ') . $what . PHP_EOL;
};
$at = function (string $time) { Carbon::setTestNow(Carbon::parse($time, config('app.timezone'))); };
$scene = fn (string $size, ?string $who = null) => app('blade.compiler')::render('@include("partials.festive.scene", ["size" => $size, "who" => $who])', compact('size', 'who'));
$lights = fn () => app('blade.compiler')::render('@include("partials.festive.lights", ["at" => "top"])');

foreach (['2026-11-30 23:59:59' => false, '2026-12-01 00:00:00' => true, '2026-12-27 12:00:00' => true, '2027-01-01 00:00:00' => true,
    '2027-01-20 23:59:59' => true, '2027-01-21 00:00:00' => false, '2027-12-25 12:00:00' => false] as $time => $shows) {
    $at($time);
    $is("$time: " . ($shows ? 'shows' : 'does not show'), Festive::on() === $shows);
    $html = trim($scene('card', 'Ama')) . trim($lights());
    $is('   and the pages agree', $shows ? str_contains($html, 'fx--card') && str_contains($html, 'fx-lights') : $html === '');
}

$at('2026-12-31 23:59:59');
$html = $scene('card', 'Ama');
$is('before midnight Christmas leads', str_contains($html, 'Merry Christmas') && str_contains($html, 'and a happy new year') && str_contains($html, 'data-fx-count'));
$before = Festive::key();
$at('2027-01-01 00:00:00');
$html = $scene('card', 'Ama');
$is('from midnight the new year leads, with no countdown', str_contains($html, 'Happy New Year') && str_contains($html, 'a merry Christmas and a') && !str_contains($html, 'data-fx-count'));
$is('a greeting closed at Christmas comes back once for the new year', Festive::key() !== $before);
$is('the year turns from 2026 to 2027', str_contains($html, '<i>6</i><i>7</i>') && str_contains($html, 'aria-label="2027"'));

$is('it comes from the school, by name', str_contains($html, e(institution_name())));
$is('a name is written safely', !str_contains($scene('card', '<b>x</b>'), '<b>x</b>') && str_contains($scene('card', '<b>x</b>'), '&lt;b&gt;x'));
$is('the website and the sign-in pages speak to everyone', str_contains($scene('stage'), 'wishes everyone') && str_contains($scene('note'), 'wishes everyone'));
$is('only a dashboard card can be closed', str_contains($scene('card'), 'data-fx-close') && !str_contains($scene('stage'), 'data-fx-close'));

config(['festive.enabled' => false]);
$is('FESTIVE=false stops it at once', trim($scene('card')) === '' && trim($lights()) === '');

foreach (['festive.css', 'festive.js'] as $file) {
    $is("$file is there", is_file(public_path("festive/$file")));
}

echo PHP_EOL . "$ok passed, $bad failed" . PHP_EOL;
exit($bad ? 1 : 0);
