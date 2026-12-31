<?php
/**
 * A payment whose month was closed: cancelled, typed again, typed late.
 *
 * The school's ledger never writes in a closed month. A payment typed with a
 * day in one, and the cancellation of one, are in the ledger the day they were
 * made. The reports must say the same: at every month end what was collected is
 * the fee money in the ledger, and no payment is there twice.
 *
 * Everything is recorded with the school's own services, as in real life.
 *
 * Usage: php scripts/edutrustpay_closed_months_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Models\Fee;
use App\Models\PaymentPlanInstallment;
use App\Services\Accounting\StudentCreditLedger;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\FeePositions;
use App\Services\EdutrustPay\OwedService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\FeeDuplicateRepair;
use App\Services\FeeLedgerPosting;
use App\Services\FeePaymentRecorder;
use App\Services\FeePaymentReversal;
use App\Services\InstallmentPaymentReversal;
use App\Services\StudentCreditService;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

const CASH = 1;
const MOMO = 3;
const BANK = 4;

school(function (EtpSchool $s) {
    $s->accounts['credits'] = $s->row('chart_of_accounts', ['account_code' => '4190T', 'account_name' => 'Paid ahead by students', 'class_number' => 4, 'normal_balance' => 'credit']);
    DB::table('accounting_settings')->where('setting_key', StudentCreditLedger::SETTING)->delete();
    $s->row('accounting_settings', ['setting_key' => StudentCreditLedger::SETTING, 'setting_value' => (string) $s->accounts['credits']]);
    $s->row('default_account_mappings', ['mapping_type' => 'fee_category', 'category_id' => $s->category, 'debit_account_id' => $s->accounts['cash'], 'credit_account_id' => $s->accounts['fees'], 'status' => 'active']);
    Auth::guard('web')->login(App\User::first() ?? App\User::find($s->row('users', ['staff_id' => 'ETPT', 'first_name' => 'Staff', 'last_name' => 'Member', 'email' => 'staff@school.test'])));

    $on = fn (string $moment) => Carbon::setTestNow(strlen($moment) > 10 ? $moment : $moment . ' 09:00:00');
    $charge = fn (float $amount) => Fee::create(['student_enroll_id' => $s->student(), 'category_id' => $s->category, 'fee_amount' => $amount, 'fine_amount' => 0,
        'discount_amount' => 0, 'paid_amount' => 0, 'assign_date' => '2019-01-03', 'due_date' => '2019-01-03', 'status' => 0]);
    // A payment of a day, typed on that day unless another is given.
    $take = function (Fee $fee, float $amount, string $day, int $way, ?string $typed = null) use ($on) {
        $on($typed ?? $day);

        return app(FeePaymentRecorder::class)->record($fee->fresh(), $amount, ['pay_date' => $day, 'payment_method' => $way, 'user_id' => Auth::id()])['receipt'];
    };
    $cancel = function (Fee $fee, $receipt, string $moment) use ($on) {
        $on($moment);
        $said = app(FeePaymentReversal::class)->reverse($fee->fresh(), [is_string($receipt) ? $receipt : (string) $receipt->id], 'Typed wrong');
        check('cancelled', $said['ok'], $said);
    };
    // Months close in order, at a moment that is kept. A new case begins with every month
    // open again, and what was counted before must stay right.
    $close = function (array $months, string $at) {
        foreach ($months as $month) {
            DB::table('accounting_periods')->where('name', Carbon::parse($month . '-01')->format('F Y'))->where('start_date', $month . '-01')->update(['is_closed' => 1, 'closed_at' => $at . ' 08:00:00']);
        }
    };
    $case = function (string $title) use ($s, $on) {
        echo "\n== $title ==\n";
        DB::table('accounting_periods')->where('fiscal_year_id', $s->year)->update(['is_closed' => 0, 'closed_at' => null]);
        $on('2019-01-03');
    };

    $ends = ['2019-01-31', '2019-02-28', '2019-03-31', '2019-04-30', '2019-05-31'];
    // Collected, owed and paid too much on a fee at each of the five month ends, in thousands.
    $of = fn (Fee $fee) => array_map(function (string $day) use ($fee) {
        $position = collect((new FeePositions())->at($day))->firstWhere('id', $fee->id);

        return $position ? [$position->collected / 100000, $position->owed / 100000, $position->overpaid / 100000] : null;
    }, $ends);
    // What the ledger has of all fee money, against what is said to be collected; and what is owed against 411.
    $off = fn () => array_map(function (string $day) use ($s) {
        $ledger = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversed_entry_id')->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.class_number', 5)->where('e.is_posted', 1)->where('e.fiscal_year_id', $s->year)->where('e.entry_date', '<=', $day)
            ->whereIn(DB::raw('COALESCE(o.reference_type, e.reference_type)'), ['fee', 'fee_receipt', 'payment_plan_payment', 'student_credit_receipt'])
            ->sum(DB::raw('l.debit - l.credit'));

        return (new FeePositions())->received($day) - (int) round(100 * $ledger);
    }, $ends);
    $owedApart = fn () => array_map(fn (string $day) => app()->make(OwedService::class)->againstLedger($day)['difference'], $ends);
    $agrees = fn () => check('at every month end it is the fee money in the ledger, and what is owed is its 411', $off() === [0, 0, 0, 0, 0] && $owedApart() === [0, 0, 0, 0, 0], [$off(), $owedApart()]);
    $lines = fn (string $month, Fee $fee) => collect(app()->make(DaybookExporter::class)->document($month)['lines'])->where('source_id', 'fee:' . $fee->id)
        ->map(fn ($l) => [substr($l['date'], 8), (float) (string) (is_object($l['amount']) ? $l['amount']->value() : $l['amount']), $l['method'] ?? null])->values()->all();

    $case('Cancelled and typed again with another amount');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', MOMO);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $agrees();
    $january = $lines('2019-01', $fee);
    $report = fn (string $month) => Fingerprint::of(Canonical::decode(Canonical::encode(app()->make(PeriodReportBuilder::class)->build($month))));
    $on('2019-03-06');
    $filed = [$report('2019-01'), $report('2019-02')];
    $cancel($fee, $first, '2019-04-20');
    $take($fee, 57000, '2019-01-12', MOMO, '2019-04-20');
    check('the reports of the closed months are as they were: none goes again', [$report('2019-01'), $report('2019-02')] === $filed);
    check('75,000 until April, then 57,000: never the two together', $of($fee) === [[75, 25, 0], [75, 25, 0], [75, 25, 0], [57, 43, 0], [57, 43, 0]], $of($fee));
    $agrees();
    check('the daybook of January is as it was', $lines('2019-01', $fee) === $january && $january === [['12', 75000.0, 'mobile_money']], $lines('2019-01', $fee));
    check('April takes the first back and has the second', $lines('2019-04', $fee) === [['20', -75000.0, 'mobile_money'], ['20', 57000.0, 'mobile_money']], $lines('2019-04', $fee));

    $case('Typed again the same, paid another way');
    $fee = $charge(200000);
    $first = $take($fee, 200000, '2019-01-14', CASH);
    $close(['2019-01'], '2019-02-05');
    $share = (new FeePositions())->waysOfPaying('2019-01-31');
    $cancel($fee, $first, '2019-04-21');
    $take($fee, 200000, '2019-01-14', BANK, '2019-04-21');
    check('paid once all along', $of($fee) === array_fill(0, 5, [200, 0, 0]), $of($fee));
    $agrees();
    check('January still says cash', $lines('2019-01', $fee) === [['14', 200000.0, 'cash']], $lines('2019-01', $fee));
    check('April takes the cash back and has it by bank', $lines('2019-04', $fee) === [['21', -200000.0, 'cash'], ['21', 200000.0, 'bank']], $lines('2019-04', $fee));
    check('and so does the share in cash', (new FeePositions())->waysOfPaying('2019-01-31') === $share
        && (new FeePositions())->waysOfPaying('2019-04-30')['cash'] === $share['cash'] - 20000000, (new FeePositions())->waysOfPaying('2019-01-31'));

    $case('Typed again with another day of the closed month');
    $fee = $charge(100000);
    $first = $take($fee, 60000, '2019-01-15', CASH);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $cancel($fee, $first, '2019-03-10');
    $take($fee, 60000, '2019-01-09', CASH, '2019-03-11');
    check('60,000 all along', $of($fee) === array_fill(0, 5, [60, 40, 0]), $of($fee));
    $agrees();

    $case('Typed again first, cancelled after');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $take($fee, 57000, '2019-01-12', CASH, '2019-04-18');
    $cancel($fee, $first, '2019-04-20');
    check('75,000 until April, then 57,000', $of($fee) === [[75, 25, 0], [75, 25, 0], [75, 25, 0], [57, 43, 0], [57, 43, 0]], $of($fee));
    $agrees();
    check('and the daybook of January says how it was paid', $lines('2019-01', $fee) === [['12', 75000.0, 'cash']], $lines('2019-01', $fee));

    $case('Cancelled twice');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($fee, $first, '2019-03-20 09:00:00');
    $second = $take($fee, 57000, '2019-01-12', MOMO, '2019-03-20 09:10:00');
    $close(['2019-02', '2019-03'], '2019-04-05');
    $cancel($fee, $second, '2019-04-20 09:00:00');
    $third = $take($fee, 58000, '2019-01-12', BANK, '2019-04-20 09:10:00');
    check('each only while it stood', $of($fee) === [[75, 25, 0], [75, 25, 0], [57, 43, 0], [58, 42, 0], [58, 42, 0]], $of($fee));
    $agrees();
    check('April says how the second and the third were paid', $lines('2019-04', $fee) === [['20', -57000.0, 'mobile_money'], ['20', 58000.0, 'bank']], $lines('2019-04', $fee));
    $cancel($fee, $third, '2019-04-20 09:20:00');
    $take($fee, 59000, '2019-01-12', BANK, '2019-04-20 09:30:00');
    check('one that stood ten minutes was never there', $of($fee) === [[75, 25, 0], [75, 25, 0], [57, 43, 0], [59, 41, 0], [59, 41, 0]], $of($fee));
    $agrees();

    $case('Typed on the wrong student, then on the right one');
    [$wrong, $right] = [$charge(80000), $charge(80000)];
    $first = $take($wrong, 80000, '2019-01-16', CASH);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $cancel($wrong, $first, '2019-04-02');
    $take($right, 80000, '2019-01-16', CASH, '2019-04-03');
    check('the wrong one had it until April, the right one from then', [$of($wrong), $of($right)] === [[[80, 0, 0], [80, 0, 0], [80, 0, 0], [0, 80, 0], [0, 80, 0]],
        [[0, 80, 0], [0, 80, 0], [0, 80, 0], [80, 0, 0], [80, 0, 0]]], [$of($wrong), $of($right)]);
    $agrees();

    $case('Typed late, nothing cancelled');
    $fee = $charge(90000);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $take($fee, 90000, '2019-02-15', CASH, '2019-04-11');
    check('the closed months stay as they were closed', $of($fee) === [[0, 90, 0], [0, 90, 0], [0, 90, 0], [90, 0, 0], [90, 0, 0]], $of($fee));
    $agrees();

    $case('Typed late, and more than the fee: the rest is held for later');
    $fee = $charge(90000);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $take($fee, 90000, '2019-02-15', CASH, '2019-04-11');
    app(StudentCreditService::class)->createPrepayment($fee->fresh(), 30000, ['pay_date' => '2019-02-15', 'payment_method' => CASH]);
    $agrees();

    $case('Typed late, before the month was closed');
    $fee = $charge(90000);
    $take($fee, 90000, '2019-01-15', CASH, '2019-02-10');
    $close(['2019-01'], '2019-03-05');
    check('it is on its own day', $of($fee) === array_fill(0, 5, [90, 0, 0]), $of($fee));
    $agrees();

    $case('Another payment moved it before it was cancelled');
    $fee = $charge(200000);
    $first = $take($fee, 75000, '2019-01-12', MOMO);
    $close(['2019-01'], '2019-02-05');
    $take($fee, 50000, '2019-03-15', CASH);
    $cancel($fee, $first, '2019-03-20');
    check('January keeps it, March no longer has it', $of($fee) === [[75, 125, 0], [75, 125, 0], [50, 150, 0], [50, 150, 0], [50, 150, 0]], $of($fee));
    $agrees();

    $case('A payment without a receipt, cancelled');
    $fee = $charge(50000);
    $on('2019-01-16');
    DB::table('fees')->where('id', $fee->id)->update(['paid_amount' => 50000, 'pay_date' => '2019-01-16', 'payment_method' => CASH, 'status' => 1]);
    app(FeeLedgerPosting::class)->resync($fee->fresh());
    $close(['2019-01', '2019-02'], '2019-03-05');
    $cancel($fee, FeePaymentReversal::WITHOUT_RECEIPT, '2019-04-12');
    check('it counts until April', $of($fee) === [[50, 0, 0], [50, 0, 0], [50, 0, 0], [0, 50, 0], [0, 50, 0]], $of($fee));
    $agrees();

    foreach ([40000 => 'less', 100000 => 'more'] as $loose => $what) {
        $case("Money without a receipt beside a receipt that is corrected, $what than it");
        $fee = $charge(300000);
        $on('2019-01-10');
        DB::table('fees')->where('id', $fee->id)->update(['paid_amount' => $loose, 'pay_date' => '2019-01-10', 'payment_method' => CASH, 'status' => 2]);
        app(FeeLedgerPosting::class)->resync($fee->fresh());
        $first = $take($fee, 75000, '2019-01-12', MOMO);
        $close(['2019-01'], '2019-02-05');
        $january = $lines('2019-01', $fee);
        check('January: one by mobile money, and how the other was paid is not known', $january === [['12', 75000.0, 'mobile_money'], ['12', (float) $loose, null]], $january);
        $cancel($fee, $first, '2019-04-20 09:00:00');
        $take($fee, 57000, '2019-01-12', MOMO, '2019-04-20 09:10:00');
        check('it stays so', $lines('2019-01', $fee) === $january, $lines('2019-01', $fee));
        check('April takes the same back', array_slice($lines('2019-04', $fee), 0, 2) === [['20', -75000.0, 'mobile_money'], ['20', (float) -$loose, null]], $lines('2019-04', $fee));
        $cancel($fee, FeePaymentReversal::WITHOUT_RECEIPT, '2019-04-21');
        check('also when the money without a receipt is cancelled in its turn', $lines('2019-01', $fee) === $january, $lines('2019-01', $fee));
        $agrees();
    }

    $case('Two payments in one entry, the earlier one typed last');
    $fee = $charge(300000);
    $take($fee, 60000, '2019-01-20', CASH);
    $take($fee, 25000, '2019-01-15', MOMO, '2019-01-21');
    $close(['2019-01'], '2019-02-05');
    $january = $lines('2019-01', $fee);
    $take($fee, 10000, '2019-04-10', CASH);
    check('January says the same, in the same order', $lines('2019-01', $fee) === $january && count($january) === 2, [$january, $lines('2019-01', $fee)]);

    $case('An instalment of a payment plan');
    $fee = $charge(100000);
    $plan = $s->row('payment_plans', ['fee_id' => $fee->id, 'student_id' => $fee->studentEnroll->student_id, 'total_amount' => 100000, 'installments_count' => 2, 'status' => 'active']);
    DB::table('fees')->where('id', $fee->id)->update(['payment_plan_id' => $plan]);
    [$one, $two] = array_map(fn (int $n) => $s->row('payment_plan_installments', ['payment_plan_id' => $plan, 'installment_number' => $n, 'amount' => 50000, 'due_date' => '2019-06-30']), [1, 2]);
    $pay = function (int $instalment, float $amount, string $day, int $way, ?string $typed = null) use ($on) {
        $on($typed ?? $day);

        return PaymentPlanInstallment::find($instalment)->recordPayment($amount, ['payment_date' => $day, 'payment_method' => $way, 'paid_by_type' => 'admin', 'paid_by_id' => Auth::id()]);
    };
    $first = $pay($one, 50000, '2019-01-12', 1);
    $pay($two, 20000, '2019-03-12', 1);
    $close(['2019-01', '2019-02'], '2019-03-05');
    $on('2019-04-20');
    $said = app(InstallmentPaymentReversal::class)->reverse($first->fresh(), 'Typed wrong');
    check('cancelled', $said['reversed'], $said);
    $pay($one, 40000, '2019-01-12', 3, '2019-04-20');
    check('50,000 until April, then 40,000', $of($fee) === [[50, 50, 0], [50, 50, 0], [70, 30, 0], [60, 40, 0], [60, 40, 0]], $of($fee));
    $agrees();

    $case('While the month is open');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $cancel($fee, $first, '2019-04-20');
    $take($fee, 57000, '2019-01-12', CASH, '2019-04-20');
    check('the first was never there', $of($fee) === array_fill(0, 5, [57, 43, 0]), $of($fee));
    $agrees();

    $case('A payment of an open month, cancelled, beside one of a closed month');
    [$wrong, $right] = [$charge(300000), $charge(300000)];
    $take($wrong, 100000, '2019-01-10', CASH);
    $close(['2019-01'], '2019-02-05');
    $first = $take($wrong, 75000, '2019-02-27', MOMO, '2019-03-01'); // moves the entry of January to March
    $cancel($wrong, $first, '2019-03-02');
    check('cancelled only: it was never there', $of($wrong) === array_fill(0, 5, [100, 200, 0]), $of($wrong));
    $agrees();
    $take($right, 75000, '2019-02-27', MOMO, '2019-03-02');
    check('typed on the right student: once in February', [$of($wrong), $of($right)] === [array_fill(0, 5, [100, 200, 0]), [[0, 300, 0], [75, 225, 0], [75, 225, 0], [75, 225, 0], [75, 225, 0]]], [$of($wrong), $of($right)]);
    $agrees();

    $case('Several of them');
    $fee = $charge(300000);
    $take($fee, 100000, '2019-01-10', CASH);
    $second = $take($fee, 40000, '2019-01-20', MOMO);
    $close(['2019-01'], '2019-02-05');
    $first = $take($fee, 75000, '2019-02-27', MOMO, '2019-03-01');
    $third = $take($fee, 30000, '2019-02-12', CASH, '2019-03-01 11:00:00');
    $cancel($fee, $first, '2019-03-05');
    check('the other one of February stays', $of($fee) === [[140, 160, 0], [170, 130, 0], [170, 130, 0], [170, 130, 0], [170, 130, 0]], $of($fee));
    $agrees();
    $cancel($fee, $third, '2019-03-06');
    $cancel($fee, $second, '2019-04-06');
    check('none of February is left, and the one of January counts until the ledger moved it in March', $of($fee) === [[140, 160, 0], [140, 160, 0], [100, 200, 0], [100, 200, 0], [100, 200, 0]], $of($fee));
    $agrees();

    $case('And a payment typed after the month was opened again');
    $fee = $charge(300000);
    $take($fee, 100000, '2019-02-05', CASH);
    $close(['2019-01', '2019-02'], '2019-03-01');
    $take($fee, 20000, '2019-03-02', CASH); // moves the entry of February to March
    DB::table('accounting_periods')->where('fiscal_year_id', $s->year)->where('start_date', '2019-02-01')->update(['is_closed' => 0, 'closed_at' => null]);
    $first = $take($fee, 75000, '2019-02-20', MOMO, '2019-03-10');
    $cancel($fee, $first, '2019-03-12');
    check('it was never there', $of($fee) === [[0, 300, 0], [100, 200, 0], [120, 180, 0], [120, 180, 0], [120, 180, 0]], $of($fee));
    $agrees();

    $case('Another payment with an older day, typed weeks after a cancellation');
    $fee = $charge(300000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($fee, $first, '2019-03-20');
    $take($fee, 40000, '2019-02-28', BANK, '2019-04-08');
    check('it replaces nothing: the first counts until it was cancelled', $of($fee) === [[75, 225, 0], [115, 185, 0], [40, 260, 0], [40, 260, 0], [40, 260, 0]], $of($fee));
    $agrees();

    $case('Typed again wrongly, taken back, and typed again');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($fee, $first, '2019-04-20 09:00:00');
    $second = $take($fee, 57000, '2019-02-12', CASH, '2019-04-20 09:10:00');
    $cancel($fee, $second, '2019-04-20 09:20:00');
    $take($fee, 57000, '2019-01-12', CASH, '2019-04-20 09:30:00');
    check('one that was never there replaces nothing', $of($fee) === [[75, 25, 0], [75, 25, 0], [75, 25, 0], [57, 43, 0], [57, 43, 0]], $of($fee));
    $agrees();

    // From here the ledger itself has the payment twice: in the closed month and in the open one.
    $case('Typed again with a day in a month still open');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($fee, $first, '2019-04-20');
    $take($fee, 57000, '2019-03-04', CASH, '2019-04-20');
    check('January keeps the first, March has the second, and no month both', $of($fee) === [[75, 25, 0], [75, 25, 0], [57, 43, 0], [57, 43, 0], [57, 43, 0]], $of($fee));
    check('the ledger has 75,000 more in March', $off() === [0, 0, -7500000, 0, 0], $off());

    $case('And the second one cancelled too, once its own month was closed');
    $fee = $charge(100000);
    $first = $take($fee, 75000, '2019-01-12', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($fee, $first, '2019-03-20');
    $second = $take($fee, 57000, '2019-02-04', CASH, '2019-03-25');
    $close(['2019-02', '2019-03'], '2019-04-05');
    $cancel($fee, $second, '2019-05-10');
    check('February and March stay as they were closed', $of($fee) === [[75, 25, 0], [57, 43, 0], [57, 43, 0], [57, 43, 0], [0, 100, 0]], $of($fee));

    $months = array_filter(['2019-01', '2019-02', '2019-03', '2019-04', '2019-05'], function (string $month) {
        $book = app()->make(DaybookExporter::class);

        return $book->errors($book->document($month)) !== [] || $book->difference($month)['count'] !== 0;
    });
    check('every daybook is valid and wholly in the ledger', $months === [], $months);

    $case('Moved to the original fee, with a cancelled receipt among its payments');
    $apart = $off(); // the case before this one
    $original = $charge(150000);
    $copy = Fee::create(['student_enroll_id' => $original->student_enroll_id] + $original->only(['category_id', 'fee_amount', 'fine_amount', 'discount_amount', 'paid_amount', 'assign_date', 'due_date', 'status']));
    $first = $take($copy, 90000, '2019-01-15', CASH);
    $close(['2019-01'], '2019-02-05');
    $cancel($copy, $first, '2019-03-10');
    $take($copy, 60000, '2019-03-11', CASH);
    $counted = fn () => array_map(fn (string $day) => (new FeePositions())->received($day), $ends);
    $before = $counted();
    $on('2019-05-25');
    app(FeeDuplicateRepair::class)->movePayment($original->fresh(), $copy->fresh(), (int) Auth::id(), 'Moved here (test).', 'Moved away (test).', 'Moved (test).');
    check('it says when it was cancelled, not when it was moved', DB::table('payment_receipts')->where('id', $first->id)->get(['fee_id', 'updated_at'])->map(fn ($r) => (array) $r)->all() === [['fee_id' => $original->id, 'updated_at' => '2019-03-10 09:00:00']],
        DB::table('payment_receipts')->where('id', $first->id)->first());
    check('90,000 until March, then 60,000, as before the move', $of($original) === [[90, 60, 0], [90, 60, 0], [60, 90, 0], [60, 90, 0], [60, 90, 0]] && $counted() === $before, [$of($original), $before, $counted()]);
    check('and no further from the ledger than before', $off() === $apart, [$apart, $off()]);
});
