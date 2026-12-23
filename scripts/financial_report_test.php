<?php
/**
 * The full financial report: every table must add up to the statement it
 * explains, for every fiscal year in the books. Reads only.
 *
 *   php scripts/financial_report_test.php [file.pdf]   (keeps the active year's PDF)
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\FiscalYear;
use App\Services\Accounting\{FinancialReport, FinancialStatements};

$pass = 0; $fail = 0;
$check = function ($label, $ok, $detail = '') use (&$pass, &$fail) {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $detail === '' ? '' : "   [$detail]") . "\n";
};
$same = fn ($a, $b) => abs($a - $b) < 0.01;

foreach (FiscalYear::orderBy('start_date')->get() as $year) {
    echo "{$year->name}\n";
    if (Carbon\Carbon::parse($year->start_date)->isFuture()) { continue; }
    $r = app(FinancialReport::class)->build($year);
    $i = $r['income'];
    $check('income less expenditure is the result', $same($i['totalRevenue'] - $i['totalExpenses'] + $i['totalOther'], $i['net']));
    $check('which is the result on the balance sheet', $same($i['net'], $r['sheet']['yearResult']), $i['net'] . ' / ' . $r['sheet']['yearResult']);
    $check('the balance sheet balances', $same($r['sheet']['difference'], 0), (string) $r['sheet']['difference']);
    $check('the months add up to the year', $same(collect($r['months'])->sum('income'), $i['totalRevenue']) && $same(collect($r['months'])->sum('expenses'), $i['totalExpenses']));
    $by = fn ($c) => $r['sources']->filter(fn ($s) => $s->code[0] === $c)->sum('amount');
    $check('the detail adds up to income and to expenditure', $same($by('7'), $i['totalRevenue']) && $same($by('6'), $i['totalExpenses']), $by('7') . ' / ' . $by('6'));
    $check('cash at the end is the cash on the balance sheet', $same($r['cash']['ending_cash_balance'], $r['sheet']['cashAndBanks']->sum('balance') - $r['sheet']['treasuryLiabilities']->sum('balance')));
    $gross = $r['sheet']['fixedAssets']->reject(fn ($a) => in_array(substr($a->account_code, 0, 2), ['28', '29']))->sum('balance');
    $check('the purchases listed are the assets at cost', $same($r['assets']->sum('amount'), $gross), $r['assets']->sum('amount') . " / $gross");
    $check('the trial balance comes to nothing', $same($r['trial']->sum('closing'), 0));
    $fees = collect($r['notes'])->firstWhere('title', __('Student fees'))['text'];
    $check('the note says how fees are counted here', str_contains($fees, 'That money is not in these statements') === !App\Services\Accounting\FeeAccrual::enabled(), $fees);
    $check('it stops at the year\'s end or today', $r['to'] <= now()->toDateString() && $r['to'] <= Carbon\Carbon::parse($year->end_date)->toDateString());
}

config(['session.driver' => 'array']);
$user = App\User::role('Super Admin')->where('status', 1)->first();
Auth::guard('web')->setUser($user);
$host = getenv('STAFF_HOST') ?: (parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost');
$res = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create("https://$host/admin/general-ledger/financial-report"));
$check('the PDF downloads', $res->getStatusCode() === 200 && str_starts_with((string) $res->getContent(), '%PDF'), $res->getStatusCode() . ' ' . $res->headers->get('Location'));
if (!empty($argv[1]) && str_starts_with((string) $res->getContent(), '%PDF')) { file_put_contents($argv[1], $res->getContent()); }

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
