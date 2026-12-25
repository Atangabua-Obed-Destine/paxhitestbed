<?php
/**
 * What the reports to EdutrustPay say about money students paid, when it does
 * not simply come in once and stay: given back, paid in two ways, paid on two
 * days, moved to another fee, cancelled.
 *
 * Everything is recorded with the school's own services, so the ledger is
 * written as it is in real life. What is owed must equal the school's own fees
 * report, and what was collected must equal the money in the ledger.
 *
 * Usage: php scripts/edutrustpay_fees_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Models\Fee;
use App\Models\StudentCredit;
use App\Models\StudentEnroll;
use App\Services\Accounting\StudentCreditLedger;
use App\Services\EdutrustPay\FeePositions;
use App\Services\EdutrustPay\OwedService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\FeePaymentRecorder;
use App\Services\StudentCreditService;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

const CASH = 1;
const MOMO = 3;
const BANK = 4;

school(function (EtpSchool $s) {
    // Fees of this school go to the ledger by themselves, as in a real one.
    $s->accounts['credits'] = $s->row('chart_of_accounts', ['account_code' => '4190T', 'account_name' => 'Paid ahead by students', 'class_number' => 4, 'normal_balance' => 'credit']);
    DB::table('accounting_settings')->where('setting_key', StudentCreditLedger::SETTING)->delete();
    $s->row('accounting_settings', ['setting_key' => StudentCreditLedger::SETTING, 'setting_value' => (string) $s->accounts['credits']]);
    $s->row('default_account_mappings', ['mapping_type' => 'fee_category', 'category_id' => $s->category, 'debit_account_id' => $s->accounts['cash'], 'credit_account_id' => $s->accounts['fees'], 'status' => 'active']);
    Auth::guard('web')->login(App\User::first() ?? App\User::find($s->row('users', ['staff_id' => 'ETPT', 'first_name' => 'Staff', 'last_name' => 'Member', 'email' => 'staff@school.test'])));

    $credits = app(StudentCreditService::class);
    $on = fn (string $day) => Carbon::setTestNow($day . ' 09:00:00');
    $charge = fn (int $enrolment, float $amount, string $day, array $more = []) => Fee::create($more + ['student_enroll_id' => $enrolment, 'category_id' => $s->category,
        'fee_amount' => $amount, 'fine_amount' => 0, 'discount_amount' => 0, 'paid_amount' => 0, 'assign_date' => $day, 'due_date' => $day, 'status' => 0]);
    $take = function (Fee $fee, float $amount, string $day, ?int $way) use ($on) {
        $on($day);

        return app(FeePaymentRecorder::class)->record($fee->fresh(), $amount, ['pay_date' => $day, 'payment_method' => $way, 'user_id' => Auth::id()])['receipt'];
    };
    $giveBack = function (StudentCredit $credit, string $day, string $way = 'cash') use ($on, $credits) {
        $on($day);
        $credits->processRefund($credits->approveRefund($credits->requestRefund($credit->fresh(), 'Left the school')), $way);
    };

    // Built afresh each time: the services keep what they have read.
    $builder = fn () => app()->make(PeriodReportBuilder::class);
    $report = fn (string $month) => Canonical::decode(Canonical::encode($builder()->build($month)));
    $collected = fn (string $month) => (float) ($report($month)['operational']['collected'] ?? -1);
    $of = fn (string $day, Fee $fee) => collect((new FeePositions())->at($day))->firstWhere('id', $fee->id);
    $apart = fn (string $day) => app()->make(OwedService::class)->againstLedger($day)['difference'];

    echo "\n== Money given back to a student ==\n";
    $on('2019-01-10');
    $fee = $charge($s->student(), 100000, '2019-01-10');
    $take($fee, 100000, '2019-01-15', CASH);
    $ahead = $credits->createPrepayment($fee->fresh(), 40000, ['pay_date' => '2019-01-15', 'payment_method' => CASH]);
    check('100,000 paid and 40,000 held for later: 140,000 collected', $collected('2019-01') === 140000.0, $collected('2019-01'));
    $giveBack($ahead, '2019-02-12');
    check('the 40,000 given back in February is no longer collected', $collected('2019-02') === 100000.0, $collected('2019-02'));
    check('January keeps it', $collected('2019-01') === 140000.0, $collected('2019-01'));
    check('fees and ledger agree in both months', [$apart('2019-01-31'), $apart('2019-02-28')] === [0, 0], [$apart('2019-01-31'), $apart('2019-02-28')]);

    $fee = $charge($s->student(), 60000, '2019-02-01');
    $take($fee, 75000, '2019-02-20', MOMO);
    $over = $credits->createFromOverpayment($fee->fresh(), 15000);
    check('75,000 paid on a fee of 60,000: 15,000 too much', $of('2019-02-28', $fee)->overpaid === 1500000 && $collected('2019-02') === 175000.0, [$of('2019-02-28', $fee), $collected('2019-02')]);
    $giveBack($over, '2019-03-05', 'mobile_money');
    check('given back in March: the fee is paid, and not overpaid', [$of('2019-03-31', $fee)->owed, $of('2019-03-31', $fee)->overpaid] === [0, 0], $of('2019-03-31', $fee));
    check('and 160,000 is collected', $collected('2019-03') === 160000.0, $collected('2019-03'));
    check('fees and ledger still agree', $apart('2019-03-31') === 0, $apart('2019-03-31'));

    // Part of the money held was used before the rest was given back.
    $enrolment = $s->student();
    $first = $charge($enrolment, 50000, '2019-03-01');
    $take($first, 50000, '2019-03-08', CASH);
    $ahead = $credits->createPrepayment($first->fresh(), 30000, ['pay_date' => '2019-03-08', 'payment_method' => CASH]);
    $second = $charge($enrolment, 20000, '2019-03-20');
    $on('2019-03-20');
    $credits->applyToFee($ahead->fresh(), $second->fresh(), 20000);
    $giveBack($ahead, '2019-04-02');
    check('20,000 of 30,000 used, the other 10,000 given back: 230,000 collected', [$collected('2019-03'), $collected('2019-04')] === [240000.0, 230000.0], [$collected('2019-03'), $collected('2019-04')]);
    check('the share in cash is of what came in, 220,000 of 295,000', $report('2019-04')['operational']['cash_share'] === '0.7458', $report('2019-04')['operational']['cash_share'] ?? null);
    check('fees and ledger agree at the end', $apart('2019-04-30') === 0, $apart('2019-04-30'));
});
