<?php
/**
 * The Cancel fee action: an unpaid fee becomes Cancelled (status 3), stops
 * being billed and stops counting as owed; a fee holding money is refused and
 * left exactly as it was, ledger included. It used to set status 2 ("partially
 * paid"), which left an unpaid fee owed and made a part-paid one lose its cash
 * posting. Rolled back.
 *
 *   php scripts/fee_cancel_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Fee;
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
function feeEffect(int $feeId): array {
    $ids = DB::table('journal_entries')->whereIn('reference_type', ['fee', 'fee_reversal'])->where('reference_id', $feeId)->pluck('id')->all();
    foreach (['fee_billing_postings', 'fee_cash_parts'] as $t) {
        if (!Schema::hasTable($t)) continue;
        $cols = array_values(array_filter(Schema::getColumnListing($t), fn ($c) => str_ends_with($c, '_entry_id')));
        foreach (DB::table($t)->where('fee_id', $feeId)->get($cols) as $r) foreach ($cols as $c) if ($r->$c) $ids[] = (int) $r->$c;
    }
    if (!$ids) return [];
    return DB::table('journal_entry_lines as l')->join('chart_of_accounts as c', 'c.id', '=', 'l.account_id')->whereIn('l.journal_entry_id', array_unique($ids))
        ->groupBy('c.account_code')->selectRaw('c.account_code k, SUM(l.debit - l.credit) v')->pluck('v', 'k')
        ->map(fn ($v) => round((float) $v, 2))->filter(fn ($v) => abs($v) > 0.004)->all();
}
$http = function ($who, string $uri, array $data = []) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout(); app('session.store')->flush(); app('session.store')->start();
    Auth::guard('web')->login($who);
    $data['_token'] = app('session.store')->token();
    $r = Illuminate\Http\Request::create($uri, 'POST', $data);
    $r->setLaravelSession(app('session.store'));
    return $kernel->handle($r)->getStatusCode();
};

DB::beginTransaction();
try {
    $admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    Auth::guard('web')->login($admin);
    $enrol = DB::table('student_enrolls as e')->join('students as s', 's.id', '=', 'e.student_id')->where('e.status', '1')->where('s.status', '1')->orderByDesc('e.id')->value('e.id');
    $cat = DB::table('fees_categories')->value('id');
    $mk = fn ($paid) => Fee::create(['student_enroll_id' => $enrol, 'category_id' => $cat, 'fee_amount' => 150000, 'discount_amount' => 0, 'fine_amount' => 0,
        'paid_amount' => $paid, 'pay_date' => $paid ? now()->subDays(3)->format('Y-m-d') : null, 'payment_method' => $paid ? 2 : null,
        'assign_date' => now()->format('Y-m-d'), 'due_date' => now()->addMonth()->format('Y-m-d'), 'status' => $paid ? 2 : 0]);

    echo "\n=== an unpaid fee ===\n";
    $u = $mk(0);
    $billedBefore = feeEffect($u->id);
    $http($admin, '/admin/fees-student-cancel/' . $u->id, ['note' => 'charged in error']);
    $u->refresh();
    check('becomes Cancelled (status 3), not "partially paid"', (string) $u->status === '3', $u->status);
    check('with who cancelled it, when, and why in the note', str_contains((string) $u->note, 'Cancelled by') && str_contains((string) $u->note, 'charged in error'));
    check('it no longer counts as owed', (float) $u->total_amount === 0.0 && (float) $u->net_remaining_balance === 0.0 && $u->payment_state === 'cancelled');
    check('LEDGER: its billing is reversed (it was billed before)', (count($billedBefore) > 0 || !DB::table('fee_billing_postings')->exists()) && feeEffect($u->id) === [], json_encode(feeEffect($u->id)));
    $http($admin, '/admin/fees-student-cancel/' . $u->id);
    check('cancelling it again is refused, nothing changes', (string) $u->fresh()->status === '3' && $u->fresh()->note === $u->note);

    echo "\n=== a fee holding money ===\n";
    $p = $mk(60000);
    $before = ['fee' => $p->fresh()->only(['status', 'paid_amount', 'pay_date', 'payment_method']), 'ledger' => feeEffect($p->id)];
    $http($admin, '/admin/fees-student-cancel/' . $p->id);
    $after = ['fee' => $p->fresh()->only(['status', 'paid_amount', 'pay_date', 'payment_method']), 'ledger' => feeEffect($p->id)];
    check('is refused: the fee is unchanged', $before['fee'] == $after['fee'], json_encode($after['fee']));
    check('LEDGER: its cash posting is untouched (the old cancel reversed it)', $before['ledger'] == $after['ledger'] && count($after['ledger']) > 0, json_encode($after['ledger']));

    $tot = DB::table('journal_entry_lines')->selectRaw('SUM(debit) d, SUM(credit) c')->first();
    check('LEDGER: the books still balance', abs((float) $tot->d - (float) $tot->c) < 0.01);
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
