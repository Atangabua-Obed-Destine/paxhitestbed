<?php

/**
 * What the books refuse, and where the income statement begins.
 *
 *  - "closing" cannot be typed as a journal type: it left the income statement
 *  - the income statement opens on the fiscal year, agrees with the balance
 *    sheet's result for the year, and "All years together" is still there
 *  - an account that has entries keeps its class, type and side; one that holds
 *    money or is used by the settings cannot be switched off
 *  - fees, income and expenses cannot be mapped to accounts that make no sense,
 *    and every mapping the school already has still passes
 *  - a new cash box or bank starts on the day its balance was counted
 *
 * Everything runs inside one transaction that is rolled back.
 *
 *   php scripts/accounting_rules_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array', 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);

use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Services\Accounting\AccountRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$passed = $failed = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $detail !== '' ? " — $detail" : '') . "\n";
}

$admin = App\User::role('Super Admin')->where('status', 1)->first() ?? App\User::where('is_admin', 1)->first();
DB::beginTransaction();

$ask = function (string $method, string $url, array $data = [], bool $json = false) use ($kernel, $admin) {
    app()->forgetInstance('flasher');
    Auth::guard('web')->setUser($admin);
    $r = Request::create($url, $method, $data);
    if ($json) {
        $r->headers->set('Accept', 'application/json');
    }
    app()->instance('request', $r);

    return $kernel->handle($r);
};
// Forms carry a token; the test speaks to the pages without one.
$app->instance(App\Http\Middleware\VerifyCsrfToken::class, new class { public function handle($r, $next) { return $next($r); } });

$today = date('Y-m-d');
$year = FiscalYear::forDate($today);
$detail = fn (int $class) => ChartOfAccount::where('class_number', $class)->where('account_category', 'detail')->where('is_active', 1)->orderBy('account_code')->first();
$cash = ChartOfAccount::where('account_code', 'like', '571%')->where('account_category', 'detail')->first();
$cost = $detail(6);

echo "Journal types\n";
$entry = fn (string $type, ?ChartOfAccount $to = null) => $ask('POST', '/admin/journal-entries', [
    'entry_date' => $today, 'fiscal_year_id' => $year->id, 'journal_type' => $type, 'description' => "Rules test $type",
    'lines' => [['account_id' => ($to ?? $cost)->id, 'debit' => 7000, 'credit' => 0], ['account_id' => $cash->id, 'debit' => 0, 'credit' => 7000]],
]);
$n = JournalEntry::count();
$entry('closing');
check('a journal entry cannot be typed as "closing"', JournalEntry::count() === $n);
$entry('opening');
check('an opening entry still can', JournalEntry::count() === $n + 1);
check('a recurring template can no longer produce one', !str_contains(file_get_contents(app_path('Models/RecurringJournalEntry.php')), "'closing'"));

echo "\nWhere the income statement begins\n";
$sum = fn (?string $from, string $to) => round((float) DB::table('journal_entry_lines as l')
    ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
    ->where('e.is_posted', 1)->whereNull('e.deleted_at')->where('e.journal_type', '!=', 'closing')
    ->where('e.entry_date', '<=', $to)->when($from, fn ($q) => $q->where('e.entry_date', '>=', $from))
    ->whereIn('a.class_number', [6, 7, 8])->sum(DB::raw('l.credit - l.debit')), 2);
$from = $year->start_date->toDateString();
$url = '/admin/general-ledger/income-statement';
$view = fn (array $q = []) => $ask('GET', $url . ($q ? '?' . http_build_query($q) : ''))->getOriginalContent()->getData();
$open = $view();
check('opened from the menu it begins with the fiscal year', $open['startDate'] === $from, (string) $open['startDate']);
check('its result is the posted result of the year', abs($open['netProfit'] - $sum($from, $today)) < 0.01, $open['netProfit'] . ' / ' . $sum($from, $today));
$sheet = app(App\Services\Accounting\FinancialStatements::class);
$all = $view(['start_date' => '', 'end_date' => $today]);
check('"All years together" still adds every year', $all['startDate'] === null && abs($all['netProfit'] - $sum(null, $today)) < 0.01);
$old = $view(['end_date' => $year->start_date->copy()->subDay()->toDateString()]);
check('an earlier end date opens on that earlier year', $old['startDate'] !== $from);
$html = $ask('GET', $url)->getContent();
check('the page offers each year, all years, PDF and Excel', str_contains($html, $year->name) && str_contains($html, __('All years together')) && str_contains($html, 'income-statement/export-pdf'));
$csv = $ask('GET', '/admin/general-ledger/income-statement/export-excel');
ob_start(); $csv->sendContent(); $body = ob_get_clean() ?: (string) $csv->getContent();
check('the Excel file has the same result', str_contains(str_replace(['"', ' '], '', $body), rtrim(rtrim(number_format($open['netProfit'], 2, '.', ''), '0'), '.')), substr($body, -120));
check('the summary view follows the same rule', $view(['use_journal_entries' => 0, 'end_date' => $today])['startDate'] === $from);

echo "\nThe chart of accounts\n";
$form = fn (array $x = []) => $x + ['account_code' => '6997', 'account_name' => 'Rules test', 'class_number' => 6, 'account_type' => 'expense', 'account_category' => 'detail', 'normal_balance' => 'debit', 'is_active' => 1];
$ask('POST', '/admin/chart-of-accounts', $form(['account_code' => '7997']));
check('a code beginning with 7 cannot be put in class 6', !ChartOfAccount::where('account_code', '7997')->exists());
$ask('POST', '/admin/chart-of-accounts', $form(['account_type' => 'revenue']));
check('a class 6 account cannot be revenue', !ChartOfAccount::where('account_code', '6997')->exists());
$ask('POST', '/admin/chart-of-accounts', $form(['opening_balance' => 5000]));
$own = ChartOfAccount::where('account_code', '6997')->first();
check('a sound account is created, active, with no one-sided opening amount', $own && $own->is_active && (float) $own->opening_balance === 0.0);
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form(['account_code' => '2997', 'class_number' => 2, 'account_type' => 'asset']));
check('while it is empty its class can be corrected', (int) $own->fresh()->class_number === 2);
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form());
$entry('general', $own->fresh());
$je = JournalEntry::latest('id')->first();
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form(['account_code' => '2997', 'class_number' => 2, 'account_type' => 'asset']));
check('once it has entries it cannot move to another class', (int) $own->fresh()->class_number === 6 && $own->fresh()->account_code === '6997');
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form(['account_category' => 'heading']));
check('nor become a heading', $own->fresh()->account_category === 'detail');
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form(['account_name' => 'Cleaning materials']));
check('its name can still be corrected', $own->fresh()->account_name === 'Cleaning materials');
DB::table('journal_entries')->where('id', $je->id)->update(['is_posted' => 1]);
$rules = app(AccountRules::class);
check('it cannot be switched off while it holds money', $rules->switchOffRefusal($own->fresh()) !== null);
$ask('PUT', "/admin/chart-of-accounts/$own->id", $form(['account_name' => 'Cleaning materials', 'is_active' => 0]));
check('not from the form either', (bool) $own->fresh()->is_active);
DB::table('journal_entries')->where('id', $je->id)->update(['is_posted' => 0]);
check('empty and unused, it can', $rules->switchOffRefusal($own->fresh()) === null);
$mapped = DefaultAccountMapping::where('mapping_type', 'fee_category')->first();
if ($mapped) {
    DB::table('journal_entry_lines')->where('account_id', $mapped->credit_account_id)->update(['debit' => 0, 'credit' => 0]);
    check('an account the mappings use cannot, even with nothing on it', $rules->switchOffRefusal(ChartOfAccount::find($mapped->credit_account_id)) !== null);
}

echo "\nWhat records may be booked to\n";
$bad = DefaultAccountMapping::all()->filter(fn ($m) => $rules->bookingRefusal($m->mapping_type, $m->debit_account_id, $m->credit_account_id));
check('every mapping the school has now is accepted', $bad->isEmpty(), $bad->map(fn ($m) => $m->mapping_type . ' #' . $m->category_id)->join(', '));
$income = $detail(7);
$supplier = ChartOfAccount::where('account_code', 'like', '40%')->where('account_category', 'detail')->first();
$held = ChartOfAccount::where('account_code', 'like', '4%')->where('account_code', 'not like', '40%')->where('account_category', 'detail')->first();
check('an expense cannot be booked to an income account', $rules->bookingRefusal('expense_category', $income->id, $cash->id) !== null);
check('income cannot be booked to an expense account', $rules->bookingRefusal('income_category', $cash->id, $cost->id) !== null);
if ($supplier) {
    check('nor to the suppliers', $rules->bookingRefusal('income', $cash->id, $supplier->id) !== null);
}
check('money held for others (class 4) is accepted', $rules->bookingRefusal('income', $cash->id, $held->id) === null);
$cat = App\Models\ExpenseCategory::first();
$before = DefaultAccountMapping::where('mapping_type', 'expense_category')->where('category_id', $cat->id)->value('debit_account_id');
$r = $ask('POST', '/admin/accounting/mappings/save-default', ['mappings' => [['mapping_type' => 'expense_category', 'category_id' => $cat->id, 'debit_account_id' => $income->id, 'credit_account_id' => $cash->id]]], true);
check('the settings page says why and changes nothing', $r->getStatusCode() === 422 && DefaultAccountMapping::where('mapping_type', 'expense_category')->where('category_id', $cat->id)->value('debit_account_id') === $before, $r->getStatusCode() . ' ' . substr($r->getContent(), 0, 150));

echo "\nA new cash box or bank\n";
$type = DB::table('payment_account_types')->value('id');
$box = fn (array $x) => $ask('POST', route('admin.payment-account.store'), $x + ['title' => 'Rules bank', 'account_type_id' => $type, 'chart_of_account_id' => $cash->id, 'opening_balance' => 45000, 'status' => 1]);
$box(['opening_date' => date('Y-m-d', strtotime('+3 days'))]);
check('the balance cannot be counted in the future', !PaymentAccount::where('title', 'Rules bank')->exists());
$day = max($from, date('Y-m-01'));
DB::table('accounting_periods')->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->update(['is_closed' => 1]);
$box(['opening_date' => $day]);
check('nor in a closed month', !PaymentAccount::where('title', 'Rules bank')->exists());
DB::table('accounting_periods')->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->update(['is_closed' => 0]);
$box(['opening_date' => $day]);
$new = PaymentAccount::where('title', 'Rules bank')->first();
check('the cash book starts on the day it was counted', $new && substr((string) DB::table('payment_account_transactions')->where('payment_account_id', $new->id)->value('transaction_date'), 0, 10) === $day);
check('and nothing reached the ledger by itself', !DB::table('journal_entries')->where('description', 'like', '%Rules bank%')->exists());
$pre = fn (string $url, string $id) => preg_match('/<select[^>]*id="' . $id . '".*?<\/select>/s', $ask('GET', $url)->getContent(), $m) ? preg_match_all('/<option[^>]*selected[^>]*>/', $m[0], $o) . ':' . (preg_match('/value="1"[^>]*selected/', $m[0]) ? 1 : 0) : 'none';
foreach (['/admin/payment-account/create' => 'status', '/admin/chart-of-accounts/create' => 'is_active', '/admin/fiscal-years/create' => 'generate_periods', '/admin/staff/tax-group/create' => 'is_progressive'] as $u => $id) {
    check("$u starts on its own first choice, not the second", $pre($u, $id) === '1:1', $pre($u, $id));
}

DB::rollBack();
echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
