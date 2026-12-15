<?php

/**
 * The "Tax staff who are paid by the hour" setting, through the real screens:
 * saving it, what hourly and salaried payrolls then charge, paying one and its
 * ledger entry and payslip, and changing the setting afterwards. Rolled back.
 *
 *   php scripts/payroll_hourly_tax_setting_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\StaffBankAccount;
use App\Services\PayrollCalculator;
use App\Services\PayrollPayer;
use App\Services\PayrollTaxBreakdownService;
use App\Services\PayrollWriter;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

config(['mail.default' => 'array']);
$passed = $failed = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . (!$ok && $detail !== '' ? " — $detail" : '') . "\n";
}

app('session.store')->start();
$admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();
Auth::guard('web')->login($admin);
$call = function (string $method, string $path, array $data = []) use ($kernel) {
    if ($method !== 'GET') {
        $data += ['_token' => csrf_token(), 'reviewed' => 1];
    }
    $request = Request::create($path, $method, $data);
    $request->setLaravelSession(app('session.store'));

    return $kernel->handle($request);
};
$flash = function () {
    $all = app('flasher.storage_manager')->all();
    app('flasher.storage_manager')->clear();

    return implode(' | ', array_map(fn ($e) => $e->getMessage(), $all));
};
$row = fn () => PayrollSetting::query()->first();
$save = function (array $change) use ($call, $row) {
    $s = $row();
    $r = $call('POST', parse_url(route('admin.payroll-setting.update'), PHP_URL_PATH), $change + [
        'require_approval' => 0, 'carry_over_lines' => (int) $s->carry_over_lines,
        'prorate_partial_months' => (int) $s->prorate_partial_months, 'proration_basis' => $s->proration_basis,
        'staff_payslips_enabled' => (int) $s->staff_payslips_enabled, 'email_payslip_on_pay' => 0,
        'bank_file_columns' => $s->bankColumns(), 'bank_file_delimiter' => $s->bank_file_delimiter,
        'bank_file_header' => (int) $s->bank_file_header, 'bank_file_reference' => $s->bank_file_reference,
        'bank_file_decimals' => $s->bank_file_decimals, 'advance_account_id' => $s->advance_account_id,
        'advance_payment_account_id' => $s->advance_payment_account_id, 'hours_warning_threshold' => $s->hours_warning_threshold,
    ]);
    PayrollSetting::flush();

    return $r;
};

DB::beginTransaction();
try {
    PayrollSetting::flush();
    PayrollSetting::current()->update(['tax_hourly_staff' => true]);
    $month = '2026-11-01';
    $staff = User::where('status', 1)->whereIn('id', StaffBankAccount::pluck('user_id'))
        ->whereDoesntHave('exemptTaxes')->where('is_admin', '!=', 1)->orderBy('id')->take(2)->get();
    [$hourly, $fixed] = [$staff[0], $staff[1]];
    $hourly->forceFill(['salary_type' => 2, 'basic_salary' => 3000])->save();
    $fixed->forceFill(['salary_type' => 1, 'basic_salary' => 200000])->save();
    Payroll::whereIn('user_id', [$hourly->id, $fixed->id])->delete();
    $hours = [['subject_id' => null, 'program_id' => null, 'activity' => 'lecture', 'quantity' => 40, 'rate' => null, 'note' => null]];
    $calc = fn (User $u, ?array $h = null) => app(PayrollCalculator::class)->calculate($u->fresh(), $month, [], [], null, $h);

    echo "\nThe setting\n";
    $html = $call('GET', '/admin/staff/payroll-setting')->getContent();
    check('it is on the settings page, on', (bool) preg_match('/name="tax_hourly_staff".*?<option value="1" selected>/s', $html));
    $on = $calc($hourly, $hours);
    check('on: an hourly payroll is taxed', $on['tax'] > 0 && $on['employer_tax'] > 0 && abs($on['taxable_salary'] - 120000) < 0.01);
    $fixedBefore = $calc($fixed, $hours);
    $taxed = app(PayrollWriter::class)->save($hourly->fresh(), '2026-10-01', app(PayrollCalculator::class)->calculate($hourly->fresh(), '2026-10-01', [], [], null, $hours), $admin->id);

    $flash();
    $save([]);
    check('a form without the field leaves it on', !PayrollSetting::current()->hourlyStaffUntaxed());
    $flash();
    $save(['tax_hourly_staff' => 0]);
    check('it can be switched off', PayrollSetting::current()->hourlyStaffUntaxed());
    $said = $flash();
    check('and says an unpaid hourly payroll keeps its old tax', str_contains($said, 'generated before this change'), $said);

    echo "\nSwitched off\n";
    $off = $calc($hourly, $hours);
    check('nothing withheld, nothing owed by the school', (float) $off['tax'] === 0.0 && (float) $off['employer_tax'] === 0.0 && $off['tax_lines'] === []);
    check('the net is the full 120,000', abs($off['net_salary'] - 120000) < 0.01 && empty($off['problems']), json_encode($off['problems']));
    $fixedAfter = $calc($fixed, $hours);
    check('a salaried person with extra hours is taxed as before', $fixedAfter['tax'] > 0 && $fixedAfter['tax'] === $fixedBefore['tax'] && $fixedAfter['employer_tax'] === $fixedBefore['employer_tax']);
    $page = $call('GET', "/admin/staff/payroll-generate/{$hourly->id}/11/2026")->getContent();
    check('the payroll page says tax is off', (bool) preg_match('/id="taxBaseNote">\s*Tax is switched off/', $page));
    check('the salaried page does not', !preg_match('/id="taxBaseNote">\s*Tax is switched off/', $call('GET', "/admin/staff/payroll-generate/{$fixed->id}/11/2026")->getContent()));

    echo "\nPaying it\n";
    $payroll = app(PayrollWriter::class)->save($hourly->fresh(), $month, $off, $admin->id);
    // Switched back on between generating and paying: what was generated is what is paid.
    $save(['tax_hourly_staff' => 1]);
    app(PayrollPayer::class)->pay($payroll, ['pay_date' => '2026-12-05', 'payment_method' => 2, 'bank_account_id' => StaffBankAccount::where('user_id', $hourly->id)->value('id'), 'note' => null], $admin->id);
    $payroll->refresh();
    $entry = JournalEntry::where('reference_type', 'payroll')->where('reference_id', $payroll->id)->with('lines')->first();
    check('paid in full', (int) $payroll->status === 1 && abs((float) $payroll->net_salary - 120000) < 0.01);
    check('the entry is the pay and nothing else', $entry && $entry->lines->count() === 2 && abs($entry->lines->sum('debit') - 120000) < 0.01 && abs($entry->lines->sum('credit') - 120000) < 0.01);
    check('no tax is itemised for the declarations', $payroll->taxLines()->count() === 0);
    $slip = $call('GET', "/admin/staff/payroll-print/{$payroll->id}");
    check('the payslip opens and shows 120,000 net', $slip->getStatusCode() === 200 && str_contains($slip->getContent(), '120,000') && !str_contains($slip->getContent(), 'National Social Insurance'));

    echo "\nSwitched back on\n";
    check('new hourly payrolls are taxed again', $calc($hourly, $hours)['tax'] === $on['tax']);
    check('one saved with tax still itemises it', app(PayrollTaxBreakdownService::class)->record($taxed->fresh())['reconciled'] && $taxed->taxLines()->count() > 0);

    echo "\nThe staff tax report\n";
    $report = fn () => $call('GET', '/admin/staff/tax-report');
    $count = fn () => collect($report()->original->getData()['staff_rows'] ?? [])->count();
    $with = $count();
    $save(['tax_hourly_staff' => 0]);
    $without = $count();
    $n = User::where('status', 1)->where('salary_type', 2)->where('basic_salary', '>', 0)->count();
    check('leaves hourly staff out only while tax is off', $report()->getStatusCode() === 200 && $with - $without === $n && $n > 0, "$with / $without / $n");
} catch (\Throwable $e) {
    check('the suite ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    PayrollSetting::flush();
}

echo "\npassed $passed, failed $failed\n";
exit($failed ? 1 : 0);
