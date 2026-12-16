<?php

/**
 * The training copy's protections (App\Testbed), and that a real install has none
 * of them. Changes no data; run anywhere: php scripts/testbed_test.php
 */

$on = ($argv[1] ?? '') === 'on';
if ($on) {
    putenv('TESTBED=true');
    $_ENV['TESTBED'] = $_SERVER['TESTBED'] = 'true';
}
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Testbed\Anonymiser;
use App\Testbed\Identities;
use App\Testbed\MarkPages;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

$pass = $fail = 0;
$ok = function (bool $good, string $what) use (&$pass, &$fail) {
    $good ? $pass++ : $fail++;
    echo ($good ? '  ok   ' : '  FAIL ') . $what . "\n";
};
$page = fn (string $path) => $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create(config('app.url') . $path));
$pdfText = function (string $pdf): string {
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);

    return implode("\n", array_map(fn ($s) => (string) (@gzuncompress($s) ?: $s), $m[1]));
};

if (!$on) {
    if (config('testbed.enabled')) {
        exit("This install is itself a testbed; run with 'on' only.\n");
    }
    echo "A real install\n";
    $ok(Anonymiser::refusal() !== null, 'the people-replacing command refuses to run');
    $html = $page('/admin/login')->getContent();
    $ok(!str_contains($html, 'testbedBar') && !str_contains($html, 'NOT VALID'), 'pages carry no testbed bar or mark');
    $ok(!$page('/admin/login')->headers->has('X-Robots-Tag'), 'search engines are not told to stay away');
    $ok(get_class(app('dompdf.wrapper')) === Barryvdh\DomPDF\PDF::class, 'PDFs are the ordinary ones');
    $ok(!Illuminate\Support\Facades\Event::hasListeners(Illuminate\Mail\Events\MessageSending::class), 'email is not stopped');

    echo "Who becomes whom\n";
    $p = new Identities('testbed.example');
    $p->learn('Peter NGWA Tamfu', 'p@real.cm');
    $p->learn('Ngwa Peter Tamfu');
    $p->learn('Marie-Claire Bih', 'mc@real.cm');
    $p->learn('Super Admin', 'boss@real.cm');
    $a = $p->becomes('Peter Ngwa Tamfu', 'p@real.cm', 1);
    $ok($p->becomes('TAMFU Peter Ngwa')['full'] === $a['full'], 'one person stays one person, whatever the order of the names');
    $ok($p->rewrite('Fees paid by NGWA Peter, 50 000') === 'Fees paid by ' . mb_strtoupper($a['full']) . ', 50 000', 'a name inside a sentence is replaced, in the same case');
    $ok(!str_contains($p->rewrite('refund to Bih Marie-Claire today'), 'Marie'), 'a hyphenated name is replaced');
    $ok($p->rewrite('Super Admin approved it') === 'Super Admin approved it', 'a job title is not taken for a person');
    $ok($p->rewrite('Peter came') === 'Peter came', 'one word alone is not taken for a person');
    $ok($p->email($a, 't') !== $p->email($a, 't'), 'two records of one person get different addresses in one table');

    echo "The same checks as a testbed:\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' on', $code);
    echo "\n$pass passed, $fail failed\n";
    exit($fail || $code ? 1 : 0);
}

$html = $page('/admin/login')->getContent();
$ok(substr_count($html, 'id="testbedBar"') === 1, 'the bar is on the page, once');
$ok(str_contains($html, 'NOT VALID'), 'the print mark is on the page');
$ok($page('/admin/login')->headers->get('X-Robots-Tag') === 'noindex, nofollow', 'search engines are told to stay away');
$ok(MarkPages::mark('<tr><td>1</td></tr>') === '<tr><td>1</td></tr>', 'a fragment for a dialog is left alone');

$text = $pdfText(Barryvdh\DomPDF\Facade\Pdf::loadHTML('<p>one</p><div style="page-break-before:always">two</div>')->output());
$ok(substr_count($text, 'NOT VALID') === 2, 'every page of a PDF is marked');

// A real SMTP host in the settings must make no difference.
config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
Mail::purge('smtp');
try {
    Mail::raw('hello', fn ($m) => $m->to('someone@example.com')->subject('x'));
    $ok(true, 'email is dropped before a mail server is contacted');
} catch (Throwable $e) {
    $ok(false, 'email is dropped before a mail server is contacted: ' . $e->getMessage());
}
$ok(Http::get('http://127.0.0.1:1/')->status() === 503, 'calls to outside services are answered here');
$ok(App\Services\SMS\SMSServiceFactory::create('1')->sendSMS('600000000', 'x') === null, 'SMS goes nowhere');
$ok(Anonymiser::refusal() !== null || config('testbed.database') !== null, 'the command still needs the database to be named');

echo "  $pass passed, $fail failed as a testbed\n";
exit($fail ? 1 : 0);
