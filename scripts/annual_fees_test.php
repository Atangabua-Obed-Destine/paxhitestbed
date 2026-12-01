<?php
/**
 * Fees per academic year: what progression raises, the year catch-up, the
 * Quick Received guard, and the fees report's Academic year column.
 *
 * Built around what was found on paxhi.org in Dec 2026: Year 2 students were
 * charged nothing (no Year 2 fee setup, and progression said nothing), their
 * 2026/2027 payments were filed under 2025/2026, and progression would have
 * raised a second Second Instalment for everyone admitted with both. Rolled back.
 *
 *   php scripts/annual_fees_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Fee;
use App\Models\PaymentReceipt;
use App\Models\StudentEnroll;
use App\Services\AcademicYearFeeCatchUp;
use App\Services\AnnualFeeAssignment;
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
$http = function ($who, string $method, string $uri, array $data = []) use ($kernel) {
    app()->forgetScopedInstances();
    Auth::guard('web')->logout(); app('session.store')->flush(); app('session.store')->start();
    Auth::guard('web')->login($who);
    $data['_token'] = app('session.store')->token();
    $r = Illuminate\Http\Request::create($uri, $method, $data);
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    return [$res->getStatusCode(), (string) $res->getContent()];
};

DB::beginTransaction();
try {
    $admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
    Auth::guard('web')->login($admin);
    $cur = DB::table('sessions')->where('current', 1)->where('status', 1)->first();
    $old = DB::table('sessions')->where('id', '<>', $cur->id)->orderByDesc('id')->first();
    if (!$old) { $oldId = DB::table('sessions')->insertGetId(['title' => 'TEST-OLD', 'start_date' => '2025-10-01', 'end_date' => '2026-07-30', 'current' => 0, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]); $old = DB::table('sessions')->find($oldId); }
    DB::table('sessions')->where('id', $cur->id)->update(['start_date' => now()->subMonths(2)->format('Y-m-d')]);

    // A clean programme set-up for the test: Year 1 first and second semester only.
    $sem = fn ($year, $type, $resit = 0) => DB::table('semesters')->where('year', (string) $year)->where('semester_type', $type)->where('is_resit', $resit)->orderBy('id')->value('id')
        ?? DB::table('semesters')->insertGetId(['title' => "TEST Y{$year} T{$type}" . ($resit ? ' resit' : ''), 'year' => (string) $year, 'semester_type' => $type, 'is_resit' => $resit, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $y1s1 = $sem(1, 1); $y1s2 = $sem(1, 2); $y2s1 = $sem(2, 1); $y2s2 = $sem(2, 2); $y2r = $sem(2, 1, 1);
    $first = DB::table('fees_categories')->where('title', 'like', '%First%')->value('id');
    $second = DB::table('fees_categories')->where('title', 'like', '%Second%')->value('id');
    $prog = DB::table('programs')->orderBy('id')->value('id');
    DB::table('program_semester_fees')->where('program_id', $prog)->delete();
    $psf = fn ($s, $c, $amt) => DB::table('program_semester_fees')->insert(['program_id' => $prog, 'semester_id' => $s, 'fees_category_id' => $c, 'amount' => $amt, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $psf($y1s1, $first, 150000); $psf($y1s2, $second, 200000);
    $students = DB::table('students')->where('status', '1')->orderByDesc('id')->limit(6)->pluck('id')->all();
    $enrol = fn ($st, $session, $semId, $status = '1') => StudentEnroll::create(['student_id' => $st, 'program_id' => $prog, 'session_id' => $session, 'semester_id' => $semId, 'section_id' => 1, 'matricule' => 'TST' . $st, 'status' => $status]);
    $annual = app(AnnualFeeAssignment::class);

    echo "\n=== progression: the year's fees, once ===\n";
    // Admitted this year with both instalments (as admission does), then reaches Semester 2.
    $a1 = $enrol($students[0], $cur->id, $y1s1, '2');
    $annual->assign($a1->fresh('semester'));
    $have = Fee::where('student_enroll_id', $a1->id)->pluck('category_id')->sort()->values()->all();
    check('entering Year 1 Semester 1 raises both instalments', $have == collect([$first, $second])->sort()->values()->all(), json_encode($have));
    $a2 = $enrol($students[0], $cur->id, $y1s2);
    $r = $annual->assign($a2->fresh('semester'));
    check('reaching Semester 2 raises nothing more (no second Second Instalment)', count($r['created']) === 0 && Fee::whereIn('student_enroll_id', [$a1->id, $a2->id])->where('category_id', $second)->count() === 1);

    // Year 2, no Year 2 setup of its own.
    $b = $enrol($students[1], $cur->id, $y2s1);
    $plan = $annual->plan($b->fresh('semester'));
    check('Year 2 with no setup of its own uses Year 1\'s: First 150,000 and Second 200,000', $plan->count() === 2 && $plan->every(fn ($p) => $p['from_year1']) && (float) $plan->firstWhere('config.fees_category_id', $second)['config']->amount === 200000.0);
    $r = $annual->assign($b->fresh('semester'), $admin->id);
    check('both are raised, noted as Year 1\'s setup', count($r['created']) === 2 && str_contains($r['created'][0]->note, 'Year 1 fee setup applied'));
    check('LEDGER: each raised fee is billed (accrual)', collect($r['created'])->every(fn ($f) => count(feeEffect($f->id)) > 0 || !DB::table('fee_billing_postings')->exists()));

    // A programme's own Year 2 setup wins over Year 1's.
    $psf($y2s1, $first, 175000);
    $c = $enrol($students[2], $cur->id, $y2s1);
    $plan = $annual->plan($c->fresh('semester'));
    check('a Year 2 setup of its own is used instead', (float) $plan->firstWhere('config.fees_category_id', $first)['config']->amount === 175000.0 && !$plan->firstWhere('config.fees_category_id', $first)['from_year1']);
    DB::table('program_semester_fees')->where('program_id', $prog)->where('semester_id', $y2s1)->delete();

    // Last year's fees do not stop this year's.
    $d0 = $enrol($students[3], $old->id, $y1s1, '2');
    Fee::create(['student_enroll_id' => $d0->id, 'category_id' => $first, 'fee_amount' => 150000, 'paid_amount' => 150000, 'pay_date' => '2025-11-01', 'assign_date' => '2025-10-10', 'due_date' => '2025-11-10', 'status' => 1]);
    $d = $enrol($students[3], $cur->id, $y2s1);
    check('a fee of last year does not count as this year\'s', $annual->plan($d->fresh('semester'))->where('exists', false)->count() === 2);
    $rs = $enrol($students[4], $cur->id, $y2r);
    check('a resit semester raises nothing', $annual->plan($rs->fresh('semester'))->isEmpty());

    echo "\n=== the year catch-up ===\n";
    $catch = app(AcademicYearFeeCatchUp::class);
    check('it finds the Year 2 student whose fees were never raised', $catch->toRaise()->contains(fn ($x) => $x['enrollment']->id === $d->id));
    // Last year fully paid; this year's payment recorded by staff on last year's enrolment.
    $quick = function (Fee $f, string $url, $userType = 'App\\User') {
        DB::table('audit_logs')->where('auditable_type', 'like', '%Fee')->where('auditable_id', $f->id)->delete();
        DB::table('audit_logs')->insert(['user_type' => $userType, 'user_id' => 1, 'event' => 'created', 'auditable_type' => 'App\\Models\\Fee', 'auditable_id' => $f->id, 'url' => $url, 'created_at' => now(), 'updated_at' => now()]);
    };
    $mis = Fee::create(['student_enroll_id' => $d0->id, 'category_id' => $first, 'fee_amount' => 140000, 'paid_amount' => 140000, 'pay_date' => now()->subDays(20)->format('Y-m-d'), 'assign_date' => now()->format('Y-m-d'), 'due_date' => now()->format('Y-m-d'), 'payment_method' => 2, 'status' => 1]);
    $quick($mis, 'https://paxhi.org/admin/fees-student-quick-received');
    // A system-made one and a student who still owed last year: both must be left alone.
    $e0 = $enrol($students[5], $old->id, $y1s1, '2');
    Fee::create(['student_enroll_id' => $e0->id, 'category_id' => $second, 'fee_amount' => 200000, 'paid_amount' => 0, 'assign_date' => '2025-10-10', 'due_date' => '2026-01-10', 'status' => 0]);
    $owing = Fee::create(['student_enroll_id' => $e0->id, 'category_id' => $first, 'fee_amount' => 150000, 'paid_amount' => 150000, 'pay_date' => now()->subDays(10)->format('Y-m-d'), 'assign_date' => now()->format('Y-m-d'), 'due_date' => now()->format('Y-m-d'), 'status' => 1]);
    $quick($owing, 'https://paxhi.org/admin/fees-student-quick-received');
    $e = $enrol($students[5], $cur->id, $y2s1);
    $sys = Fee::create(['student_enroll_id' => $d0->id, 'category_id' => $second, 'fee_amount' => 50000, 'paid_amount' => 50000, 'pay_date' => now()->subDays(5)->format('Y-m-d'), 'assign_date' => now()->format('Y-m-d'), 'due_date' => now()->format('Y-m-d'), 'status' => 1]);
    $quick($sys, 'https://paxhi.org/student/progression/proceed', 'App\\Models\\Student');

    foreach ($catch->toRaise() as $row) { if (in_array($row['enrollment']->id, [$d->id, $e->id], true)) $annual->assign($row['enrollment'], $admin->id); }
    $verdicts = $catch->misfiled()->keyBy(fn ($r) => $r['fee']->id);
    check('a payment staff entered, last year fully paid: MOVE', $verdicts[$mis->id]['move'] ?? false, $verdicts[$mis->id]['reason'] ?? 'not listed');
    check('one the system created: LEAVE', isset($verdicts[$sys->id]) && !$verdicts[$sys->id]['move'] && str_contains($verdicts[$sys->id]['reason'], 'system'), $verdicts[$sys->id]['reason'] ?? 'not listed');
    check('one where the student still owed last year: LEAVE (may be a late payment)', isset($verdicts[$owing->id]) && !$verdicts[$owing->id]['move'] && str_contains($verdicts[$owing->id]['reason'], 'still owed'), $verdicts[$owing->id]['reason'] ?? 'not listed');

    $to = $catch->move($mis, $admin->id);
    $mis->refresh();
    check('the payment lands on this year\'s First Instalment, part paid (owes 10,000)', $to && (float) $to->paid_amount === 140000.0 && (string) $to->status === '2' && (int) $to->studentEnroll->session_id === (int) $cur->id);
    check('with a receipt', (float) PaymentReceipt::where('fee_id', $to->id)->sum('amount') === 140000.0);
    check('last year\'s copy is cancelled', (string) $mis->status === '3' && (float) $mis->paid_amount === 0.0);
    check('LEDGER: the cancelled copy nets to nothing', feeEffect($mis->id) === [], json_encode(feeEffect($mis->id)));
    $tot = DB::table('journal_entry_lines')->selectRaw('SUM(debit) d, SUM(credit) c')->first();
    check('LEDGER: the books still balance', abs((float) $tot->d - (float) $tot->c) < 0.01);

    echo "\n=== Quick Received will not file this year's money under last year ===\n";
    $f0 = $enrol($students[4], $old->id, $y1s1, '2');
    $form = ['student' => $f0->id, 'category' => $first, 'fee_amount' => 150000, 'discount_amount' => 0, 'fine_amount' => 0, 'paid_amount' => 150000, 'payment_method' => 2, 'due_date' => now()->format('Y-m-d'), 'pay_date' => now()->format('Y-m-d')];
    $before = Fee::where('student_enroll_id', $f0->id)->count();
    $http($admin, 'POST', '/admin/fees-student-quick-received', $form);
    check('a new fee on a past year\'s enrolment is refused', Fee::where('student_enroll_id', $f0->id)->count() === $before);
    $late = Fee::create(['student_enroll_id' => $f0->id, 'category_id' => $second, 'fee_amount' => 200000, 'paid_amount' => 0, 'assign_date' => '2025-10-10', 'due_date' => '2026-01-10', 'status' => 0]);
    $http($admin, 'POST', '/admin/fees-student-quick-received', array_merge($form, ['category' => $second, 'paid_amount' => 50000]));
    check('but paying last year\'s unpaid fee (a late payment) still works', (float) $late->fresh()->paid_amount === 50000.0);

    echo "\n=== the fees report shows the academic year ===\n";
    $registerOf = new ReflectionMethod(App\Services\FeeReport::class, 'register');
    $registerOf->setAccessible(true);
    $reg = $registerOf->invoke(app(App\Services\FeeReport::class), Fee::whereIn('id', [$to->id])->with(App\Support\FeeReportFilter::RELATIONS)->get(), '');
    check('each register line carries its academic year and semester', ($reg[0]['session'] ?? '') === $cur->title, json_encode($reg[0]['session'] ?? null));
    [$st, $html] = $http($admin, 'GET', '/admin/fees-student-report', ['student_id' => $to->studentEnroll->matricule]);
    check('the report page has an Academic year column, with the year in it', $st === 200 && str_contains($html, '>Academic year<') && str_contains($html, e($cur->title)), $st);
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
