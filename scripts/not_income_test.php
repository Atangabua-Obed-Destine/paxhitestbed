<?php
/**
 * Money received that is not income: the owner's capital, fees collected for
 * another university. The category posts to class 1 or 4, the sheet still lists
 * the cash, and the reconciliation and the financial report both say why the
 * two differ. Everything runs in a transaction that is rolled back.
 *
 * Usage: php scripts/not_income_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{ChartOfAccount, Expense, FiscalYear, Income};
use App\Services\Accounting\{FinancialReport, FinancialStatements};
use App\Services\BudgetReconciliationService;
use Illuminate\Support\Facades\DB;

$ok = $bad = 0;
$check = function (string $what, bool $pass, string $detail = '') use (&$ok, &$bad) {
    $pass ? $ok++ : $bad++;
    echo $pass ? '  ok    ' : '  FAIL  ', $what, $pass || $detail === '' ? '' : " [$detail]", "\n";
};
$section = fn (array $r, string $s) => collect($r['sections'])->firstWhere('section', $s);
$near = fn ($a, $b) => abs($a - $b) < 0.01;

DB::beginTransaction();
try {
    $year = FiscalYear::where('is_active', 1)->firstOrFail();
    [$from, $to] = [$year->start_date->format('Y-m-d'), $year->end_date->format('Y-m-d')];
    $day = min(now()->toDateString(), $to);
    $day = max($day, $from);
    $user = DB::table('users')->min('id');
    $sheetNow = fn () => app(BudgetReconciliationService::class)->reconcile($from, $to);
    $balance = fn () => app(FinancialStatements::class)->balanceSheet($to);
    $before = $sheetNow();
    $sheetBefore = $balance();

    $map = fn (string $type, string $section) => DB::table('default_account_mappings as m')->join('budget_lines as b', 'b.id', '=', 'm.budget_line_id')
        ->where('m.mapping_type', $type)->where('m.status', 'active')->where('b.section', $section)->where('b.status', 1)->first(['m.*']);
    $in = $map('income_category', 'income');
    $out = $map('expense_category', 'expenditure');
    $held = ChartOfAccount::create(['account_code' => '4799', 'account_name' => 'Test held for others', 'account_name_fr' => 'Test',
        'parent_id' => ChartOfAccount::where('account_code', '4')->value('id'), 'class_number' => 4, 'account_type' => 'liability',
        'account_category' => 'detail', 'normal_balance' => 'credit', 'is_active' => true]);
    // Only postings made from here on: the categories' old entries stay where they are.
    DB::table('default_account_mappings')->where('id', $in->id)->update(['credit_account_id' => $held->id]);
    DB::table('default_account_mappings')->where('id', $out->id)->update(['debit_account_id' => $held->id]);

    $income = new Income();
    $income->forceFill(['category_id' => $in->category_id, 'title' => 'Collected for others', 'amount' => 90000, 'date' => $day, 'payment_method' => 1, 'status' => 1, 'created_by' => $user])->save();
    $after = $sheetNow();
    $check('the sheet lists the cash', $near($section($after, 'income')['sheet'] - $section($before, 'income')['sheet'], 90000));
    $check('the ledger does not count it as income', $near($section($after, 'income')['ledger'], $section($before, 'income')['ledger']));
    $check('nothing is left unexplained by it', $near($section($after, 'income')['unexplained'], $section($before, 'income')['unexplained']), (string) $section($after, 'income')['unexplained']);
    $known = collect($after['known_differences'])->pluck('detail')->implode(' ');
    $check('the difference names the amount and the account', str_contains($known, '90,000') && str_contains($known, '4799 Test held for others'), $known);
    $sheet = $balance();
    $check('the result of the year does not move', $near($sheet['yearResult'], $sheetBefore['yearResult']));
    $check('the balance sheet shows it as owed', $near($sheet['payables']->firstWhere('id', $held->id)->balance ?? 0, 90000));
    $check('the balance sheet difference does not move', $near($sheet['difference'], $sheetBefore['difference']));
    $notes = collect(app(FinancialReport::class)->build($year, $to)['notes'])->keyBy('title');
    $text = $notes[__('Money held for others')]['text'] ?? '';
    $check('the report says cash includes it', str_contains($text, format_amount(90000)) && str_contains($text, '4799'), $text);

    $expense = new Expense();
    $expense->forceFill(['category_id' => $out->category_id, 'title' => 'Sent on', 'amount' => 90000, 'date' => $day, 'payment_method' => 1, 'status' => 1, 'created_by' => $user])->save();
    $sent = $sheetNow();
    $check('sending it on is no cost in the ledger', $near($section($sent, 'expenditure')['ledger'], $section($before, 'expenditure')['ledger']));
    $check('and leaves nothing unexplained', $near($section($sent, 'expenditure')['unexplained'], $section($before, 'expenditure')['unexplained']));
    $check('nothing is owed any more', $balance()['payables']->firstWhere('id', $held->id) === null);
    $notes = collect(app(FinancialReport::class)->build($year, $to)['notes'])->keyBy('title');
    $check('the note goes', !isset($notes[__('Money held for others')]) || !str_contains($notes[__('Money held for others')]['text'], '4799'));

    // A cost posted to equipment under an expenditure line is still a fault.
    $asset = ChartOfAccount::where('account_code', 'like', '24%')->where('account_category', 'detail')->value('id');
    if ($asset) {
        DB::table('default_account_mappings')->where('id', $out->id)->update(['debit_account_id' => $asset]);
        $wrong = new Expense();
        $wrong->forceFill(['category_id' => $out->category_id, 'title' => 'Wrong account', 'amount' => 700, 'date' => $day, 'payment_method' => 1, 'status' => 1, 'created_by' => $user])->save();
        $check('real drift is still reported', $near($section($sheetNow(), 'expenditure')['unexplained'] - $section($sent, 'expenditure')['unexplained'], 700));
    }
} catch (Throwable $e) {
    $check('no error', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel()) {
        DB::rollBack();
    }
}
$check('nothing is left behind', !DB::table('chart_of_accounts')->where('account_code', '4799')->exists());
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
