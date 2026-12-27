<?php

/**
 * Opening balances are what the school already had: in the cash flow statement
 * their cash is cash at the start, and nothing else of them is a movement.
 *
 *  - an old bus entered with its past depreciation is not a purchase, and the
 *    opening equity beside it is not part of the year's result
 *  - reversing an opening entry takes all of it back
 *  - an entry called "opening" that carries expenses stays a movement
 *  - the full report says what was entered, and still names what is missing
 *
 * Everything runs inside one transaction that is rolled back.
 *
 *   php scripts/cash_flow_opening_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array', 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);

use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\Accounting\CashFlowService;
use App\Services\Accounting\FinancialReport;
use App\Services\Accounting\PeriodControls;
use Illuminate\Support\Facades\DB;

$passed = $failed = 0;
$check = function (string $what, bool $ok, string $detail = '') use (&$passed, &$failed) {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $detail === '' ? '' : "   [$detail]") . "\n";
};
$same = fn ($a, $b) => abs($a - $b) < 0.01;

DB::beginTransaction();
Auth::loginUsingId(App\User::role('Super Admin')->where('status', 1)->value('id'));

$year = FiscalYear::whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->firstOrFail();
$from = Carbon\Carbon::parse($year->start_date)->toDateString();
$to = now()->toDateString();
$account = function (string $code, string $type, string $side) {
    return ChartOfAccount::where('account_code', 'like', $code . '%')->where('account_category', 'detail')->orderBy('account_code')->value('id')
        ?? ChartOfAccount::create(['account_code' => $code . '9', 'account_name' => 'Test ' . $code, 'class_number' => (int) $code[0],
            'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $side, 'is_active' => 1])->id;
};
$bank = $account('521', 'asset', 'debit');
$bus = $account('245', 'asset', 'debit');
$worn = $account('284', 'asset', 'credit');
$kept = $account('12', 'equity', 'credit');
$cost = $account('60', 'expense', 'debit');
$n = 0;
$post = function (array $lines, string $type = 'opening') use ($year, $from, &$n) {
    $e = JournalEntry::create(['entry_number' => 'CFO-' . (++$n) . '-' . uniqid(), 'entry_date' => $from, 'fiscal_year_id' => $year->id, 'journal_type' => $type,
        'description' => 'Cash flow test', 'is_posted' => 1, 'total_debit' => collect($lines)->sum(1), 'total_credit' => collect($lines)->sum(2)]);
    foreach ($lines as $i => [$id, $debit, $credit]) {
        $e->lines()->create(['account_id' => $id, 'line_number' => $i + 1, 'debit' => $debit, 'credit' => $credit]);
    }

    return $e;
};
$flow = fn () => app(CashFlowService::class)->generateCashFlowStatement($year->id, $from, $to);
$nets = fn ($s) => [$s['net_operating'], $s['net_investing'], $s['net_financing']];
$words = fn ($r) => collect($r['notes'])->pluck('text', 'title');

$before = $flow();
$check('the statement balances before', $before['is_balanced']);

echo "Opening balances entered\n";
$cashEntry = $post([[$bank, 4500000, 0], [$kept, 0, 4500000]]);
$post([[$bus, 12000000, 0], [$worn, 0, 8000000], [$kept, 0, 4000000]]);
$after = $flow();
$check('no section of the statement moves', $nets($after) == $nets($before), json_encode([$nets($before), $nets($after)]));
$check('the bank balance is cash at the start', $same($after['beginning_cash_balance'], $before['beginning_cash_balance'] + 4500000));
$check('and cash at the end', $same($after['ending_cash_balance'], $before['ending_cash_balance'] + 4500000));
$check('it still balances', $after['is_balanced'], (string) $after['difference']);
$check('it says how much was entered', $same($after['opening_entries_cash'], $before['opening_entries_cash'] + 4500000));

$report = app(FinancialReport::class)->build($year);
$result = collect($report['cash']['operating_activities']['items'])->firstWhere('type', 'net_income')['amount'] ?? 0;
$check('the result there is the income statement\'s', $same($result, $report['income']['net']), $result . ' / ' . $report['income']['net']);
$check('the report says so in a note', str_contains((string) $words($report)->get(__('Opening balances')), format_amount($after['opening_entries_cash'])), (string) $words($report)->get(__('Opening balances')));
$check('it no longer says that nothing was entered', !str_contains((string) $words($report)->get(__('Not in these statements')), 'No balances from before'));

echo "Taken back\n";
app(PeriodControls::class)->reverseEntry($cashEntry, $from, auth()->id(), 'test');
$back = $flow();
$check('the opening cash is gone and nothing moved', $same($back['beginning_cash_balance'], $before['beginning_cash_balance']) && $nets($back) == $nets($before), json_encode($nets($back)));

echo "An \"opening\" entry with an expense in it\n";
$post([[$cost, 1000, 0], [$bank, 0, 1000]]);
$odd = $flow();
$check('stays a movement', $same($odd['net_operating'], $before['net_operating'] - 1000) && $odd['is_balanced']);

DB::rollBack();
echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
