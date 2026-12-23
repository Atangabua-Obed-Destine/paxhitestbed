<?php
/**
 * The payment account summary and the depreciation summary: both open, and
 * their figures are right. Everything is rolled back.
 *
 *   php scripts/two_reports_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

use App\Models\{DepreciationSchedule, FiscalYear, FixedAsset, FixedAssetCategory, PaymentAccount, PaymentAccountTransaction};
use Illuminate\Support\Facades\DB;

config(['session.driver' => 'array']);
$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($ok || $detail === '' ? '' : "   [$detail]") . "\n";
}
$host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
$staffHost = getenv('STAFF_HOST') ?: $host;
$open = function ($path) use ($kernel, $staffHost) {
    Auth::guard('web')->setUser(App\User::role('Super Admin')->where('status', 1)->first());
    return $kernel->handle(Illuminate\Http\Request::create("https://$staffHost$path"));
};
$text = fn ($r) => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r->getContent())));

DB::beginTransaction();
try {
    echo "Payment account summary\n";
    $r = $open('/admin/payment-account-report/summary');
    check('opens', $r->getStatusCode() === 200, $r->getStatusCode() . ' ' . $r->headers->get('Location'));

    $type = PaymentAccount::query()->getModel()->accountType()->getRelated()->newQuery()->value('id');
    $acc = new PaymentAccount;
    $acc->forceFill(['title' => 'ZZ Report Test', 'account_type_id' => $type, 'opening_balance' => 0, 'current_balance' => 7000, 'status' => 1]);
    PaymentAccount::withoutEvents(fn () => $acc->save());
    foreach ([['credit', 10000, '2026-11-30 16:30:00', 10000], ['debit', 3000, '2026-11-10 09:00:00', 7000], ['credit', 99, '2026-12-01 00:00:00', 7099]] as [$t, $a, $d, $b]) {
        $x = new PaymentAccountTransaction;
        $x->forceFill(['payment_account_id' => $acc->id, 'transaction_type' => $t, 'amount' => $a, 'transaction_date' => $d, 'balance_after' => $b, 'title' => "ZZ $t $a"]);
        PaymentAccountTransaction::withoutEvents(fn () => $x->save());
    }
    $r = $open('/admin/payment-account-report/summary?date_from=2026-11-01&date_to=2026-11-30');
    preg_match('/ZZ Report Test.*?<\/tr>/s', $r->getContent(), $m);
    $row = preg_replace('/\s+/', ' ', strip_tags($m[0] ?? ''));
    $want = [' 2 ', format_amount(10000), format_amount(3000), format_amount(7000)];
    check('counts only the dates asked for, the last day included', !array_filter($want, fn ($w) => !str_contains($row, $w)), $row);

    $r = $open("/admin/payment-account-report/statement/{$acc->id}?date_from=2026-11-01&date_to=2026-11-30");
    check('the statement address opens the account\'s book', $r->isRedirect() && str_contains($r->headers->get('Location'), "/{$acc->id}/account-book?date_from=2026-11-01"), (string) $r->headers->get('Location'));
    $r = $open("/admin/payment-account/{$acc->id}/account-book?date_from=2026-11-01&date_to=2026-11-30");
    check('and the book keeps the last day', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'ZZ credit 10000') && !str_contains($r->getContent(), 'ZZ credit 99'));

    echo "Depreciation summary\n";
    $fy = FiscalYear::orderByDesc('start_date')->first();
    $r = $open('/admin/fixed-assets-depreciation-summary?fiscal_year_id=' . $fy->id);
    check('opens', $r->getStatusCode() === 200, $r->getStatusCode() . ' ' . $r->headers->get('Location'));

    $cat = FixedAssetCategory::create(['name' => 'ZZ Test computers', 'depreciation_method' => 'straight_line', 'useful_life_years' => 3, 'salvage_value_percent' => 0, 'is_active' => 1]);
    foreach ([360000, 120000] as $cost) {
        $asset = FixedAsset::create(['asset_code' => FixedAsset::generateAssetCode(), 'name' => 'ZZ', 'category_id' => $cat->id,
            'acquisition_date' => $fy->start_date, 'depreciation_start_date' => $fy->start_date, 'acquisition_cost' => $cost, 'salvage_value' => 0,
            'useful_life_months' => 36, 'depreciation_method' => 'straight_line', 'accumulated_depreciation' => 0, 'book_value' => $cost, 'status' => 'active']);
        foreach ([1, 2, 3] as $n) {
            DepreciationSchedule::create(['fixed_asset_id' => $asset->id, 'depreciation_date' => Carbon\Carbon::parse($fy->start_date)->addMonths($n - 1)->endOfMonth()->toDateString(),
                'depreciation_amount' => $cost / 36, 'accumulated_depreciation_before' => $cost / 36 * ($n - 1), 'accumulated_depreciation_after' => $cost / 36 * $n,
                'book_value_before' => $cost - $cost / 36 * ($n - 1), 'book_value_after' => $cost - $cost / 36 * $n,
                'fiscal_year_id' => $fy->id, 'status' => $n < 3 ? 'posted' : 'pending']);
        }
    }
    $s = collect(app(App\Services\Accounting\DepreciationService::class)->getSummaryByCategory($fy->id))->firstWhere('category_name', 'ZZ Test computers');
    check('two assets', ($s['asset_count'] ?? 0) === 2, json_encode($s));
    check('each cost counted once, however many months were posted', ($s['total_acquisition_cost'] ?? 0) == 480000, json_encode($s));
    check('two months of depreciation, the unposted month left out', abs($s['depreciation_this_year'] - 26666.67) < .05 && abs($s['accumulated_depreciation'] - 26666.67) < .05, json_encode($s));
    check('cost less depreciation is the book value', abs($s['total_acquisition_cost'] - $s['accumulated_depreciation'] - $s['net_book_value']) < .05, json_encode($s));
    $r = $open('/admin/fixed-assets-depreciation-summary?fiscal_year_id=' . $fy->id);
    check('the screen shows them', $r->getStatusCode() === 200 && str_contains($text($r), 'ZZ Test computers') && str_contains($text($r), format_amount(480000)));
} catch (Throwable $e) {
    check('ran to the end', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel() > 0) DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
