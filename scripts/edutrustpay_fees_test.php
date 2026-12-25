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
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\FeePositions;
use App\Services\EdutrustPay\LedgerSummaryService;
use App\Services\EdutrustPay\OwedService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\FeeLedgerPosting;
use App\Services\FeePaymentRecorder;
use App\Services\FeePaymentReversal;
use App\Services\FeeReport;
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

    // All the fee money the ledger has by a day, in cents: received, less given back.
    $inLedger = fn (string $day) => (int) round(100 * DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
        ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversed_entry_id')->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
        ->where('a.class_number', 5)->where('e.is_posted', 1)->where('e.fiscal_year_id', $s->year)->where('e.entry_date', '<=', $day)
        ->whereIn(DB::raw('COALESCE(o.reference_type, e.reference_type)'), ['fee', 'fee_receipt', 'payment_plan_payment', 'student_credit_receipt', 'student_credit_refund'])
        ->sum(DB::raw('l.debit - l.credit')));

    // Built afresh each time: the services keep what they have read.
    $builder = fn () => app()->make(PeriodReportBuilder::class);
    $report = fn (string $month) => Canonical::decode(Canonical::encode($builder()->build($month)));
    $collected = fn (string $month) => (float) ($report($month)['operational']['collected'] ?? -1);
    $of = fn (string $day, Fee $fee) => collect((new FeePositions())->at($day))->firstWhere('id', $fee->id);
    $kept = fn (string $day) => (new FeePositions())->received($day);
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

    echo "\n== Collected, and the part of it that pays what was billed ==\n";
    $part = fn (string $month) => collect($report($month)['operational'])->only(['expected_fees', 'collected', 'collection_rate'])->all();
    check('March: 230,000 billed and none of it owed, 240,000 received with what is held', $part('2019-03') === ['collected' => '240000.00', 'collection_rate' => '1.0000', 'expected_fees' => '230000.00'], $part('2019-03'));
    $debt = $charge($s->student(), 170000, '2019-04-01');
    $on('2019-04-03');
    $ahead = $credits->createPrepayment($debt->fresh(), 100000, ['pay_date' => '2019-04-03', 'payment_method' => CASH]);
    check('170,000 more billed and unpaid, 100,000 more paid ahead: 230,000 of 400,000 is paid, not 330,000', $part('2019-04') === ['collected' => '330000.00', 'collection_rate' => '0.5750', 'expected_fees' => '400000.00'], $part('2019-04'));
    $april = $report('2019-04');
    check('collected less what is no longer owed is what pays no fee: the 100,000', (float) $april['operational']['collected'] - ((float) $april['operational']['expected_fees'] - (float) $april['financial']['receivables']['total']) === 100000.0, $april['operational']);
    $on('2019-04-04');
    $credits->applyToFee($ahead->fresh(), $debt->fresh(), 70000);
    check('70,000 of it is used: nothing more is received, and more of what was billed is paid', $part('2019-04') === ['collected' => '330000.00', 'collection_rate' => '0.7500', 'expected_fees' => '400000.00'], $part('2019-04'));
    $gift = $credits->createManualCredit((int) DB::table('student_enrolls')->where('id', $debt->student_enroll_id)->value('student_id'), 60000, 'Bursary');
    $credits->applyToFee($gift, $debt->fresh(), 60000);
    check('a credit the school gives is no money received either', $part('2019-04') === ['collected' => '330000.00', 'collection_rate' => '0.9000', 'expected_fees' => '400000.00'], $part('2019-04'));
    check('it is all the fee money in the ledger', (int) round(100 * $collected('2019-04')) === $inLedger('2019-04-30'), [$collected('2019-04'), $inLedger('2019-04-30')]);
    check('in the year\'s position expected less collected is owed less overpaid', ($y = $april['operational']['fees']) && (float) $y['expected'] - (float) $y['collected'] === (float) $y['owed'] - (float) $y['overpaid']);

    // An applicant pays the admission fee in May and is enrolled in June.
    $stub = $s->row('student_enrolls', ['student_id' => null, 'program_id' => $s->programme, 'session_id' => null, 'status' => 0]);
    $admission = $charge($stub, 21000, '2019-05-02');
    $on('2019-05-03');
    DB::table('fees')->where('id', $admission->id)->update(['paid_amount' => 21000, 'pay_date' => '2019-05-03', 'payment_method' => MOMO, 'status' => 1]);
    $s->row('payment_receipts', ['fee_id' => $admission->id, 'payment_date' => '2019-05-03', 'amount' => 21000, 'payment_method' => MOMO, 'verification_status' => 'approved']);
    app(FeeLedgerPosting::class)->resync($admission->fresh());
    check('the fee of an applicant is in the ledger as well', (int) round(100 * $collected('2019-05')) === $inLedger('2019-05-31'), [$collected('2019-05'), $inLedger('2019-05-31')]);
    check('an applicant\'s fee is received and not billed to any student', $part('2019-05') === ['collected' => '351000.00', 'collection_rate' => '0.9000', 'expected_fees' => '400000.00'], $part('2019-05'));
    DB::table('fees')->where('id', $admission->id)->update(['student_enroll_id' => $s->student()]);
    check('once enrolled it is billed too, and what was collected in May does not move', $part('2019-05') === ['collected' => '351000.00', 'collection_rate' => '0.9050', 'expected_fees' => '421000.00'], $part('2019-05'));

    echo "\n== Before anything is billed ==\n";
    check('the part is not sent, rather than sent as nothing', ! in_array('enrolment', ($none = $report('2018-09'))['capabilities'], true) && ! isset($none['operational']['collected'], $none['operational']['expected_fees']), $none['operational'] ?? null);
    check('and it says why', str_contains(implode(' ', $builder()->remarks('2018-09')), 'No fee had been billed by 30 September 2018'), $builder()->remarks('2018-09'));
    check('nor are the fees of the year sent as zeros', ! in_array('fees', $none['capabilities'], true) && ! isset($none['operational']['fees']) && $builder()->errors($builder()->build('2018-09')) === [], $none['operational'] ?? null);
    // Written past the ledger, so that nothing of it is left in the books of the checks below.
    $last = $s->row('fees', ['student_enroll_id' => $s->student((int) DB::table('sessions')->where('title', 'ETP test 2017/2018')->value('id')), 'category_id' => $s->category,
        'fee_amount' => 8000, 'paid_amount' => 0, 'assign_date' => '2018-09-01', 'due_date' => '2018-09-01']);
    check('a new school year with no fee yet, after one that had some: the same', isset($report('2018-09')['operational']['fees']) && ! isset($report('2018-10')['operational']['fees'])
        && str_contains(implode(' ', $builder()->remarks('2018-10')), 'No fee of the school year ETP test 2018/2019 had been billed by 31 October 2018'), $builder()->remarks('2018-10'));
    DB::table('fees')->where('id', $last)->delete();
    $idle = $s->entry('2018-09-10', ['cash' => 1, 'sales' => -1]);
    $unpaid = $charge($s->student(), 9000, '2018-10-01');
    check('billed and nothing received yet: said too', ! in_array('enrolment', $report('2018-10')['capabilities'], true) && str_contains(implode(' ', $builder()->remarks('2018-10')), 'No fee had been received by 31 October 2018'), $builder()->remarks('2018-10'));
    DB::table('journal_entries')->where('id', $idle)->delete();
    $unpaid->delete();

    // Each way of paying on its own line: day, amount, way.
    $daybook = fn (string $month) => Canonical::decode(Canonical::encode(app()->make(DaybookExporter::class)->document($month)));
    $lines = fn (string $month, Fee $fee) => collect($daybook($month)['lines'])->where('source_id', 'fee:' . $fee->id)
        ->map(fn ($l) => [substr($l['date'], 8), (float) $l['amount'], $l['method'] ?? null])->values()->all();
    $balanced = function (string $month) use ($daybook) {
        $book = $daybook($month);

        return abs((float) $book['money_in'] - (float) $book['money_out'] - (float) (new LedgerSummaryService($month))->cash()['movement']->value()) < 0.01;
    };

    echo "\n== One fee paid in two ways ==\n";
    $two = $charge($s->student(), 175000, '2018-10-02');
    $take($two, 100000, '2018-10-05', CASH);
    $take($two, 75000, '2018-10-05', MOMO);
    check('both on one day: 100,000 in cash and 75,000 by mobile money', $lines('2018-10', $two) === [['05', 100000.0, 'cash'], ['05', 75000.0, 'mobile_money']], $lines('2018-10', $two));
    check('money in less money out is the change in cash', $balanced('2018-10'));
    check('and the share in cash is 100,000 of 175,000', $report('2018-10')['operational']['cash_share'] === '0.5714', $report('2018-10')['operational']['cash_share'] ?? null);

    // The bank slip of January was found again in the fee's last payment day, the cash came in March.
    $late = $charge($s->student(), 300000, '2018-11-02');
    $take($late, 150000, '2018-11-30', BANK);
    $take($late, 150000, '2018-12-17', CASH);
    $on('2018-12-18');
    DB::table('fees')->where('id', $late->id)->update(['pay_date' => '2018-11-30', 'payment_method' => BANK]);
    app(FeeLedgerPosting::class)->resync($late->fresh(), null, true);
    check('the ledger holds all of it on 30 November', $lines('2018-12', $late) === [], $lines('2018-12', $late));
    check('the daybook says how each half was paid', $lines('2018-11', $late) === [['30', 150000.0, 'bank'], ['30', 150000.0, 'cash']], $lines('2018-11', $late));
    check('and when the second was received', collect($daybook('2018-11')['lines'])->contains(fn ($l) => str_ends_with($l['description'], 'received 17 Dec 2018')), $daybook('2018-11')['lines']);
    check('what was collected counts each half on its own day', [$of('2018-11-30', $late)->collected, $of('2018-12-31', $late)->collected] === [15000000, 30000000], $of('2018-11-30', $late));
    check('so half is owed at the end of November, and nothing is paid too much', [$of('2018-11-30', $late)->owed, $of('2018-11-30', $late)->overpaid] === [15000000, 0], $of('2018-11-30', $late));

    echo "\n== Money with no receipt behind it ==\n";
    $old = $charge($s->student(), 90000, '2018-12-01');
    DB::table('fees')->where('id', $old->id)->update(['paid_amount' => 40000, 'pay_date' => '2018-12-03', 'payment_method' => CASH, 'status' => 2]);
    app(FeeLedgerPosting::class)->resync($old->fresh());
    check('one payment, no receipt: it was paid as the fee says', $lines('2018-12', $old) === [['03', 40000.0, 'cash']], $lines('2018-12', $old));
    $take($old, 50000, '2018-12-20', BANK);
    check('a later payment by bank does not make the first one a bank payment', $lines('2018-12', $old) === [['20', 50000.0, 'bank'], ['20', 40000.0, null]], $lines('2018-12', $old));
    check('nor in the share taken in cash', (new FeePositions())->waysOfPaying('2018-12-31')['unknown'] === 4000000, (new FeePositions())->waysOfPaying('2018-12-31'));

    echo "\n== A payment corrected in a later month ==\n";
    $s->close('2018-12');
    $slip = $charge($s->student(), 80000, '2019-01-03');
    $take($slip, 50000, '2019-01-08', CASH);
    $bounced = $take($slip, 30000, '2019-01-08', MOMO);
    $january = $lines('2019-01', $slip);
    $before = [$kept('2019-01-31'), $kept('2019-04-30'), $of('2019-04-30', $slip)->owed];
    $s->close('2019-01');
    $on('2019-05-06');
    $said = app(FeePaymentReversal::class)->reverse($slip->fresh(), [(string) $bounced->id], 'Never arrived');
    check('the mobile money of January is taken back in May', $said['ok'], $said);
    check('January still says both ways', $lines('2019-01', $slip) === $january && $january === [['08', 50000.0, 'cash'], ['08', 30000.0, 'mobile_money']], $lines('2019-01', $slip));
    check('May takes both back and puts the cash in again: 30,000 less by mobile money', collect($lines('2019-05', $slip))->groupBy(2)->map->sum(1)->all() === ['cash' => 0.0, 'mobile_money' => -30000.0], $lines('2019-05', $slip));
    check('what was collected keeps it until the day it was taken back, as the ledger does', [$kept('2019-01-31'), $kept('2019-04-30'), $of('2019-04-30', $slip)->owed] === $before, [$before, $kept('2019-01-31'), $kept('2019-04-30'), $of('2019-04-30', $slip)]);
    check('then the 30,000 is owed again', [$of('2019-05-06', $slip)->owed, $kept('2019-05-06')] === [3000000, $kept('2019-05-05') - 3000000], [$of('2019-05-06', $slip), $kept('2019-05-05'), $kept('2019-05-06')]);
    check('and the month agrees with the ledger', $balanced('2019-01') && $balanced('2019-05'));

    $wrong = $charge($s->student(), 25000, '2019-03-04');
    $slipTwo = $take($wrong, 25000, '2019-03-05', CASH);
    $on('2019-05-07');
    app(FeePaymentReversal::class)->reverse($wrong->fresh(), [(string) $slipTwo->id], 'Typed on the wrong student');
    check('taken back while its month is open: it was never there, as in the ledger', [$of('2019-03-31', $wrong)->owed, $of('2019-05-31', $wrong)->owed] === [2500000, 2500000], $of('2019-03-31', $wrong));
    check('and that month agrees with the ledger too', $balanced('2019-03') && $apart('2019-03-31') === 0, $apart('2019-03-31'));

    // An overpaid fee, the excess given back, then the payment itself was cancelled.
    $twice = $charge($s->student(), 60000, '2019-05-02');
    $gone = $take($twice, 75000, '2019-05-03', CASH);
    $giveBack($credits->createFromOverpayment($twice->fresh(), 15000), '2019-05-04');
    $on('2019-05-08');
    $said = app(FeePaymentReversal::class)->reverse($twice->fresh(), [(string) $gone->id], 'Never arrived');
    check('a receipt cannot be cancelled after its excess was given back, so nothing moves', [$said['ok'], $of('2019-05-31', $twice)->owed, $of('2019-05-31', $twice)->collected] === [false, 0, 6000000], [$said, $of('2019-05-31', $twice)]);
    check('and it is as in the ledger', $apart('2019-05-31') === 0, $apart('2019-05-31'));

    echo "\n== A fee type with no account: not in the ledger ==\n";
    $category = $s->row('fees_categories', ['title' => 'Exams (test)', 'slug' => 'etp-test-exams']);
    $exam = $charge($s->student(), 30000, '2019-02-01', ['category_id' => $category]);
    $take($exam, 10000, '2019-02-11', CASH);
    $take($exam, 20000, '2019-03-11', BANK);
    check('February has its 10,000 in cash', $lines('2019-02', $exam) === [['11', 10000.0, 'cash']], $lines('2019-02', $exam));
    check('and March its 20,000 by bank', $lines('2019-03', $exam) === [['11', 20000.0, 'bank']], $lines('2019-03', $exam));
    check('both said to be missing in the ledger', [app()->make(DaybookExporter::class)->difference('2019-02')['count'], app()->make(DaybookExporter::class)->difference('2019-03')['count']] === [1, 1]);

    echo "\n== Owed as on the school's own fees report ==\n";
    // Today's position, of every fee of this school, as the fees report has it.
    $school = function () use ($s): float {
        $fees = Fee::with('studentEnroll')->withCreditMovedOut()->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $s->session)->whereNotNull('student_id'))->get();

        return (float) app(FeeReport::class)->stats($fees)['total_remaining'];
    };
    $sent = fn () => [(float) $report('2019-06')['financial']['receivables']['total'], (float) $report('2019-06')['operational']['fees']['owed']];
    $on('2019-06-03');
    check('after all of the above', $sent() === [$school(), $school()], [$sent(), $school()]);

    // Paid 90,000 on 40,000; the 50,000 too much settled another fee; then the 90,000 never arrived.
    $enrolment = $s->student();
    $empty = $charge($enrolment, 40000, '2019-05-02');
    $take($empty, 90000, '2019-05-06', MOMO);
    $moved = $credits->createFromOverpayment($empty->fresh(), 50000);
    $settled = $charge($enrolment, 50000, '2019-05-07');
    $credits->applyToFee($moved, $settled->fresh(), 50000);
    DB::table('payment_receipts')->where('fee_id', $empty->id)->update(['verification_status' => 'reversed']);
    DB::table('fees')->where('id', $empty->id)->update(['paid_amount' => 0, 'status' => 0, 'pay_date' => null]);
    app(FeeLedgerPosting::class)->resync($empty->fresh());
    $on('2019-06-04');
    check('the credit is still used, so 90,000 is owed on a fee of 40,000', $of('2019-06-04', $empty)->owed === 9000000, $of('2019-06-04', $empty));
    check('and that is what goes, as on the fees report', $sent() === [$school(), $school()], [$sent(), $school()]);
    check('and it is said', str_contains(implode(' ', $builder()->remarks('2019-06')), '50 000 FCFA of credit was used on other fees'), $builder()->remarks('2019-06'));
    // Since April: 60,000 kept of the 75,000 above and the applicant's 21,000, less the 30,000 taken back.
    check('what was collected has no money that never came', $collected('2019-06') === $collected('2019-04') + 60000 + 21000 - 30000, [$collected('2019-04'), $collected('2019-06')]);

    // The same on the only fee of its kind: the contract takes no amount below zero.
    DB::table('fees')->where('id', $empty->id)->update(['category_id' => $s->row('fees_categories', ['title' => 'Uniform (test)', 'slug' => 'etp-test-uniform'])]);
    $row = collect($report('2019-06')['operational']['fees']['rows'])->firstWhere('category', 'Uniform (test)');
    check('nothing collected and 90,000 owed on it, and the report still goes', [$row['collected'], $row['owed']] === ['0.00', '90000.00'] && $sent() === [$school(), $school()], $row);

    echo "\n== A cancelled fee ==\n";
    $cancelled = $charge($s->student(), 70000, '2019-05-10');
    DB::table('fees')->where('id', $cancelled->id)->update(['status' => 3]);
    check('asks for nothing', $of('2019-06-04', $cancelled) === null && $sent() === [$school(), $school()]);
    $half = $charge($s->student(), 70000, '2019-05-10');
    $take($half, 20000, '2019-05-11', CASH);
    DB::table('fees')->where('id', $half->id)->update(['status' => 3]);
    $on('2019-06-04');
    check('and one with money left on it owes nothing either: the 20,000 is paid too much', [$of('2019-06-04', $half)->owed, $of('2019-06-04', $half)->overpaid] === [0, 2000000] && $sent() === [$school(), $school()], [$of('2019-06-04', $half), $sent(), $school()]);
    // How fees were cancelled before: still owed on every page of the school.
    $old = $charge($s->student(), 10000, '2019-05-10');
    DB::table('fees')->where('id', $old->id)->update(['status' => 2]);
    check('one marked part paid with nothing on it is owed, as the school has it', $sent() === [$school(), $school()], [$sent(), $school()]);
});
