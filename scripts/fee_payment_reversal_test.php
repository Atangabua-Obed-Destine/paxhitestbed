<?php

/**
 * Taking a payment back from the fees list ("Reverse a payment", formerly "Unpay").
 *
 * What is chosen comes off everywhere at once: fee, receipt, cash box, statement and ledger. Real
 * payments are taken and reversed through the screens' own requests, then everything is rolled back.
 * Run on a testbed: php scripts/fee_payment_reversal_test.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$kernel->bootstrap();

use App\Models\Fee;
use App\Models\FeesCategory;
use App\Models\PaymentAccount;
use App\Models\PaymentReceipt;
use App\Models\StudentEnroll;
use App\Services\FeePaymentRecorder;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

config(['session.driver' => 'array', 'mail.default' => 'array']);
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$host = parse_url((string) config('app.url'));
$base = ($host['scheme'] ?? 'http') . '://' . (getenv('H') ?: ($host['host'] ?? 'localhost'));

$ok = 0; $bad = 0;
$check = function (string $what, bool $pass, string $why = '') use (&$ok, &$bad) { $pass ? $ok++ : $bad++; echo $pass ? '  ok   ' : '  FAIL ', $what, $pass || $why === '' ? '' : "\n         " . $why, "\n"; };
$boss = User::where('is_admin', 1)->where('status', 1)->firstOrFail();
$send = function (string $method, string $url, array $data = []) use ($kernel, $base, $boss) {
    auth()->guard('web')->setUser(User::find($boss->id));
    app('session')->forget('errors');

    return $kernel->handle(Request::create($base . parse_url($url, PHP_URL_PATH), $method, $data));
};
$cash = fn () => round((float) DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('chart_of_accounts as c', 'c.id', '=', 'l.account_id')
    ->whereNull('e.deleted_at')->where('e.is_posted', 1)->where('c.class_number', 5)->selectRaw('sum(l.debit)-sum(l.credit) n')->value('n'), 2);
$balanced = fn () => abs((float) DB::table('journal_entry_lines')->selectRaw('sum(debit)-sum(credit) n')->value('n')) < 0.01;

DB::beginTransaction();
try {
    auth()->guard('web')->setUser($boss);
    $like = StudentEnroll::whereHas('student')->latest('id')->first();
    $category = FeesCategory::where('title', 'like', '%instal%')->first() ?: FeesCategory::firstOrFail();
    $box = PaymentAccount::where('status', 1)->first() ?: PaymentAccount::create(['title' => 'Test cash box', 'account_number' => 'TEST-1', 'account_type_id' => DB::table('payment_account_types')->value('id'),
        'opening_balance' => 0, 'current_balance' => 0, 'status' => 1, 'created_by' => $boss->id]);
    $new = fn (float $amount) => Fee::create(['student_enroll_id' => $like->id, 'category_id' => $category->id, 'fee_amount' => $amount, 'fine_amount' => 0, 'discount_amount' => 0,
        'paid_amount' => 0, 'assign_date' => now()->toDateString(), 'due_date' => now()->addMonth()->toDateString(), 'status' => 0, 'created_by' => $boss->id]);
    $pay = fn (Fee $fee, float $amount) => app(FeePaymentRecorder::class)->record($fee->fresh(), $amount, ['pay_date' => now()->toDateString(), 'payment_method' => 2, 'payment_account_id' => $box->id, 'user_id' => $boss->id])['receipt'];
    $url = fn (Fee $fee) => route('admin.fees-student.unpay', $fee->id);
    $undo = fn (Fee $fee, array $keys, array $more = []) => $send('POST', $url($fee), $more + ['payments' => $keys, 'reason' => 'recorded on the wrong student', 'reviewed' => 1]);
    $inBox = fn () => (float) DB::table('payment_accounts')->where('id', $box->id)->value('current_balance');

    echo "One of two payments\n";
    $fee = $new(100000);
    $cash0 = $cash(); $box0 = $inBox();
    $first = $pay($fee, 60000);
    $wrong = $pay($fee, 40000);
    $check('paid in full, in the box and in the ledger', (int) $fee->fresh()->status === 1 && $inBox() - $box0 == 100000 && abs($cash() - $cash0 - 100000) < 0.01, 'ledger +' . ($cash() - $cash0));

    $form = (string) $send('GET', route('admin.fees-student.unpay-form', $fee->id))->getContent();
    $check('the window lists both payments and asks which', substr_count($form, 'name="payments[]"') === 2 && str_contains($form, 'Which payment was wrong?') && !preg_match('/type="checkbox"[^>]*\schecked/', $form));

    $send('POST', $url($fee), ['payments' => [$wrong->id], 'reason' => 'recorded on the wrong student']);
    $check('without the review nothing happens', (float) $fee->fresh()->paid_amount == 100000);
    $undo($fee, [$wrong->id], ['reason' => '']);
    $check('without a reason nothing happens', (float) $fee->fresh()->paid_amount == 100000 && app('session')->get('errors') !== null);
    $undo($fee, []);
    $check('without a payment ticked nothing happens', (float) $fee->fresh()->paid_amount == 100000);

    $html = (string) $send('POST', route('admin.review.dry-run'), ['_review_target' => $url($fee), '_review_method' => 'POST', 'payments' => [$wrong->id], 'reason' => 'recorded on the wrong student'])->getContent();
    $check('the review shows the ledger entry and saves nothing', str_contains($html, 'data-ok="1"') && str_contains($html, '40,000') && (float) $fee->fresh()->paid_amount == 100000 && $wrong->fresh()->verification_status === 'approved',
        trim(preg_replace('/\s+/', ' ', strip_tags($html))));

    $undo($fee, [$wrong->id]);
    $now = $fee->fresh();
    $check('only that one comes off: 60,000 paid, partly paid', (float) $now->paid_amount == 60000 && (int) $now->status === 2, "$now->paid_amount status $now->status");
    $check('its receipt is kept, marked reversed, with the reason', $wrong->fresh()->verification_status === 'reversed' && str_contains((string) $wrong->fresh()->verification_note, 'wrong student'));
    $check('the other receipt stands', $first->fresh()->verification_status === 'approved');
    $check('the box and the ledger are 40,000 lower', $inBox() - $box0 == 60000 && abs($cash() - $cash0 - 60000) < 0.01, 'box ' . ($inBox() - $box0) . ' ledger ' . ($cash() - $cash0));

    $undo($fee, [$wrong->id]);
    $check('a second click does nothing', (float) $fee->fresh()->paid_amount == 60000 && $inBox() - $box0 == 60000);
    $undo($fee, [$first->id, $wrong->id]);
    $check('one good and one stale choice: nothing at all is reversed', (float) $fee->fresh()->paid_amount == 60000 && $first->fresh()->verification_status === 'approved');

    $undo($fee, [$first->id]);
    $now = $fee->fresh();
    $check('the last one leaves it really unpaid', (float) $now->paid_amount == 0 && (int) $now->status === 0 && $now->pay_date === null && abs($cash() - $cash0) < 0.01 && $inBox() == $box0);
    $pay($fee, 100000);
    $check('paid again, it holds 100,000 and not more', (float) $fee->fresh()->paid_amount == 100000 && (int) $fee->fresh()->status === 1);

    echo "Money recorded before receipts were kept\n";
    $old = $new(150000);
    $pay($old, 50000);
    $old->fresh()->update(['paid_amount' => 150000, 'status' => 1]);
    $check('the window offers it by itself', str_contains((string) $send('GET', route('admin.fees-student.unpay-form', $old->id))->getContent(), 'Recorded without a receipt'));
    $boxOld = $inBox();
    $undo($old, ['none']);
    $now = $old->fresh();
    $check('it comes off, the receipted 50,000 stays', (float) $now->paid_amount == 50000 && (int) $now->status === 2, "$now->paid_amount status $now->status");
    $check('it leaves a reversed receipt behind', PaymentReceipt::where('fee_id', $old->id)->where('verification_status', 'reversed')->sum('amount') == 100000);
    $check('the box is not charged for money it never had', $inBox() == $boxOld, ($inBox() - $boxOld) . '');

    echo "What is not a payment here\n";
    $credited = $new(30000);
    $source = DB::table('student_credits')->first();
    if ($source) {
        $credited->update(['paid_amount' => 30000, 'status' => 1, 'pay_date' => now()->toDateString()]);
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('credit_applications'));
        DB::table('credit_applications')->insert(array_intersect_key(['student_credit_id' => $source->id, 'fee_id' => $credited->id, 'amount_applied' => 30000, 'applied_at' => now(), 'application_date' => now(),
            'created_by' => $boss->id, 'created_at' => now(), 'updated_at' => now()], $columns));
        $check('a fee settled with credit says so', str_contains((string) $send('GET', route('admin.fees-student.unpay-form', $credited->id))->getContent(), 'credit from another fee'));
        $undo($credited, ['none']);
        $check('and is left alone', (float) $credited->fresh()->paid_amount == 30000);
    } else { echo "  --   no student credit here to test with\n"; }
    $plan = DB::table('payment_plans')->value('id');
    if ($plan) {
        $planned = $new(10000); $r = $pay($planned, 10000);
        DB::table('fees')->where('id', $planned->id)->update(['payment_plan_id' => $plan]);
        $undo($planned, [$r->id]);
        $check('a fee on a payment plan is sent to the plan', (float) $planned->fresh()->paid_amount == 10000 && $r->fresh()->verification_status === 'approved');
    } else { echo "  --   no payment plan here to test with\n"; }
    $check('the ledger still balances', $balanced());

    echo "The list\n";
    $page = $send('GET', route('admin.fees-student.index'));
    $check('the fees list opens', $page->getStatusCode() === 200 && str_contains((string) $page->getContent(), 'unpayModal'));
} finally {
    DB::rollBack();
}

echo "\n$ok ok, $bad failed\n";
exit($bad ? 1 : 0);
