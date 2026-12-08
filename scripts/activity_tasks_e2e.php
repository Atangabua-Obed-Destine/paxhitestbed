<?php
/**
 * End to end: the activity bubble's quick tasks.
 *
 *   A. The screens still save as before, now through the shared services
 *      (FeePaymentDesk, PaymentReceiptDecision, StudentReceiptSubmission).
 *   B. The tiles: who gets which task.
 *   C. "Receive a student payment": find the student, their fees, the spread
 *      shown as typed, the check that must be ticked, the save through the Pay
 *      screen's own code, refused when the figures moved underneath.
 *   D. "Check payment receipts": the queue, one receipt in full (a reused
 *      reference flagged), approve only once ticked and into an account,
 *      refuse only with a reason.
 *   E. Students, "Send a payment receipt": their fees, the photo, the tick,
 *      the pending receipt; refused over the balance, twice, or on another
 *      student's fee.
 *
 * Rolled back unless E2E_COMMIT=1. Files written under public/uploads are removed.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Fee;
use App\Models\PaymentAccount;
use App\Models\PaymentReceipt;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$log = [];
function step(string $section, string $label, $ok, string $detail = ''): void
{
    global $log;
    $ok = (bool) $ok;
    $log[] = compact('section', 'label', 'ok', 'detail');
    echo ($ok ? '  ok    ' : '  FAIL  ') . "[$section] $label" . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
$send = function (string $method, string $uri, array $params = [], bool $json = false, array $files = []) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params, [], $files);
    if ($json) {
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$json = fn ($res) => json_decode((string) $res->getContent(), true) ?: [];
$as = function (string $guard, $who) {
    foreach (['web', 'student', 'applicant'] as $g) {
        Auth::guard($g)->logout();
    }
    if ($who) {
        Auth::guard($guard)->login($who);
    }
};
$png = function () {
    $tmp = tempnam(sys_get_temp_dir(), 'rcpt') . '.png';
    $im = imagecreatetruecolor(40, 30);
    imagefill($im, 0, 0, imagecolorallocate($im, 240, 240, 240));
    imagepng($im, $tmp);

    return new UploadedFile($tmp, 'receipt.png', 'image/png', null, true);
};
$written = [];

DB::beginTransaction();
try {
    $admin = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
    $lecturer = App\User::whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->where('status', 1)
        ->get()->first(fn ($u) => !$u->can('fees-student-action') && !$u->can('payment-receipt-verify'));
    $student = Student::findOrFail(30);
    $student->forceFill(['login' => 1, 'must_change_password' => 0])->save();
    $enroll = $student->currentEnroll;
    // the send limits count in the cache, which a rollback does not undo: a rerun within the minute starts clean
    foreach ([$admin->id, $student->id] as $who) {
        Illuminate\Support\Facades\RateLimiter::clear(sha1((string) $who));
    }
    $other = Student::where('id', '!=', $student->id)->whereHas('currentEnroll')->firstOrFail();

    // A clean slate: the student owes exactly what is made here.
    DB::table('fees')->whereIn('student_enroll_id', DB::table('student_enrolls')->where('student_id', $student->id)->pluck('id'))
        ->whereIn('status', ['0', '2'])->update(['status' => '3']);
    $account = PaymentAccount::create(['title' => 'E2E Bursary MoMo', 'account_number' => 'E2E-1', 'account_type_id' => DB::table('payment_account_types')->where('slug', 'mobile-money')->value('id') ?? DB::table('payment_account_types')->value('id'), 'opening_balance' => 0, 'current_balance' => 0, 'status' => 1]);
    $mk = function ($category, $amount, $due) use ($enroll) {
        return DB::table('fees')->insertGetId(['student_enroll_id' => $enroll->id, 'category_id' => $category, 'fee_amount' => $amount, 'fine_amount' => 0,
            'discount_amount' => 0, 'paid_amount' => 0, 'assign_date' => today()->subMonth(), 'due_date' => $due, 'status' => '0', 'created_at' => now(), 'updated_at' => now()]);
    };
    $first = $mk(5, 150000, today()->subDays(5));
    $second = $mk(7, 100000, today()->addMonths(2));

    echo "\nA. The screens, through the shared services\n";
    $as('web', $admin);
    $r = $send('POST', '/admin/fees-student-pay', ['fee_id' => $first, 'paid_amount' => 200000, 'pay_date' => today()->format('Y-m-d'), 'payment_method' => 2, 'allow_overpayment' => '1']);
    $f1 = Fee::find($first); $f2 = Fee::find($second);
    step('A', 'Pay screen: 200 000 settles the first instalment and carries 50 000 to the second', (float) $f1->paid_amount == 150000 && (float) $f2->paid_amount == 50000 && $f1->status == '1' && $f2->status == '2', 'HTTP ' . $r->getStatusCode());
    step('A', 'Pay screen: two receipts, tied by one payment group', PaymentReceipt::whereIn('fee_id', [$first, $second])->whereNotNull('payment_group')->distinct()->count('payment_group') === 1);
    step('A', 'Pay screen: still goes straight to the receipt', str_contains((string) $r->headers->get('Location'), 'fees-student-print'));
    $r = $send('POST', '/admin/fees-student-pay', ['fee_id' => $second, 'paid_amount' => 80000, 'pay_date' => today()->format('Y-m-d'), 'payment_method' => 2, 'allow_overpayment' => '1']);
    step('A', 'Pay screen: money beyond every instalment is refused without the credit tick', (float) Fee::find($second)->paid_amount == 50000);
    // reset for the rest
    DB::table('payment_receipts')->whereIn('fee_id', [$first, $second])->delete();
    DB::table('fees')->whereIn('id', [$first, $second])->update(['paid_amount' => 0, 'status' => '0', 'pay_date' => null]);

    $pc = $json($send('GET', route('admin.platform-fee.pending-count', [], false), [], true));
    step('A', "the sidebar's platform-fee count answers {count} (the badge read a bare number before)", array_key_exists('count', $pc) && is_int($pc['count']), json_encode($pc));

    echo "\nB. The tiles\n";
    $page = (string) $send('GET', '/admin')->getContent();
    step('B', 'the bursar\'s bubble offers both staff tasks', str_contains($page, 'data-pax-task="payment"') && str_contains($page, 'data-pax-task="receipts"') && str_contains($page, 'activity-tasks.js'));
    $as('web', $lecturer);
    $lpage = (string) $send('GET', '/admin')->getContent();
    step('B', 'a lecturer is offered neither', !str_contains($lpage, 'data-pax-task="payment"') && !str_contains($lpage, 'data-pax-task="receipts"'), optional($lecturer)->email);
    step('B', "a lecturer's call to a task is refused", $send('GET', '/admin/activity/task/payment/students', [], true)->getStatusCode() === 403
        && $send('GET', '/admin/activity/task/receipts', [], true)->getStatusCode() === 403);
    $as('student', $student);
    $spage = (string) $send('GET', '/student/mailbox')->getContent();
    step('B', 'a student with a fee to pay is offered "Send a payment receipt"', str_contains($spage, 'data-pax-task="receipt"') && !str_contains($spage, 'data-pax-task="payment"'));

    echo "\nC. Receive a student payment\n";
    $as('web', $admin);
    $list = $json($send('GET', '/admin/activity/task/payment/students', [], true));
    step('C', 'with no search: the students who owe the most, and the choices', count($list['students'] ?? []) > 0 && !empty($list['methods']) && isset($list['today']));
    $found = $json($send('GET', '/admin/activity/task/payment/students?q=' . urlencode($student->first_name . ' ' . $student->last_name), [], true));
    $hit = collect($found['students'] ?? [])->firstWhere('id', $student->id);
    step('C', 'found by name, owing 250 000', $hit && abs($hit['owed'] - 250000) < 0.01, json_encode($hit));
    if ($enroll->matricule) {
        $byMat = $json($send('GET', '/admin/activity/task/payment/students?q=' . urlencode($enroll->matricule), [], true));
        step('C', 'found by matricule', (bool) collect($byMat['students'] ?? [])->firstWhere('id', $student->id), $enroll->matricule);
    }
    $sd = $json($send('GET', '/admin/activity/task/payment/student/' . $student->id, [], true));
    step('C', 'their fees, the first instalment suggested', count($sd['fees'] ?? []) === 2 && ($sd['suggest'] ?? null) === $first && abs($sd['owed'] - 250000) < 0.01);
    $sp = $json($send('GET', "/admin/activity/task/payment/spread?fee_id=$first&amount=200000", [], true));
    step('C', 'the spread as typed: 150 000 then 50 000', count($sp['legs'] ?? []) === 2 && $sp['legs'][0]['applied'] == 150000 && $sp['legs'][1]['applied'] == 50000 && $sp['leftover'] == 0);
    $base = ['fee_id' => $first, 'paid_amount' => 200000, 'pay_date' => today()->format('Y-m-d'), 'payment_method' => 6,
        'payment_account_id' => $account->id, 'note' => 'E2E bubble', 'legs' => array_map(fn ($l) => ['fee_id' => $l['fee_id'], 'applied' => $l['applied']], $sp['legs'])];
    $noTick = $send('POST', '/admin/activity/task/payment', $base, true);
    step('C', 'not saved without the tick', $noTick->getStatusCode() === 422 && (float) Fee::find($first)->paid_amount == 0, $json($noTick)['message'] ?? '');
    $stale = $send('POST', '/admin/activity/task/payment', array_merge($base, ['checked' => 1, 'legs' => [['fee_id' => $first, 'applied' => 200000]]]), true);
    step('C', 'not saved when what was shown is not what would be saved', $stale->getStatusCode() === 422 && ($json($stale)['changed'] ?? false) && (float) Fee::find($first)->paid_amount == 0);
    $ok = $send('POST', '/admin/activity/task/payment', array_merge($base, ['checked' => 1]), true);
    $okd = $json($ok);
    $f1 = Fee::find($first); $f2 = Fee::find($second);
    step('C', 'saved: the first instalment paid, 50 000 on the second', $ok->getStatusCode() === 200 && $f1->status == '1' && (float) $f2->paid_amount == 50000, $okd['message'] ?? json_encode($okd));
    step('C', 'with the system\'s receipts, the method and the note', PaymentReceipt::whereIn('fee_id', [$first, $second])->where('verification_status', 'approved')->count() === 2 && $f1->payment_method == 6 && $f1->note === 'E2E bubble');
    step('C', 'the money is in the account chosen', abs((float) $account->fresh()->current_balance - 200000) < 0.01);
    step('C', 'and the answer points to the receipt and says what is left', str_contains($okd['receipt_url'] ?? '', 'fees-student-print') && abs(($okd['owed_now'] ?? -1) - 50000) < 0.01);
    $over = $json($send('GET', "/admin/activity/task/payment/spread?fee_id=$second&amount=80000", [], true));
    step('C', 'more than everything owed: the rest is shown as credit', abs(($over['leftover'] ?? 0) - 30000) < 0.01);
    $noCredit = $send('POST', '/admin/activity/task/payment', ['fee_id' => $second, 'paid_amount' => 80000, 'pay_date' => today()->format('Y-m-d'), 'payment_method' => 2,
        'legs' => array_map(fn ($l) => ['fee_id' => $l['fee_id'], 'applied' => $l['applied']], $over['legs']), 'checked' => 1], true);
    step('C', 'and is refused unless the credit is ticked too', $noCredit->getStatusCode() === 422 && (float) Fee::find($second)->paid_amount == 50000, $json($noCredit)['message'] ?? '');
    $resit = $mk(6, 20000, today()->addDays(3));
    // a resit fee is told by its request (resit_requests.fee_id); one borrowed, rolled back
    $resitReq = DB::table('resit_requests')->whereNotIn('workflow_state', ['rejected', 'cancelled', 'declined'])->first();
    if ($resitReq) {
        DB::table('resit_requests')->where('id', $resitReq->id)->update(['fee_id' => $resit]);
        $rs = $json($send('GET', "/admin/activity/task/payment/spread?fee_id=$resit&amount=5000", [], true));
        step('C', 'a resit fee in part is refused before the check', !empty($rs['refusal']), $rs['refusal'] ?? '');
    }

    echo "\nD. Check payment receipts\n";
    $as('student', $student);
    $up = $png();
    $r = $send('POST', '/student/manual-payment/store', ['fee_id' => $second, 'amount' => 50000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'),
        'payment_reference' => 'MP-E2E-777', 'student_note' => 'Paid at the MTN agent'], false, ['receipt_file' => $up]);
    $receipt = PaymentReceipt::where('fee_id', $second)->where('verification_status', 'pending')->latest('id')->first();
    step('D', 'the upload screen still takes a receipt (now through the shared service)', $receipt && str_contains((string) $r->headers->get('Location'), 'manual-payment/' . $receipt->id), 'HTTP ' . $r->getStatusCode());
    if ($receipt) {
        $written[] = public_path('uploads/payment-receipts/' . $receipt->receipt_file);
    }
    // the same reference on another student's receipt
    $twinFee = Fee::whereHas('studentEnroll', fn ($q) => $q->where('student_id', $other->id))->first();
    if ($twinFee) {
        PaymentReceipt::create(['fee_id' => $twinFee->id, 'student_id' => $other->id, 'payment_reference' => 'MP-E2E-777', 'payment_date' => today(), 'amount' => 1000,
            'payment_method' => 6, 'verification_status' => 'approved']);
    }
    $as('web', $admin);
    $q = $json($send('GET', '/admin/activity/task/receipts', [], true));
    $inQueue = collect($q['queue'] ?? [])->first(fn ($x) => $x['type'] === 'fee' && $x['id'] === $receipt->id);
    step('D', 'the receipt is in the queue, with the accounts to choose from', $inQueue && collect($q['accounts'] ?? [])->firstWhere('id', $account->id));
    $d = $json($send('GET', '/admin/activity/task/receipts/fee/' . $receipt->id, [], true));
    step('D', 'one receipt in full: who, amount, reference, the note, the file', ($d['who'] ?? '') === trim($student->first_name . ' ' . $student->last_name) && $d['amount'] == 50000
        && $d['reference'] === 'MP-E2E-777' && $d['note'] === 'Paid at the MTN agent' && !empty($d['file']['url']) && !$d['file']['missing']);
    step('D', 'what approving does: owes 50 000, then 0', ($d['lines'][0]['owed'] ?? null) == 50000 && ($d['lines'][0]['after'] ?? null) == 0);
    step('D', 'a reference already used is flagged', $twinFee ? collect($d['warnings'] ?? [])->contains(fn ($w) => str_contains($w, 'MP-E2E-777')) : true);
    $before = (float) $account->fresh()->current_balance;
    $noTick = $send('POST', '/admin/activity/task/receipts/fee/' . $receipt->id . '/approve', ['payment_account_id' => $account->id], true);
    step('D', 'not approved without the tick', $noTick->getStatusCode() === 422 && $receipt->fresh()->verification_status === 'pending');
    $ap = $send('POST', '/admin/activity/task/receipts/fee/' . $receipt->id . '/approve', ['payment_account_id' => $account->id, 'checked' => 1, 'verification_note' => 'MoMo seen'], true);
    step('D', 'approved: receipt approved, fee paid, money in the account', $ap->getStatusCode() === 200 && $receipt->fresh()->verification_status === 'approved'
        && Fee::find($second)->status == '1' && abs((float) $account->fresh()->current_balance - $before - 50000) < 0.01, $json($ap)['message'] ?? '');
    $again = $send('POST', '/admin/activity/task/receipts/fee/' . $receipt->id . '/approve', ['payment_account_id' => $account->id, 'checked' => 1], true);
    step('D', 'a receipt is never approved twice', $again->getStatusCode() === 422 && abs((float) $account->fresh()->current_balance - $before - 50000) < 0.01);

    // refuse
    $as('student', $student);
    $up2 = $png();
    $send('POST', '/student/manual-payment/store', ['fee_id' => $resit, 'amount' => 20000, 'payment_method' => 5, 'payment_date' => today()->format('Y-m-d')], false, ['receipt_file' => $up2]);
    $r2 = PaymentReceipt::where('fee_id', $resit)->where('verification_status', 'pending')->first();
    if ($r2) {
        $written[] = public_path('uploads/payment-receipts/' . $r2->receipt_file);
    }
    $as('web', $admin);
    if ($r2) {
        $noWhy = $send('POST', '/admin/activity/task/receipts/fee/' . $r2->id . '/reject', [], true);
        step('D', 'not refused without a reason', $noWhy->getStatusCode() === 422 && $r2->fresh()->verification_status === 'pending');
        $rj = $send('POST', '/admin/activity/task/receipts/fee/' . $r2->id . '/reject', ['verification_note' => 'The receipt cannot be read.'], true);
        step('D', 'refused with the reason the student will see', $rj->getStatusCode() === 200 && $r2->fresh()->verification_status === 'rejected' && $r2->fresh()->verification_note === 'The receipt cannot be read.');
    } else {
        step('D', 'a second receipt to refuse', false, 'the resit receipt was not taken');
    }
    // the Verify screen, through the same service
    $as('student', $student);
    $up3 = $png();
    $send('POST', '/student/manual-payment/store', ['fee_id' => $resit, 'amount' => 20000, 'payment_method' => 5, 'payment_date' => today()->format('Y-m-d')], false, ['receipt_file' => $up3]);
    $r3 = PaymentReceipt::where('fee_id', $resit)->where('verification_status', 'pending')->first();
    if ($r3) {
        $written[] = public_path('uploads/payment-receipts/' . $r3->receipt_file);
    }
    $as('web', $admin);
    $vs = $send('POST', '/admin/payment-verification/fee/' . $r3->id . '/reject', ['verification_note' => 'Screen refusal']);
    step('A', 'Verify screen: refusing still works and returns to its list', $r3->fresh()->verification_status === 'rejected' && str_contains((string) $vs->headers->get('Location'), 'payment-verification'));
    $items = collect($json($send('GET', '/admin/activity?fresh=1', [], true))['items'] ?? []);
    $rec = $items->firstWhere('key', 'receipts');
    step('D', 'the "payments to verify" line opens the task in the bubble', !$rec || ($rec['task'] ?? null) === 'receipts', $rec ? 'present' : 'no receipts waiting');

    echo "\nE. Students: send a payment receipt\n";
    DB::table('fees')->where('id', $second)->update(['paid_amount' => 50000, 'status' => '2']); // owes 50 000 again
    $as('student', $student);
    $setup = $json($send('GET', '/student/manual-payment/assist', [], true));
    $row = collect($setup['fees'] ?? [])->firstWhere('id', $second);
    step('E', 'their fees with what is still to pay, and the methods', $row && abs($row['balance'] - 50000) < 0.01 && !$row['blocked'] && count($setup['methods'] ?? []) === 5, json_encode($row));
    $noFile = $send('POST', '/student/manual-payment/assist', ['fee_id' => $second, 'amount' => 50000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'), 'checked' => 1], true);
    step('E', 'not sent without the receipt', $noFile->getStatusCode() === 422 && str_contains($json($noFile)['message'] ?? '', 'receipt'), $json($noFile)['message'] ?? '');
    $noTick = $send('POST', '/student/manual-payment/assist', ['fee_id' => $second, 'amount' => 50000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d')], true, ['receipt_file' => $png()]);
    step('E', 'not sent without the tick', $noTick->getStatusCode() === 422);
    $tooMuch = $send('POST', '/student/manual-payment/assist', ['fee_id' => $second, 'amount' => 60000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'), 'checked' => 1], true, ['receipt_file' => $png()]);
    step('E', 'not more than the fee still needs', $tooMuch->getStatusCode() === 422 && !PaymentReceipt::where('fee_id', $second)->where('verification_status', 'pending')->exists(), $json($tooMuch)['message'] ?? '');
    $sent = $send('POST', '/student/manual-payment/assist', ['fee_id' => $second, 'amount' => 50000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'),
        'payment_reference' => 'MP-E2E-888', 'checked' => 1], true, ['receipt_file' => $png()]);
    $p = PaymentReceipt::where('fee_id', $second)->where('verification_status', 'pending')->first();
    if ($p) {
        $written[] = public_path('uploads/payment-receipts/' . $p->receipt_file);
    }
    step('E', 'sent: a receipt waiting for the bursary, with its file', $sent->getStatusCode() === 200 && $p && $p->payment_reference === 'MP-E2E-888' && is_file(public_path('uploads/payment-receipts/' . $p->receipt_file)), $json($sent)['message'] ?? '');
    $twice = $send('POST', '/student/manual-payment/assist', ['fee_id' => $second, 'amount' => 50000, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'), 'checked' => 1], true, ['receipt_file' => $png()]);
    step('E', 'not twice for the same fee', $twice->getStatusCode() === 422 && PaymentReceipt::where('fee_id', $second)->where('verification_status', 'pending')->count() === 1);
    $setup2 = $json($send('GET', '/student/manual-payment/assist', [], true));
    step('E', 'and the fee now says it is waiting for the bursary', !empty(collect($setup2['fees'] ?? [])->firstWhere('id', $second)['pending'] ?? null));
    $otherFee = Fee::find(DB::table('fees')->insertGetId(['student_enroll_id' => $other->currentEnroll->id, 'category_id' => 5, 'fee_amount' => 1000, 'fine_amount' => 0,
        'discount_amount' => 0, 'paid_amount' => 0, 'assign_date' => today(), 'due_date' => today(), 'status' => '0', 'created_at' => now(), 'updated_at' => now()]));
    if ($otherFee) {
        Illuminate\Support\Facades\RateLimiter::clear(sha1((string) $student->id));   // this test sends more than a student would in a minute
        $theirs = $send('POST', '/student/manual-payment/assist', ['fee_id' => $otherFee->id, 'amount' => 1, 'payment_method' => 6, 'payment_date' => today()->format('Y-m-d'), 'checked' => 1], true, ['receipt_file' => $png()]);
        step('E', "never on another student's fee", $theirs->getStatusCode() === 422 && !PaymentReceipt::where('fee_id', $otherFee->id)->where('student_id', $student->id)->exists(), 'HTTP ' . $theirs->getStatusCode() . ' ' . ($json($theirs)['message'] ?? ''));
    }
    $as('web', null);
    $out = $send('GET', '/student/manual-payment/assist', [], true);
    step('E', 'nobody signed in: nothing', in_array($out->getStatusCode(), [302, 401], true), 'HTTP ' . $out->getStatusCode());
} finally {
    if (getenv('E2E_COMMIT') === '1') {
        DB::commit();
    } else {
        DB::rollBack();
        foreach (array_filter($written) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}

$failed = array_filter($log, fn ($l) => !$l['ok']);
echo "\n" . (count($log) - count($failed)) . ' of ' . count($log) . " checks passed\n";
exit($failed ? 1 : 0);
