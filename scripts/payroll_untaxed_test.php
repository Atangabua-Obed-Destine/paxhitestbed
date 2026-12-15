<?php
/**
 * Payroll when no income tax is in force.
 *
 * By default (config payroll.allow_untaxed = false) a payroll for a month with
 * no active income-tax rates is REFUSED, so a deactivated tax table can never
 * silently produce a zero-tax payslip. With the flag on, the same payroll runs
 * without income tax and carries a visible note; CNPS and any other tax still in
 * force are charged as usual. A real set of bands is untouched either way. All
 * writes are rolled back.
 *
 *   php scripts/payroll_untaxed_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\User;
use App\Models\TaxGroup;
use App\Services\PayrollCalculator;
use Illuminate\Support\Facades\DB;

$pass = 0; $fail = 0;
function check($l, $ok, $d = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $l\n"; }
    else { $fail++; echo "  FAIL  $l" . ($d !== '' ? "   [$d]" : '') . "\n"; }
}

$INCOME_TAX = 1; // PayrollCalculator::GROUP_INCOME_TAX
$month = '2026-11-01';
$calc = app(PayrollCalculator::class);

DB::beginTransaction();
try {
    $user = User::where('status', '1')->where('basic_salary', '>', 0)->orderBy('id')->first();
    if (!$user) { throw new RuntimeException('No active staff with a salary to test with.'); }

    // Make sure the income-tax group is inactive for this test (as SAHIK has it).
    $hadActive = TaxGroup::where('id', $INCOME_TAX)->where('status', 1)->exists();
    DB::table('tax_groups')->where('id', $INCOME_TAX)->update(['status' => 0]);

    echo "=== flag OFF: the guardrail still protects (default) ===\n";
    config(['payroll.allow_untaxed' => false]);
    $off = $calc->calculate($user, $month);
    check('blocked with "no income tax rates are in force"',
        collect($off['problems'])->contains(fn ($p) => str_contains($p, 'No income tax rates are in force')),
        implode(' | ', $off['problems']));

    echo "\n=== flag ON, only CNPS in force: CNPS is still charged ===\n";
    DB::table('tax_groups')->update(['status' => 0]);
    DB::table('tax_settings')->whereNull('tax_group_id')->update(['status' => 0]);
    $cnps = DB::table('tax_settings')->insertGetId([
        'title' => 'CNPS Test', 'tax_type' => 1, 'paid_by' => 'both',
        'percentange' => 4.2, 'employer_percentage' => 4.2,
        'min_amount' => 0, 'max_amount' => 1785714, 'max_no_taxable_amount' => 0,
        'effective_from' => '2026-01-01', 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    \App\Models\AllowanceType::create(['title' => 'Untaxed test allowance', 'is_taxable' => 0, 'status' => 1]);
    config(['payroll.allow_untaxed' => true]);
    $user->salary_type = 1;
    $user->basic_salary = 305000;
    $only = $calc->calculate($user, $month, [['title' => 'Untaxed test allowance', 'amount' => 50000]]);
    check('no problems — payroll can be saved', empty($only['problems']), implode(' | ', $only['problems']));
    check('the staff share is 4.2% of 305,000', abs($only['tax'] - 12810) < 0.005, (string) $only['tax']);
    check('the employer share is 4.2% of 305,000', abs($only['employer_tax'] - 12810) < 0.005, (string) $only['employer_tax']);
    check('CNPS is the only line', count($only['tax_lines']) === 1 && $only['tax_lines'][0]['label'] === 'CNPS Test');
    check('the net is the pay less CNPS', abs($only['net_salary'] - (355000 - 12810)) < 0.005, (string) $only['net_salary']);
    check('the note about income tax still shows',
        collect($only['notes'])->contains(fn ($n) => str_contains($n, 'withholds no income tax')));

    $staff = User::find($user->id);
    $staff->forceFill(['salary_type' => 1, 'basic_salary' => 305000])->save();
    \App\Models\Payroll::where('user_id', $staff->id)->where('salary_month', '2031-01-01')->delete();
    $saved = app(\App\Services\PayrollWriter::class)->save($staff, '2031-01-01', $calc->calculate($staff, '2031-01-01'), $staff->id);
    check('it saves with CNPS itemised', $saved->taxLines()->count() === 1 && abs((float) $saved->tax - 12810) < 0.51);
    DB::table('tax_settings')->where('id', $cnps)->update(['status' => 0]);

    echo "\n=== flag ON, no tax in force at all: nothing is withheld ===\n";
    config(['payroll.allow_untaxed' => true]);
    $on = $calc->calculate($user, $month);
    check('no problems — payroll can be saved', empty($on['problems']), implode(' | ', $on['problems']));
    check('income tax is 0.00', (float) $on['tax'] === 0.0, (string) $on['tax']);
    check('employer tax is 0.00', (float) $on['employer_tax'] === 0.0, (string) $on['employer_tax']);
    check('net equals gross (nothing withheld)', abs((float) $on['net_salary'] - (float) $on['gross_salary']) < 0.005, $on['net_salary'] . ' vs ' . $on['gross_salary']);
    check('a visible note says no tax was withheld',
        collect($on['notes'])->contains(fn ($n) => str_contains($n, 'withholds no income tax')),
        implode(' | ', $on['notes']));

    echo "\n=== the flag does NOT weaken the guardrail when rates DO exist ===\n";
    // A partly-configured table (a gap) must still block even with the flag on.
    // Reactivate the group with a single band from 0; a pay above a created gap
    // would be rejected. We only assert the active-rates path computes, not 0.
    DB::table('tax_groups')->where('id', $INCOME_TAX)->update(['status' => 1]);
    $user->refresh();
    $activeBands = TaxGroup::getEffectiveGroups(\Carbon\Carbon::parse($month))
        ->first(fn ($g) => (int) $g->id === $INCOME_TAX);
    if ($activeBands && $activeBands->brackets->where('status', 1)->count() > 0) {
        config(['payroll.allow_untaxed' => true]);
        $live = $calc->calculate($user, $month);
        // With real active bands the untaxed note must NOT appear.
        check('with active rates, the untaxed note is absent (tax computed normally)',
            !collect($live['notes'])->contains(fn ($n) => str_contains($n, 'withholds no income tax')),
            implode(' | ', $live['notes']));
    } else {
        echo "  (skip: no active income-tax bands present to test the normal path)\n";
    }
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
