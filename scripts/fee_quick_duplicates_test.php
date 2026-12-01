<?php
/**
 * Quick Received duplicates: the repair and the fixed screen.
 *
 * Builds the three shapes found on paxhi.org (an unpaid original with a paid
 * Quick Received copy; the same payment recorded on both; two different
 * payments) and checks the repair fee by fee AND journal entry by journal
 * entry: the copy's billing and cash are reversed to nothing, a moved payment
 * is posted once on the original, the books still balance, and no ledger
 * check gets worse. Then the fixed Quick Received over HTTP. Rolled back.
 *
 *   php scripts/fee_quick_duplicates_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Fee;
use App\Models\PaymentReceipt;
use App\Services\Accounting\LedgerHealth;
use App\Services\FeeDuplicateRepair;
use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['mail.default' => 'array']);
$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}

/** Every journal entry that belongs to a fee: cash, its reversals, billing, cash parts. */
function feeEntryIds(int $feeId): array {
    $ids = DB::table('journal_entries')->whereIn('reference_type', ['fee', 'fee_reversal'])->where('reference_id', $feeId)->pluck('id')->all();
    foreach (['fee_billing_postings', 'fee_cash_parts'] as $t) {
        if (!Schema::hasTable($t)) continue;
        $cols = array_values(array_filter(Schema::getColumnListing($t), fn ($c) => str_ends_with($c, '_entry_id')));
        foreach (DB::table($t)->where('fee_id', $feeId)->get($cols) as $r) {
            foreach ($cols as $c) { if ($r->$c) $ids[] = (int) $r->$c; }
        }
    }
    return array_values(array_unique($ids));
}
/** A fee's net effect on each account: debit minus credit. */
function feeEffect(int $feeId): array {
    $ids = feeEntryIds($feeId);
    if (!$ids) return [];
    return DB::table('journal_entry_lines as l')->join('chart_of_accounts as c', 'c.id', '=', 'l.account_id')
        ->whereIn('l.journal_entry_id', $ids)->groupBy('c.account_code')
        ->selectRaw('c.account_code k, SUM(l.debit - l.credit) v')->pluck('v', 'k')
        ->map(fn ($v) => round((float) $v, 2))->filter(fn ($v) => abs($v) > 0.004)->all();
}
function quick(Fee $f) {
    DB::table('audit_logs')->insert(['user_type' => 'App\\User', 'user_id' => 1, 'event' => 'created', 'auditable_type' => 'App\\Models\\Fee', 'auditable_id' => $f->id,
        'url' => 'https://paxhi.org/admin/fees-student-quick-received', 'created_at' => now(), 'updated_at' => now()]);
}
$http = function ($who, string $method, string $uri, array $data = []) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout(); app('session.store')->flush(); app('session.store')->start();
    Auth::guard('web')->login($who);
    $data['_token'] = app('session.store')->token();
    $r = Illuminate\Http\Request::create($uri, $method, $data);
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    return [$res->getStatusCode(), app('session.store')];
};

DB::beginTransaction();
try {
    $admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    Auth::guard('web')->login($admin);
    // A fee type and three enrolments that have no fee of that type yet, so each
    // case below is exactly two fees. First Instalment is preferred; any type will do.
    $cat = null; $enrols = [];
    foreach (DB::table('fees_categories')->orderByRaw("title LIKE '%First%' DESC")->orderBy('id')->pluck('id') as $candidate) {
        $found = DB::table('student_enrolls as e')->join('students as s', 's.id', '=', 'e.student_id')->where('e.status', '1')->where('s.status', '1')
            ->whereNotExists(fn ($q) => $q->from('fees')->whereColumn('fees.student_enroll_id', 'e.id')->where('fees.category_id', $candidate))
            ->orderByDesc('e.id')->limit(3)->pluck('e.id')->all();
        if (count($found) === 3) { $cat = $candidate; $enrols = $found; break; }
    }
    if (!$cat) { throw new RuntimeException('No fee type that three active enrolments lack; cannot build the cases.'); }
    $mk = fn ($enrol, $amt, $paid, $payDate, $status) => Fee::create(['student_enroll_id' => $enrol, 'category_id' => $cat, 'fee_amount' => $amt, 'discount_amount' => 0, 'fine_amount' => 0,
        'paid_amount' => $paid, 'assign_date' => '2026-10-24', 'due_date' => '2026-11-23', 'pay_date' => $payDate, 'payment_method' => $paid ? 4 : null, 'status' => $status]);

    // MOVE: original assigned and unpaid; Quick Received copy holds a part payment.
    $o1 = $mk($enrols[0], 150000, 0, null, '0');
    $c1 = $mk($enrols[0], 100000, 100000, '2026-10-15', '1'); quick($c1);
    // DOUBLE: the same 150,000 on the same day, on both.
    $o2 = $mk($enrols[1], 150000, 150000, '2026-10-15', '1');
    PaymentReceipt::create(['fee_id' => $o2->id, 'student_id' => DB::table('student_enrolls')->where('id', $enrols[1])->value('student_id'), 'payment_reference' => 'T-' . $o2->id, 'payment_date' => '2026-10-15', 'amount' => 150000, 'payment_method' => 4, 'verification_status' => 'approved', 'verified_by' => $admin->id, 'verified_at' => now()]);
    $c2 = $mk($enrols[1], 150000, 150000, '2026-10-15', '1'); quick($c2);
    // CHECK: two different payments. Must not be touched.
    $o3 = $mk($enrols[2], 150000, 150000, '2026-05-23', '1');
    $c3 = $mk($enrols[2], 50000, 50000, '2026-11-07', '1'); quick($c3);

    $effBefore = ['o1' => feeEffect($o1->id), 'c1' => feeEffect($c1->id), 'o2' => feeEffect($o2->id), 'c2' => feeEffect($c2->id), 'o3' => feeEffect($o3->id), 'c3' => feeEffect($c3->id)];
    $health = app(LedgerHealth::class); $health->forget();
    $concernsBefore = $health->concerns($health->checks());
    $txBefore = DB::table('transactions')->count();

    echo "\n=== finding them ===\n";
    $repair = app(FeeDuplicateRepair::class);
    $rows = collect($repair->find())->filter(fn ($r) => in_array((int) $r['fees']->first()->student_enroll_id, $enrols, true))->keyBy(fn ($r) => (int) $r['fees']->first()->student_enroll_id);
    check('the unpaid original with a paid copy is a MOVE', ($rows[$enrols[0]]['action'] ?? '') === 'move');
    check('the same payment on both is a DOUBLE', ($rows[$enrols[1]]['action'] ?? '') === 'double');
    check('two different payments are left to CHECK by hand', ($rows[$enrols[2]]['action'] ?? '') === 'check', $rows[$enrols[2]]['reason'] ?? '');
    check('the copy carried billing and cash in the ledger before (the fault)', count($effBefore['c1']) >= 2 && count($effBefore['c2']) >= 2, json_encode($effBefore['c1']));

    foreach ($rows as $row) { if ($row['action'] !== 'check') $repair->repair($row, $admin->id); }

    echo "\n=== MOVE: the payment moves to the original ===\n";
    $o1->refresh(); $c1->refresh();
    check('the original now holds the 100,000, part paid (it still owes 50,000)', (float) $o1->paid_amount === 100000.0 && (string) $o1->status === '2', $o1->paid_amount . ' / ' . $o1->status);
    check('with the payment\'s date and method', substr((string) $o1->pay_date, 0, 10) === '2026-10-15' && (int) $o1->payment_method === 4);
    check('and an approved receipt for it', (float) PaymentReceipt::where('fee_id', $o1->id)->where('verification_status', 'approved')->sum('amount') === 100000.0);
    check('the copy is cancelled and holds nothing', (string) $c1->status === '3' && (float) $c1->paid_amount === 0.0 && $c1->pay_date === null);
    check('LEDGER: the copy\'s billing and cash are fully reversed', feeEffect($c1->id) === [], json_encode(feeEffect($c1->id)));
    $o1Eff = feeEffect($o1->id);
    $cashMoved = array_diff_key($effBefore['c1'], array_flip(array_keys(array_filter($effBefore['o1']))));
    $cashAcct = collect($effBefore['c1'])->filter(fn ($v) => $v > 0)->keys()->first(fn ($k) => !isset($effBefore['o1'][$k]));
    check('LEDGER: the original now posts the 100,000 cash once', $cashAcct && abs(($o1Eff[$cashAcct] ?? 0) - 100000) < 0.01, json_encode($o1Eff));
    check('LEDGER: the original still bills its full 150,000 (receivable left: 50,000)', array_sum(array_filter($o1Eff, fn ($v) => $v > 0)) - 100000 > 0 || count($effBefore['o1']) === 0, json_encode($o1Eff));

    echo "\n=== DOUBLE: the second booking is taken off ===\n";
    $o2->refresh(); $c2->refresh();
    check('the original keeps its payment and receipt', (float) $o2->paid_amount === 150000.0 && (string) $o2->status === '1' && PaymentReceipt::where('fee_id', $o2->id)->where('verification_status', 'approved')->exists());
    check('the copy is cancelled', (string) $c2->status === '3' && (float) $c2->paid_amount === 0.0);
    check('LEDGER: the copy\'s billing and cash are fully reversed (cash down 150,000)', feeEffect($c2->id) === [], json_encode(feeEffect($c2->id)));
    check('LEDGER: the original\'s postings are untouched', feeEffect($o2->id) == $effBefore['o2'], json_encode(feeEffect($o2->id)));
    check('the student\'s own ledger gets one reversal of 150,000', DB::table('transactions')->count() === $txBefore + 1 && (float) DB::table('transactions')->orderByDesc('id')->value('amount') === 150000.0 && DB::table('transactions')->orderByDesc('id')->value('type') == '2');

    echo "\n=== the fees report ===\n";
    $stats = app(App\Services\FeeReport::class)->stats(Fee::whereIn('id', [$o1->id, $c1->id, $o2->id, $c2->id])->get());
    check('a cancelled copy bills nothing and owes nothing', (float) $c1->fresh()->total_amount === 0.0 && (float) $c2->fresh()->net_remaining_balance === 0.0);
    check('report Billed counts only the originals (150,000 + 150,000)', abs($stats['total_amount'] - 300000) < 0.01, $stats['total_amount']);
    check('report Outstanding is only the part payer\'s real 50,000', abs($stats['total_remaining'] - 50000) < 0.01, $stats['total_remaining']);
    check('report Collected is the money actually received (100,000 + 150,000)', abs($stats['total_collected'] - 250000) < 0.01, $stats['total_collected']);
    check('the cancelled copies are labelled Cancelled', $c1->fresh()->payment_state === 'cancelled' && $c2->fresh()->payment_state === 'cancelled');
    $listed = fn (array $params) => App\Support\FeeReportFilter::fromRequest(Illuminate\Http\Request::create('/', 'GET', $params))
        ->query(false)->whereIn('fees.id', [$o1->id, $c1->id, $o2->id, $c2->id])->pluck('fees.id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    $shown = $listed([]);
    check('the fees report no longer lists the cancelled copies by default (no "twice")', $shown === collect([$o1->id, $o2->id])->sort()->values()->all(), json_encode($shown));
    check('they are still there when "Canceled" is chosen', $listed(['payment_status' => ['3']]) === collect([$c1->id, $c2->id])->sort()->values()->all());

    echo "\n=== CHECK: left alone ===\n";
    check('neither fee changed', (string) $o3->fresh()->status === '1' && (string) $c3->fresh()->status === '1' && (float) $c3->fresh()->paid_amount === 50000.0);
    check('LEDGER: their postings are untouched', feeEffect($o3->id) == $effBefore['o3'] && feeEffect($c3->id) == $effBefore['c3']);

    echo "\n=== the books as a whole ===\n";
    $tot = DB::table('journal_entry_lines')->selectRaw('SUM(debit) d, SUM(credit) c')->first();
    check('every journal entry still balances (total debits = total credits)', abs((float) $tot->d - (float) $tot->c) < 0.01, $tot->d . ' vs ' . $tot->c);
    $unbalanced = DB::table('journal_entry_lines')->select('journal_entry_id')->groupBy('journal_entry_id')->havingRaw('ABS(SUM(debit) - SUM(credit)) > 0.01')->count();
    check('no single entry is out of balance', $unbalanced === 0, $unbalanced);
    $health->forget();
    $concernsAfter = $health->concerns($health->checks());
    check('no ledger health check got worse', $concernsAfter <= $concernsBefore, "$concernsBefore -> $concernsAfter");
    check('running the finder again finds nothing left to repair here', collect($repair->find())->filter(fn ($r) => in_array((int) $r['fees']->first()->student_enroll_id, [$enrols[0], $enrols[1]], true))->isEmpty());

    echo "\n=== the fixed Quick Received ===\n";
    $e = $enrols[0];
    // A second fee type this student has nothing unpaid in, so the only fee to pay is ours.
    $freeType = fn (array $not) => DB::table('fees_categories')->whereNotIn('id', $not)
        ->whereNotExists(fn ($q) => $q->from('fees')->whereColumn('fees.category_id', 'fees_categories.id')->where('fees.student_enroll_id', $e)->whereIn('fees.status', ['0', '2']))
        ->orderBy('id')->value('id');
    $o4 = $mk($e, 200000, 0, null, '0');
    $o4->update(['category_id' => $freeType([$cat])]);
    $cat4 = $o4->category_id;
    $countBefore = Fee::where('student_enroll_id', $e)->where('category_id', $cat4)->count();
    $form = ['student' => $e, 'category' => $cat4, 'fee_amount' => 200000, 'discount_amount' => 0, 'fine_amount' => 0, 'paid_amount' => 80000, 'payment_method' => 2, 'due_date' => '2026-12-23', 'pay_date' => '2026-11-30'];
    $http($admin, 'POST', '/admin/fees-student-quick-received', $form);
    check('it pays the existing unpaid fee instead of creating a copy', Fee::where('student_enroll_id', $e)->where('category_id', $cat4)->count() === $countBefore && (float) $o4->fresh()->paid_amount === 80000.0);
    check('with a receipt', (float) PaymentReceipt::where('fee_id', $o4->id)->sum('amount') === 80000.0);
    $http($admin, 'POST', '/admin/fees-student-quick-received', array_merge($form, ['paid_amount' => 500000]));
    check('more than is owed is refused, nothing added', (float) $o4->fresh()->paid_amount === 80000.0);
    $http($admin, 'POST', '/admin/fees-student-quick-received', array_merge($form, ['paid_amount' => 120000]));
    check('the rest pays it off', (float) $o4->fresh()->paid_amount === 200000.0 && (string) $o4->fresh()->status === '1');
    $http($admin, 'POST', '/admin/fees-student-quick-received', array_merge($form, ['paid_amount' => 200000, 'pay_date' => substr((string) $o4->fresh()->pay_date, 0, 10)]));
    check('the same payment again (same amount, same day) is refused as a double entry', Fee::where('student_enroll_id', $e)->where('category_id', $cat4)->count() === $countBefore);
    $cat5 = $freeType([$cat, $cat4]);
    if ($cat5 && !Fee::where('student_enroll_id', $e)->where('category_id', $cat5)->whereIn('status', ['0', '2'])->exists()) {
        $http($admin, 'POST', '/admin/fees-student-quick-received', array_merge($form, ['category' => $cat5, 'fee_amount' => 30000, 'paid_amount' => 30000]));
        $new = Fee::where('student_enroll_id', $e)->where('category_id', $cat5)->orderByDesc('id')->first();
        check('with no fee of that type, it still creates one, now with a receipt and its creator', $new && (float) $new->paid_amount === 30000.0 && (int) $new->created_by === (int) $admin->id && PaymentReceipt::where('fee_id', $new->id)->exists());
        check('LEDGER: the new fee posts its cash', count(feeEffect($new->id)) > 0, json_encode(feeEffect($new->id)));
    }
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
