<?php

/**
 * Tax exemptions, end to end, through the real routes: adding one on the tax
 * settings screen, what the payroll then charges, saves and itemises, when it
 * runs out, who may change it, and removing it. Rolled back at the end.
 *
 *   php scripts/tax_exemption_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payroll;
use App\Models\StaffTaxExemption;
use App\Services\PayrollCalculator;
use App\Services\PayrollTaxBreakdownService;
use App\Services\PayrollWriter;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $detail !== '' ? " — $detail" : '') . "\n";
}

app('session.store')->start();
$admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();

$call = function (User $as, string $method, string $path, array $data = []) use ($kernel) {
    Auth::guard('web')->login($as);
    if ($method !== 'GET') {
        $data['_token'] = csrf_token();
    }
    $request = Request::create($path, $method, $data);
    $request->setLaravelSession(app('session.store'));

    return $kernel->handle($request);
};

$flash = fn () => collect(app('flasher.storage_manager')->all())->map(fn ($e) => method_exists($e, 'getMessage') ? $e->getMessage() : '')->implode(' | ');

DB::beginTransaction();
try {
    // Only CNPS in force, as on dk-sahik.org.
    config(['payroll.allow_untaxed' => true]);
    DB::table('tax_groups')->update(['status' => 0]);
    DB::table('tax_settings')->whereNull('tax_group_id')->update(['status' => 0]);
    $cnps = DB::table('tax_settings')->insertGetId([
        'title' => 'CNPS Test', 'tax_type' => 1, 'paid_by' => 'both',
        'percentange' => 4.2, 'employer_percentage' => 4.2,
        'min_amount' => 0, 'max_amount' => 1785714, 'max_no_taxable_amount' => 0,
        'effective_from' => '2026-01-01', 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $staff = User::where('status', 1)->where('is_admin', '!=', 1)->where('basic_salary', '>', 0)->orderBy('id')->take(2)->get();
    [$a, $b] = [$staff[0], $staff[1]];
    foreach ([$a, $b] as $u) {
        $u->forceFill(['salary_type' => 1, 'basic_salary' => 200000])->save();
        Payroll::where('user_id', $u->id)->where('status', '!=', 1)->delete();
        StaffTaxExemption::where('user_id', $u->id)->delete();
    }
    $calc = fn (User $u, string $month) => app(PayrollCalculator::class)->calculate($u->fresh(), $month);

    echo "\nThe screen\n";
    $html = $call($admin, 'GET', '/admin/staff/tax-setting')->getContent();
    $modal = explode('id="exemptionsModal-', substr($html, strpos($html, 'id="exemptionsModal-' . $cnps . '"') + 20))[0];
    check('the staff list offers the staff member', str_contains($modal, '<option value="' . $a->id . '">'));
    check('no label is a raw key', !preg_match('/manage_exemptions|select_staff|field_custom|exempt_staff_list|no_exemptions|field_tax_title|tax_type_percentage/', strip_tags($modal)));
    check('the layout leaves boxes the page set up alone', str_contains($html, 'select.select2:not(.select2-hidden-accessible)') && !str_contains($html, '$(".select2").select2()'));

    echo "\nA full exemption\n";
    check('taxed before: 8,400 each side', abs($calc($a, '2026-11-01')['tax'] - 8400) < 0.01 && abs($calc($a, '2026-11-01')['employer_tax'] - 8400) < 0.01);
    $old = app(PayrollWriter::class)->save($a->fresh(), '2026-11-01', $calc($a, '2026-11-01'), $admin->id);
    $r = $call($admin, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => $a->id, 'reason' => 'Contract terms']);
    $row = StaffTaxExemption::where(['tax_setting_id' => $cnps, 'user_id' => $a->id])->first();
    check('it is saved', $r->getStatusCode() === 302 && $row && $row->reason === 'Contract terms');
    check('the screen names the unpaid payroll to generate again', str_contains($flash(), 'The payroll for November 2026'));
    $now = $calc($a, '2026-11-01');
    check('no CNPS on either side', (float) $now['tax'] === 0.0 && (float) $now['employer_tax'] === 0.0);
    check('the net is the whole pay', abs($now['net_salary'] - 200000) < 0.01, (string) $now['net_salary']);
    check('the payroll already generated keeps its tax until redone', abs((float) $old->fresh()->tax - 8400) < 0.51);
    $saved = app(PayrollWriter::class)->save($a->fresh(), '2026-11-01', $now, $admin->id);
    check('generated again, it saves with no tax lines', (float) $saved->tax === 0.0 && $saved->taxLines()->count() === 0);
    check('another staff member is still charged', abs($calc($b, '2026-11-01')['tax'] - 8400) < 0.01);

    echo "\nAdding it twice, and bad input\n";
    $call($admin, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => $a->id]);
    check('a second one is refused', StaffTaxExemption::where(['tax_setting_id' => $cnps, 'user_id' => $a->id])->count() === 1);
    $call($admin, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => $b->id, 'custom_percentage' => 140]);
    $call($admin, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => '']);
    check('140% and no staff member are refused', !StaffTaxExemption::where(['tax_setting_id' => $cnps, 'user_id' => $b->id])->exists());

    echo "\nTheir own rate, with an end date\n";
    $end = Carbon::today()->endOfMonth();
    $next = $end->copy()->addDay()->toDateString();
    $thisMonth = $end->copy()->startOfMonth()->toDateString();
    $call($admin, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => $b->id, 'custom_percentage' => 2, 'expires_at' => $end->toDateString()]);
    check('charged 2% of 200,000 this month', abs($calc($b, $thisMonth)['tax'] - 4000) < 0.01, (string) $calc($b, $thisMonth)['tax']);
    check('charged the normal rate from next month', abs($calc($b, $next)['tax'] - 8400) < 0.01, (string) $calc($b, $next)['tax']);
    Carbon::setTestNow($end->copy()->addDays(5));
    check('this month prepared late still honours it', abs($calc($b, $thisMonth)['tax'] - 4000) < 0.01, (string) $calc($b, $thisMonth)['tax']);
    $late = app(PayrollWriter::class)->save($b->fresh(), $thisMonth, $calc($b, $thisMonth), $admin->id);
    check('and its tax lines add up', app(PayrollTaxBreakdownService::class)->record($late)['reconciled'] && abs((float) $late->taxLines()->sum('employee_amount') - 4000) < 0.51);
    Carbon::setTestNow();

    echo "\nA banded tax (income tax)\n";
    DB::table('tax_groups')->where('id', PayrollCalculator::GROUP_INCOME_TAX)->update(['status' => 1]);
    $group = App\Models\TaxGroup::getEffectiveGroups($end)->firstWhere('id', PayrollCalculator::GROUP_INCOME_TAX);
    $band = $group?->applicableBracket(200000);
    if ($band) {
        $label = $group->title;
        $income = fn () => collect($calc($a, $thisMonth)['tax_lines'])->firstWhere('label', $label)['employee'] ?? 0.0;
        $before = $income();
        StaffTaxExemption::create(['tax_setting_id' => $band->id, 'user_id' => $a->id, 'expires_at' => $end->toDateString()]);
        check('charged before, nothing after', $before > 0 && (float) $income() === 0.0, "$before / {$income()}");
        Carbon::setTestNow($end->copy()->addDays(5));
        check('a late-prepared month honours it too', (float) $income() === 0.0);
        Carbon::setTestNow();
    }
    DB::table('tax_groups')->update(['status' => 0]);

    echo "\nWho may change it\n";
    $plain = User::where('status', 1)->where('is_admin', '!=', 1)->whereNotIn('id', [$a->id, $b->id])->get()
        ->first(fn ($u) => !$u->can('tax-setting-edit'));
    if ($plain) {
        $r = $call($plain, 'DELETE', "/admin/staff/tax-exemptions/destroy/$cnps/{$a->id}");
        check('without the edit permission it cannot be removed', StaffTaxExemption::where(['tax_setting_id' => $cnps, 'user_id' => $a->id])->exists(), 'HTTP ' . $r->getStatusCode());
        $r = $call($plain, 'POST', '/admin/staff/tax-exemptions/store', ['tax_setting_id' => $cnps, 'user_id' => $plain->id]);
        check('nor added', !StaffTaxExemption::where('user_id', $plain->id)->where('tax_setting_id', $cnps)->exists(), 'HTTP ' . $r->getStatusCode());
    }

    echo "\nRemoving it\n";
    $html = $call($admin, 'GET', '/admin/staff/tax-setting')->getContent();
    check('the screen lists both', substr_count($html, "tax-exemptions/destroy/$cnps/") === 2 && str_contains($html, '2.00%') && str_contains($html, 'Fully exempt'));
    check('the staff tax report opens', $call($admin, 'GET', '/admin/staff/tax-report')->getStatusCode() === 200);
    $call($admin, 'DELETE', "/admin/staff/tax-exemptions/destroy/$cnps/{$a->id}");
    check('removed, and taxed again', !StaffTaxExemption::where(['tax_setting_id' => $cnps, 'user_id' => $a->id])->exists() && abs($calc($a, '2026-11-01')['tax'] - 8400) < 0.01);
} catch (\Throwable $e) {
    check('the suite ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    Carbon::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

echo "\npassed $passed, failed $failed\n";
exit($failed ? 1 : 0);
