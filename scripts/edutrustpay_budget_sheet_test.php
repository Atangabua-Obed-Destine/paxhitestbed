<?php
/**
 * The budget sheet sent to EdutrustPay adds up to the daybook sent beside it:
 * what is on no budget line is a line of its own, and what is neither income nor
 * spending is under "other".
 *
 * Usage: php scripts/edutrustpay_budget_sheet_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\CashBook;
use App\Services\EdutrustPay\DaybookExporter;
use App\Support\PaymentMethod;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Canonical;
use Illuminate\Support\Facades\DB;

school(function (EtpSchool $s) {
    $sheet = fn (string $month) => ($d = app()->make(BudgetSheetExporter::class)->document($month)) ? Canonical::decode(Canonical::encode($d)) : null;
    // No daybook goes for January: the accounts begin in February.
    $book = fn (string $month) => ($d = app()->make(DaybookExporter::class)->document($month)) ? Canonical::decode(Canonical::encode($d)) : ['money_in' => 0, 'money_out' => 0];
    $line = fn (array $sheet, string $section, string $name) => collect($sheet['lines'])->first(fn ($l) => $l['section'] === $section && str_starts_with($l['name'], $name));
    $adds = function (array $sheet, string $column): float {
        $t = array_map(fn ($section) => (float) $section[$column], $sheet['totals']);

        return round(($t['income'] ?? 0) - ($t['expenditure'] ?? 0) - ($t['capital'] ?? 0) - ($t['other'] ?? 0), 2);
    };
    $net = fn (string $month) => (float) $book($month)['money_in'] - (float) $book($month)['money_out'];

    check('no budget covers January: no sheet, rather than an empty one', $sheet('2019-01') === null);

    // Only this school's lines, in a budget from January to June.
    DB::table('budget_lines')->update(['status' => 0]);
    $shop = $s->row('budget_lines', ['code' => 'T1', 'name' => 'Shop (test)', 'section' => 'income', 'status' => 1]);
    $supplies = $s->row('budget_lines', ['code' => 'T2', 'name' => 'Supplies (test)', 'section' => 'expenditure', 'status' => 1]);
    $retired = $s->row('budget_lines', ['code' => 'T3', 'name' => 'Old line (test)', 'section' => 'expenditure', 'status' => 0]);
    $budget = $s->row('budgets', ['title' => 'Budget (test)', 'budget_code' => 'ETPT', 'is_institutional' => 1, 'fiscal_year' => '2019', 'start_date' => '2019-01-01', 'end_date' => '2019-06-30', 'total_amount' => 0]);
    $s->row('budget_allocations', ['budget_id' => $budget, 'budget_line_id' => $supplies, 'allocated_amount' => 300000]);

    echo "\n== February: on a line, on no line, on a retired line ==\n";
    $s->booked('incomes', 80000, '2019-02-05', PaymentMethod::CASH, true, $shop);
    $s->booked('incomes', 25000, '2019-02-06', PaymentMethod::CASH);
    $s->booked('expenses', 30000, '2019-02-07', PaymentMethod::CASH, true, $supplies);
    $s->booked('expenses', 4000, '2019-02-08', PaymentMethod::CASH);
    $s->booked('expenses', 6000, '2019-02-09', PaymentMethod::CASH, true, $retired);
    $february = $sheet('2019-02');
    check('it follows the contract', BudgetSheet::errors($february) === [], BudgetSheet::errors($february));
    check('the bursar\'s own lines come first and are as they were', [$february['lines'][0]['month'], $february['lines'][1]['month'], $february['lines'][1]['budget']] === ['80000.00', '30000.00', '300000.00'], $february['lines']);
    check('income on no line is a line of its own', $line($february, 'income', CashBook::NO_LINE)['month'] === '25000.00', $february['lines']);
    check('spending on no line and on a retired line too', $line($february, 'expenditure', CashBook::NO_LINE)['month'] === '10000.00');
    check('nothing else is added when there is nothing else', ! isset($february['totals']['other']), $february['totals']);
    check('the sheet adds up to the daybook', $adds($february, 'month') === $net('2019-02') && $net('2019-02') === 65000.0, [$adds($february, 'month'), $net('2019-02')]);

    echo "\n== March: loans, capital, a salary, taxes paid later ==\n";
    $s->entry('2019-03-02', ['bank' => 500000, 'capital' => -500000]);
    $s->entry('2019-03-03', ['staff' => 60000, 'cash' => -60000], 'staff_loan', 9001);
    $s->entry('2019-03-04', ['bank' => 30000, 'cash' => -30000]);
    $s->salary(200000, 12060, 8400, 22000, 0, '2019-03', '2019-03-28');
    $s->booked('expenses', 9000, '2019-03-30', PaymentMethod::CASH, false, $supplies);
    $march = $sheet('2019-03');
    check('it follows the contract', BudgetSheet::errors($march) === [], BudgetSheet::errors($march));
    check('capital in less the loan out is under "other", with a minus for money in', (float) $line($march, 'other', 'Loans, capital')['month'] === -440000.0, $march['lines']);
    check('a salary is at its cost on the sheet, and what was not yet paid of it is taken off', (float) $line($march, 'other', 'Salaries, taxes')['month'] === -42460.0, $march['lines']);
    check('the sheet adds up to the daybook', $adds($march, 'month') === round($net('2019-03'), 2), [$adds($march, 'month'), $net('2019-03')]);
    check('and since the budget began', $adds($march, 'to_date') === round($net('2019-01') + $net('2019-02') + $net('2019-03'), 2), [$adds($march, 'to_date')]);

    echo "\n== April: the taxes are paid over, an expense is taken back ==\n";
    $s->entry('2019-04-10', ['tax' => 12060, 'social' => 30400, 'bank' => -42460], 'tax_remittance', 9002);
    $s->reverse((int) DB::table('journal_entries')->where('reference_type', 'expense')->where('entry_date', '2019-02-07')->value('id'), '2019-04-12');
    $april = $sheet('2019-04');
    check('paid over in April: money out, no new cost', (float) $line($april, 'other', 'Salaries, taxes')['month'] === 42460.0, $april['lines']);
    $words = 'Counted in another month, or for another amount, in the daybook';
    check('what the daybook has otherwise is said, not hidden', (float) $line($april, 'other', $words)['month'] === -30000.0, $april['lines']);
    check('the sheet adds up to the daybook', $adds($april, 'month') === round($net('2019-04'), 2), [$adds($april, 'month'), $net('2019-04')]);
    check('and since the budget began', $adds($april, 'to_date') === round(array_sum(array_map($net, ['2019-01', '2019-02', '2019-03', '2019-04'])), 2));

    echo "\n== A fee the accounts have nothing of ==\n";
    // 60,000 of 20 May, then 25,000 of 10 April: the page here has it all in April, on the day of the payment typed last.
    $fee = $s->row('fees', ['student_enroll_id' => $s->student(), 'category_id' => $s->category, 'fee_amount' => 85000, 'paid_amount' => 85000, 'assign_date' => '2019-04-01', 'due_date' => '2019-04-01',
        'pay_date' => '2019-04-10', 'payment_method' => 1, 'status' => 1]);
    foreach (['2019-05-20' => 60000, '2019-04-10' => 25000] as $day => $amount) {
        $s->row('payment_receipts', ['fee_id' => $fee, 'payment_date' => $day, 'amount' => $amount, 'payment_method' => 1, 'verification_status' => 'approved', 'verified_at' => '2019-05-21 09:00:00']);
    }
    [$april, $may] = [$sheet('2019-04'), $sheet('2019-05')];
    check('April\'s sheet has 60,000 that the daybook has in May', [(float) $line($april, 'other', $words)['month'], (float) $line($may, 'other', $words)['month']] === [30000.0, -60000.0], [$april['lines'], $may['lines']]);
    check('it says so without naming the accounts, which have none of it', DB::table('journal_entries')->where('reference_type', 'fee')->where('reference_id', $fee)->doesntExist()
        && collect($april['lines'])->every(fn ($l) => ! str_contains($l['name'], 'accounts')));
    check('both sheets add up to the daybook', [$adds($april, 'month'), $adds($may, 'month')] === [round($net('2019-04'), 2), round($net('2019-05'), 2)], [$adds($april, 'month'), $net('2019-04'), $adds($may, 'month'), $net('2019-05')]);

    echo "\n== When it goes again ==\n";
    $exporter = app()->make(BudgetSheetExporter::class);
    check('a sheet with a budget and no money counts as empty', $exporter->isEmpty($sheet('2019-01')) && ! $exporter->isEmpty($february));
});
