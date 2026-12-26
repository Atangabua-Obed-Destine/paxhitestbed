<?php
/**
 * The monthly report sent to EdutrustPay: what students owe is counted once and
 * by the bill, as it stood at the end of the month; taxes paid over are no
 * longer owed; staff pay is what it cost; and the share of fees taken in cash is
 * said only when it is known. And when a report already sent goes again.
 *
 * Usage: php scripts/edutrustpay_report_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\FeePositions;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\OwedService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Validator;
use Illuminate\Support\Facades\DB;

school(function (EtpSchool $s) {
    // Built afresh each time: the services keep what they have read.
    $builder = fn () => app()->make(PeriodReportBuilder::class);
    $report = fn (string $month) => Canonical::decode(Canonical::encode($builder()->build($month)));
    $owed = fn (string $month) => array_map('floatval', $report($month)['financial']['receivables']['ageing']);
    $total = fn (string $month) => (float) $report($month)['financial']['receivables']['total'];
    $stillOwed = fn (string $month) => (float) $report($month)['operational']['fees']['owed'];

    echo "\n== What students owe, counted once ==\n";
    $one = $s->student();
    $billed = $s->fee($one, 100000, '2019-01-10', '2019-01-31');
    check('billed to 411 and in the fee table: counted once', $total('2019-01') === 100000.0, $total('2019-01'));
    check('it agrees with "still owed" for the year', $stillOwed('2019-01') === 100000.0, $stillOwed('2019-01'));

    $s->pay($billed, 30000, '2019-02-15', 2);
    check('January keeps what was owed at the end of January', $total('2019-01') === 100000.0, $total('2019-01'));
    check('February has the payment taken off', $total('2019-02') === 70000.0 && $stillOwed('2019-02') === 70000.0, $total('2019-02'));
    check('in March the rest is 59 days late: a payment takes down its bill, not the band of its own date',
        $owed('2019-03') === ['0_30' => 0.0, '31_60' => 70000.0, '61_90' => 0.0, '90_plus' => 0.0], $owed('2019-03'));

    // Before billing was posted: the fee is only in the table.
    $s->row('fees', ['student_enroll_id' => $s->student(), 'category_id' => $s->category, 'fee_amount' => 50000, 'paid_amount' => 0, 'assign_date' => '2018-11-01', 'due_date' => '2018-12-01']);
    check('a fee with no posting is counted too', $total('2019-01') === 150000.0, $total('2019-01'));
    $against = app()->make(OwedService::class)->againstLedger('2019-01-31');
    check('and the difference from the ledger is known', $against['difference'] === -5000000, $against);
    check('and said in words', str_contains(implode(' ', $builder()->remarks('2019-01')), 'The ledger has 50 000 FCFA less than the fees say'), $builder()->remarks('2019-01'));

    // A posting with no fee behind it: a customer who is not a student.
    $s->entry('2019-01-05', ['students' => 20000, 'sales' => -20000]);
    $s->entry('2019-03-05', ['cash' => 5000, 'students' => -5000]);
    check('money another customer owes is added, less what they paid', [$total('2019-01'), $total('2019-03')] === [170000.0, 135000.0], [$total('2019-01'), $total('2019-03')]);

    // Paid too much on one fee; the rest applied to another in March.
    $two = $s->student();
    $first = $s->fee($two, 40000, '2019-02-01');
    $second = $s->fee($two, 60000, '2019-02-01');
    $s->pay($first, 55000, '2019-02-10', 3, 'momo');
    check('one overpaid fee never hides what is owed on another', $total('2019-02') === 70000.0 + 50000.0 + 20000.0 + 60000.0, $total('2019-02'));
    $credit = $s->row('student_credits', ['student_id' => DB::table('student_enrolls')->where('id', $two)->value('student_id'), 'original_amount' => 15000, 'remaining_amount' => 0,
        'source_fee_id' => $first, 'source_type' => 'overpayment', 'created_at' => '2019-02-10 12:00:00']);
    $s->row('credit_applications', ['student_credit_id' => $credit, 'fee_id' => $second, 'amount_applied' => 15000, 'created_at' => '2019-03-12 12:00:00']);
    DB::table('fees')->where('id', $second)->increment('paid_amount', 15000);
    $at = fn (string $day, int $fee) => collect((new FeePositions())->at($day))->firstWhere('id', $fee);
    check('credit applied in March: still 60,000 owed in February, 45,000 in March', [$at('2019-02-28', $second)->owed, $at('2019-03-31', $second)->owed] === [6000000, 4500000]);
    check('and the fee it came from is no longer overpaid', [$at('2019-02-28', $first)->overpaid, $at('2019-03-31', $first)->overpaid] === [1500000, 0]);
    check('no band is below zero in any month', collect(['2018-11', '2018-12', '2019-01', '2019-02', '2019-03', '2019-04', '2019-05'])->every(fn ($m) => min($owed($m)) >= 0));
    DB::table('fees')->where('id', $second)->update(['status' => 3, 'paid_amount' => 0]);
    DB::table('credit_applications')->where('student_credit_id', $credit)->delete();
    check('a cancelled fee is owed by nobody', $at('2019-03-31', $second) === null);

    echo "\n== Staff pay and taxes ==\n";
    check('no salary yet: the part is not sent, rather than sent as nothing', ! in_array('payroll', $report('2019-02')['capabilities'], true) && ! isset($report('2019-02')['financial']['payroll']));
    $s->salary(200000, 12060, 8400, 22000, 20000, '2019-03', '2019-03-28');
    $march = $report('2019-03')['financial']['payroll'];
    check('staff cost is before the loan repayment: 200,000 and the employer\'s 22,000', $march['staff_cost'] === '222000.00', $march);
    check('all of the tax and insurance is still to pay over', $march['statutory_liabilities'] === '42460.00', $march);
    $s->entry('2019-04-15', ['tax' => 12060, 'social' => 10400, 'bank' => -22460], 'tax_remittance', 9100);
    check('in April what was paid over is off', $report('2019-04')['financial']['payroll'] === ['staff_cost' => '0.00', 'statutory_liabilities' => '20000.00'], $report('2019-04')['financial']['payroll']);
    check('and March still says what was owed in March', $report('2019-03')['financial']['payroll']['statutory_liabilities'] === '42460.00');

    echo "\n== The share of fees taken in cash ==\n";
    // By the end of March: 30,000 in cash and 55,000 by mobile money.
    check('30,000 of 85,000 in cash', $report('2019-03')['operational']['cash_share'] === '0.3529', $report('2019-03')['operational']['cash_share'] ?? null);
    check('collected is what came in, 85,000', $report('2019-03')['operational']['collected'] === '85000.00');
    $third = $s->fee($s->student(), 100000, '2019-04-01');
    $s->pay($third, 15000, '2019-04-05', null);
    check('15,000 with no way recorded is left out of the share', $report('2019-04')['operational']['cash_share'] === '0.3529', $report('2019-04')['operational']['cash_share'] ?? null);
    check('and said', str_contains(implode(' ', $builder()->remarks('2019-04')), '15 000 FCFA of the 100 000 FCFA received in fees'), $builder()->remarks('2019-04'));
    $s->pay($third, 60000, '2019-05-05', null);
    $may = $report('2019-05');
    check('too much unknown: the part is not sent', ! in_array('enrolment', $may['capabilities'], true) && ! isset($may['operational']['cash_share']), $may['capabilities']);
    check('and it says why, and what to do', str_contains(implode(' ', $builder()->remarks('2019-05')), 'Record how each fee was paid and they go'), $builder()->remarks('2019-05'));

    foreach (['2018-10', '2019-01', '2019-03', '2019-05', '2019-06'] as $month) {
        $result = app(Validator::class)->validate($report($month));
        check("$month follows the contract", $result['valid'], $result['errors']);
    }

    check('hospital parts are not among what this school does not send', PeriodReportBuilder::notSent() === ['budget', 'bank_recon'], PeriodReportBuilder::notSent());

    echo "\n== When a report already sent goes again ==\n";
    $outbox = app(OutboxService::class);
    $s->console();
    $file = function (string $month) use ($outbox, $builder) {
        $item = $outbox->enqueue($builder()->build($month));
        $outbox->deliver($item);

        return $item->refresh();
    };
    $goes = fn (EdutrustPayOutbox $item) => $builder()->changed($item, $builder()->build($item->period));

    $s->close('2019-04');
    [$old, $closed, $recent] = [$file('2019-01'), $file('2019-04'), $file('2019-05')];
    check('the closed month went as closed, the others as open', [Canonical::decode($old->payload)['status'], Canonical::decode($closed->payload)['status']] === ['provisional', 'final']);
    check('nothing changed: none goes', ! $goes($old) && ! $goes($closed) && ! $goes($recent), [$goes($old), $goes($closed), $goes($recent)]);

    $s->student();
    check('a new student: the recent open month goes, the closed and the old one do not', ! $goes($old) && ! $goes($closed) && $goes($recent), [$goes($old), $goes($closed), $goes($recent)]);
    DB::table('fees')->where('id', $billed)->update(['discount_amount' => 5000]);
    check('a discount given today sends neither of the two again', ! $goes($old) && ! $goes($closed));

    $s->entry('2019-01-20', ['cash' => 1000, 'sales' => -1000]);
    check('an entry dated back into it does', $goes($old));

    $item = $file('2019-02');
    $wrong = Canonical::decode($item->payload);
    $wrong['financial']['receivables']['total'] = '999999.00';
    DB::table('edutrustpay_outbox')->where('id', $item->id)->update(['payload' => Canonical::encode($wrong)]);
    check('a wrong figure of what is owed is not noticed on its own', ! $goes($item->refresh()));
    DB::table('edutrustpay_outbox')->where('id', $item->id)->update(['edition' => null]);
    check('but a report from before what is owed was counted once is compared whole', $goes($item->refresh()));

    echo "\n== A month sent while it was still running ==\n";
    // Sent on 20 June with 5,000 owed since 1 June; the money put in since is none.
    $s->fee($s->student(), 5000, '2019-06-01', '2019-05-25');
    $running = $file('2019-06');
    check('it went as open, and does not go again the same day', Canonical::decode($running->payload)['status'] === 'provisional' && ! $goes($running));
    Carbon::setTestNow(Carbon::parse('2019-06-30 23:30:00', 'UTC')->setTimezone('Africa/Douala'));
    config(['app.timezone' => 'Africa/Douala']);
    check('half past midnight here is still June for the console: it waits', ! $goes($running));
    Carbon::setTestNow('2019-07-02 03:00:00');
    check('once June is over it goes once more, though nothing in it changed', $goes($running));
    $builtNow = $builder()->build('2019-06', 2);
    $whole = $outbox->enqueue($builtNow);
    $outbox->deliver($whole);
    $ages = fn (EdutrustPayOutbox $item) => array_map('floatval', Canonical::decode($item->payload)['financial']['receivables']['ageing']);
    check('with the ages of the debts at the end of June: the 5,000 is 36 days late now, not 26', $ages($whole)['31_60'] - $ages($running)['31_60'] >= 5000.0, [$ages($running), $ages($whole)]);
    check('and only once', ! $goes($whole->refresh()));
    Carbon::setTestNow('2019-08-20 03:00:00');
    check('not in August either', ! $goes($whole));
    $s->close('2019-06');
    check('until something in it does change', $goes($whole));

    echo "\n== Entries taken back after their month was closed ==\n";
    $kept = fn (string $month) => array_diff_key($report($month)['integrity'], ['ledger_hash' => 0, 'audit_events' => 0]);
    $first = $s->entry('2018-12-10', ['cash' => 7000, 'sales' => -7000]);
    $late = $s->entry('2018-12-12', ['cash' => 8000, 'sales' => -8000], more: ['created_at' => '2019-01-15 10:00:00']);
    $s->reverse($s->entry('2018-12-14', ['cash' => 9000, 'sales' => -9000], more: ['created_at' => '2019-01-15 10:00:00']), '2018-12-14');
    check('one taken back within the month is one correction, and no late entry', $kept('2018-12') === ['backdated_entries' => 1, 'reversals' => 1], $kept('2018-12'));
    $s->close('2018-12');
    $december = $file('2018-12');
    $before = $kept('2019-03');
    $s->reverse($first, '2019-03-20');
    $s->reverse($late, '2019-03-21');
    check('the closed month says the same as before', $kept('2018-12') === ['backdated_entries' => 1, 'reversals' => 1], $kept('2018-12'));
    check('and does not go again', ! $goes($december));
    check('the month they were taken back in counts them', $kept('2019-03') === ['backdated_entries' => $before['backdated_entries'], 'reversals' => $before['reversals'] + 2], [$before, $kept('2019-03')]);
    $s->entry('2018-12-31', ['cash' => 1, 'sales' => -1]);
    check('an entry put into it does send it again', $goes($december) && $kept('2018-12')['backdated_entries'] === 1, $kept('2018-12'));
});
