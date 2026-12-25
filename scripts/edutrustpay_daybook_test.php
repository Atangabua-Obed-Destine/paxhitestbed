<?php
/**
 * The daybook sent to EdutrustPay: every movement of cash, bank and mobile
 * money, so that money in less money out is the change in cash of the monthly
 * report, with the way each one was really paid.
 *
 * Usage: php scripts/edutrustpay_daybook_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Services\EdutrustPay\CashBook;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\LedgerSummaryService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Support\FeesPaymentMethod;
use App\Support\PaymentMethod;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Daybook;
use Illuminate\Support\Facades\DB;

school(function (EtpSchool $s) {
    $book = fn (string $month) => Canonical::decode(Canonical::encode(app()->make(DaybookExporter::class)->document($month)));
    $line = fn (array $daybook, string $source) => collect($daybook['lines'])->where('source_id', $source)->values();
    $net = fn (array $daybook) => (float) $daybook['money_in'] - (float) $daybook['money_out'];
    $change = fn (string $month) => (float) (new LedgerSummaryService($month))->cash()['movement']->value();

    echo "\n== How it was paid, in the school's own numbers ==\n";
    $words = [PaymentMethod::CASH => 'cash', PaymentMethod::BANK => 'bank', PaymentMethod::MTN_MOMO => 'mobile_money', PaymentMethod::ORANGE_MONEY => 'mobile_money', PaymentMethod::OTHER => 'other'];
    $bad = array_filter($words, fn ($word, $code) => CashBook::method($code) !== $word, ARRAY_FILTER_USE_BOTH);
    check('incomes and expenses: 1 cash, 2 bank, 3 MTN, 4 Orange, other', $bad === [], $bad);
    $allowed = ['cash', 'bank', 'mobile_money', 'card', 'cheque', 'online', 'other'];
    $names = method_exists(FeesPaymentMethod::class, 'all') ? array_keys(FeesPaymentMethod::all()) : range(1, 8);
    check('every way of paying a fee has a word the console knows', array_diff(array_map(fn ($code) => CashBook::feeMethod($code), $names), $allowed) === []);
    check('fees: cash is 2, MTN is 3, bank is 4', [CashBook::feeMethod(FeesPaymentMethod::CASH), CashBook::feeMethod(3), CashBook::feeMethod(4)] === ['cash', 'mobile_money', 'bank']);
    check('nothing recorded stays unknown, it is not called cash', CashBook::method(null) === null && CashBook::feeMethod(null) === null);

    echo "\n== March: money of every kind ==\n";
    $enrolment = $s->student();
    $fee = $s->fee($enrolment, 100000, '2019-03-01');
    $s->pay($fee, 40000, '2019-03-05', 3, 'momo');
    $income = $s->booked('incomes', 25000, '2019-03-06', PaymentMethod::CASH);
    $expense = $s->booked('expenses', 9000, '2019-03-07', PaymentMethod::CASH);
    $s->entry('2019-03-08', ['bank' => 2000000, 'capital' => -2000000]);
    $s->entry('2019-03-09', ['staff' => 60000, 'cash' => -60000], 'staff_loan', 9001);
    $s->entry('2019-03-10', ['bank' => 30000, 'cash' => -30000]);
    $salary = $s->salary(200000, 12060, 8400, 22000, 20000, '2019-03', '2019-03-28');
    $s->entry('2019-03-29', ['tax' => 12060, 'social' => 30400, 'bank' => -42460], 'tax_remittance', 9002);

    $march = $book('2019-03');
    check('it follows the contract', Daybook::errors($march) === [], Daybook::errors($march));
    check('money in less money out is the change in cash of the report', abs($net($march) - $change('2019-03')) < 0.01, [$net($march), $change('2019-03')]);
    check('and the report says the same', (float) Canonical::decode(Canonical::encode(app(PeriodReportBuilder::class)->build('2019-03')))['financial']['cash']['movement'] === $net($march));

    $kinds = collect($march['lines'])->groupBy('kind')->map->count();
    check('capital, loan and both sides of the transfer are there, as neither income nor spending', $kinds['other'] === 4, $kinds);
    check('capital put in is money in', (float) collect($march['lines'])->firstWhere('heading', 'Capital and funds put in')['amount'] === 2000000.0);
    check('taxes and insurance paid over: one line for each', $kinds['remittance'] === 2 && collect($march['lines'])->where('kind', 'remittance')->sum(fn ($l) => (float) $l['amount']) === 42460.0, $kinds);

    $paid = $line($march, 'payroll:' . $salary['id']);
    check('a salary is what was paid out, not what it cost', $paid->count() === 1 && (float) $paid[0]['amount'] === 159540.0 && $paid[0]['method'] === 'bank', $paid);
    check('the fee was paid by mobile money', $line($march, 'fee:' . $fee)[0]['method'] === 'mobile_money');
    check('the income and the expense in cash, not by card', $line($march, 'income:' . $income)[0]['method'] === 'cash' && $line($march, 'expense:' . $expense)[0]['method'] === 'cash');

    echo "\n== April: corrections ==\n";
    $s->reverse($salary['entry'], '2019-04-03');
    $wrong = $s->entry('2019-04-10', ['supplies' => 5000, 'cash' => -5000]);
    $s->reverse($wrong, '2019-04-11');
    $april = $book('2019-04');
    $back = $line($april, 'payroll:' . $salary['id']);
    check('a cancelled salary takes money out back, it is never money in', $back->count() === 1 && $back[0]['direction'] === 'out' && (float) $back[0]['amount'] === -159540.0, $back);
    check('it says what it corrects', str_starts_with($back[0]['description'] ?? '', 'Correction of 28 Mar 2019'), $back[0]['description'] ?? '');
    check('an entry and its correction in the same month are both left out', count($april['lines']) === 1, count($april['lines']));
    check('and the month still agrees with the report', abs($net($april) - $change('2019-04')) < 0.01, [$net($april), $change('2019-04')]);
    check('it follows the contract', Daybook::errors($april) === [], Daybook::errors($april));
    check('March did not change', Canonical::encode($book('2019-03')['lines']) === Canonical::encode($march['lines']));

    echo "\n== May: money the ledger does not have ==\n";
    $lost = $s->booked('expenses', 7000, '2019-05-06', PaymentMethod::ORANGE_MONEY, false);
    $may = $book('2019-05');
    $difference = app()->make(DaybookExporter::class)->difference('2019-05');
    check('it is listed, and says so', str_contains($line($may, 'expense:' . $lost)[0]['description'] ?? '', 'not yet in the ledger'), $may['lines']);
    check('the difference from the report is known', $difference['count'] === 1 && $difference['amount']->value() === '-7000.00' && $net($may) - $change('2019-05') === -7000.0,
        [$difference['count'], $difference['amount']->value()]);
});
