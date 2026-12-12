<?php

/**
 * Paying staff by the hour from their claim forms, end to end:
 *
 *   - the hourly rate card: adding, refusing bad or duplicate rates,
 *     changing, switching off, deleting, and "which rate applies?";
 *   - which rate a line gets: the staff member's own card rate, then the
 *     rate on the staff record, then the school's rates (most specific
 *     first: programme, level, year of study, activity), start dates, and a
 *     rate typed on the line;
 *   - the payroll screen: hour lines, the live preview, the problems that
 *     stop a payroll, saving, generating again, the claim form reference;
 *   - salaried staff paid extra hours on top of their salary;
 *   - bulk generating (hours from the attendance register, or skipped);
 *   - the payslip (screen and PDF), paying and posting, the hours report and
 *     its CSV, the warning threshold, and who may open what.
 *
 * Expected figures are worked out here from the rates this script sets and
 * the tax breakdown service, not read back from the calculator.
 *
 * Everything runs inside one transaction that is rolled back.
 *
 *   php scripts/payroll_hours_test.php [https://staff.example.org]
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\HourlyRate;
use App\Models\JournalEntry;
use App\Models\Payroll;
use App\Models\PayrollHourLine;
use App\Models\PayrollSetting;
use App\Models\StaffBankAccount;
use App\Services\HourlyRateResolver;
use App\Services\PayrollTaxBreakdownService;
use App\Services\PayslipService;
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

function section(string $title): void
{
    echo "\n$title\n";
}

$host = $argv[1] ?? 'http://localhost';

// Nothing leaves the building: mail is kept in memory.
config(['mail.default' => 'array', 'queue.default' => 'sync']);

app('session.store')->start();
$admin = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();
Auth::guard('web')->login($admin);

$call = function (string $method, string $path, array $data = []) use ($kernel, $host) {
    if ($method !== 'GET') {
        $data['_token'] = csrf_token();
        $data['reviewed'] = $data['reviewed'] ?? 1;
    }
    $request = Request::create(rtrim($host, '/') . $path, $method, $data);
    $request->setLaravelSession(app('session.store'));
    $request->headers->set('referer', rtrim($host, '/') . '/admin/staff/payroll');

    return $kernel->handle($request);
};

$flash = function () {
    $all = app('flasher.storage_manager')->all();
    app('flasher.storage_manager')->clear();

    return implode(' | ', array_map(fn ($e) => $e->getType() . ': ' . $e->getMessage(), $all));
};

$input = function (string $html, string $name): ?string {
    if (preg_match('/<input\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*\bvalue="([^"]*)"/', $html, $m)) {
        return html_entity_decode($m[1]);
    }

    return null;
};

$close = fn ($a, $b, $tol = 0.01) => abs((float) $a - (float) $b) <= $tol;
$m = fn ($n) => number_format((float) $n, 2);

$logFile = storage_path('logs/laravel-' . date('Y-m-d') . '.log');
$logBefore = is_file($logFile) ? filesize($logFile) : 0;

DB::beginTransaction();

try {
    $nov = '2026-11-01';
    $novDate = Carbon::parse($nov);
    $breakdown = app(PayrollTaxBreakdownService::class);
    PayrollSetting::flush();
    PayrollSetting::current()->update(['require_approval' => false, 'hours_warning_threshold' => 120]);
    PayrollSetting::flush();

    // --- Fixtures --------------------------------------------------------------
    $dept = App\Models\Department::create(['title' => 'Hours Test', 'slug' => 'hours-test-' . uniqid(), 'status' => 1]);
    $template = App\User::where('status', 1)->where('salary_type', 1)->where('basic_salary', '>', 0)
        ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Super Admin', 'Admin']))->firstOrFail();
    $n = 0;
    $make = function (string $first, int $type, float $salary) use ($template, $dept, &$n) {
        $n++;
        $u = $template->replicate();
        $u->fill(['first_name' => $first, 'last_name' => 'Hours']);
        $u->staff_id = 'HRS-' . $n;
        $u->email = strtolower($first) . '.hrs' . uniqid() . '@example.invalid';
        $u->department_id = $dept->id;
        $u->salary_type = $type;
        $u->contract_type = $type;
        $u->basic_salary = $salary;
        $u->joining_date = '2020-01-01';
        $u->ending_date = null;
        $u->photo = null;
        $u->save();
        StaffBankAccount::create(['user_id' => $u->id, 'bank_name' => 'Hrs Bank', 'account_name' => "$first Hours", 'account_number' => '111-' . $u->id, 'branch' => 'Main', 'ifsc_code' => 'HB01', 'is_default' => 1, 'status' => 1]);
        $u->exemptTaxes()->detach();

        return $u->fresh();
    };
    $H = $make('Hilda', 2, 2500);   // hourly, own rate on the staff record
    $Z = $make('Zeno', 2, 0);       // hourly, no rate on the record
    $F = $make('Fabian', 1, 200000); // salaried

    // Two courses in two HND programmes; S2 taught in exactly one year of P2.
    $pairs = DB::table('program_subject')->join('programs', 'programs.id', '=', 'program_subject.program_id')
        ->where('programs.degree_type_id', 1)->where('programs.status', 1)
        ->select('program_subject.program_id', 'program_subject.subject_id')->get();
    $resolver = new HourlyRateResolver();
    $s2 = $pairs->first(fn ($p) => $resolver->studyYear($p->subject_id, $p->program_id) !== null);
    $s1 = $pairs->first(fn ($p) => $p->program_id != $s2->program_id && $p->subject_id != $s2->subject_id);
    [$P1, $S1, $P2, $S2] = [(int) $s1->program_id, (int) $s1->subject_id, (int) $s2->program_id, (int) $s2->subject_id];
    $Y2 = $resolver->studyYear($S2, $P2);
    echo "fixtures: S1 #$S1 in P1 #$P1; S2 #$S2 in P2 #$P2 (year $Y2)\n";

    // ------------------------------------------------------------------------
    section('The hourly rate card');
    // ------------------------------------------------------------------------
    $page = $call('GET', '/admin/staff/hourly-rate');
    check('the rate card opens', $page->getStatusCode() === 200, (string) $page->getStatusCode());
    $html = $page->getContent();
    check('it lists the staff paid by the hour, with whether they can be paid', str_contains($html, 'Hilda Hours') && str_contains($html, 'Zeno Hours'));

    $add = fn (array $f) => $call('POST', '/admin/staff/hourly-rate', $f);
    $count = fn () => HourlyRate::count();
    $before = $count();

    $add(['rate' => '2,000', 'degree_type_id' => 1, 'activity' => 'lecture', 'note' => 'HND lectures']);
    $add(['rate' => 3000, 'program_id' => $P1]);
    $add(['rate' => 2200, 'degree_type_id' => 1, 'study_year' => $Y2, 'activity' => 'lecture']);
    $add(['rate' => 4000, 'user_id' => $H->id, 'program_id' => $P1]);
    $add(['rate' => 9999, 'effective_from' => '2027-01-01']);
    $flash();
    check('five rates are added', $count() === $before + 5, (string) ($count() - $before));
    $hnd = HourlyRate::where('degree_type_id', 1)->whereNull('study_year')->where('activity', 'lecture')->latest('id')->first();
    check('"2,000" is read as 2000', $hnd && $close($hnd->rate, 2000));

    $add(['rate' => 1000, 'program_id' => $P1, 'degree_type_id' => 1]);
    check('a programme and a level together are refused', $count() === $before + 5);
    $add(['rate' => 0, 'program_id' => $P2]);
    check('a rate of 0 is refused', $count() === $before + 5);
    $add(['rate' => 'abc', 'program_id' => $P2]);
    check('a rate that is not a number is refused', $count() === $before + 5);
    $add(['rate' => 3100, 'program_id' => $P1]);
    check('a second rate with the same conditions and start date is refused', $count() === $before + 5);
    $add(['rate' => 3100, 'program_id' => $P1, 'effective_from' => '2027-03-01']);
    check('the same conditions with a later start date is accepted (a rise)', $count() === $before + 6);
    $flash();

    // ------------------------------------------------------------------------
    section('Which rate applies');
    // ------------------------------------------------------------------------
    $r = fn ($u, $s, $p, $a, $month = '2026-11-01') => (new HourlyRateResolver())->resolve($u, $s, $p, $a, Carbon::parse($month));
    $x = $r($H, $S1, $P1, 'lecture');
    check('Hilda in P1: her own rate on the card (4,000)', $x['rate'] == 4000 && $x['source'] === 'card', json_encode([$x['rate'], $x['source']]));
    $x = $r($H, $S2, $P2, 'lecture');
    check('Hilda elsewhere: the rate on her staff record (2,500) beats the school\'s rates', $x['rate'] == 2500 && $x['source'] === 'staff', json_encode([$x['rate'], $x['source']]));
    $x = $r($Z, $S1, $P1, 'lecture');
    check('Zeno in P1: the programme rate (3,000)', $x['rate'] == 3000 && $x['source'] === 'card');
    $x = $r($Z, $S2, $P2, 'lecture');
    check("Zeno lecturing S2: the HND year-$Y2 lecture rate (2,200) beats the HND lecture rate", $x['rate'] == 2200, (string) $x['rate']);
    $x = $r($Z, $S2, $P2, 'invigilation');
    check('Zeno invigilating: no rate fits in November', $x['rate'] === null);
    $x = $r($Z, $S2, $P2, 'invigilation', '2027-02-01');
    check('the catch-all rate starting January 2027 applies from then', $x['rate'] == 9999);
    $x = $r($Z, $S1, $P1, 'lecture', '2027-04-01');
    check('the programme rise from March 2027 applies from then (3,100)', $x['rate'] == 3100);
    $x = $r($F, $S1, $P1, 'lecture');
    check('a salaried staff member: the card, never the monthly salary', $x['rate'] == 3000 && $x['source'] === 'card');

    $chk = $call('GET', '/admin/staff/hourly-rate?' . http_build_query(['check_staff' => $Z->id, 'check_subject' => $S2, 'check_program' => $P2, 'check_activity' => 'lecture', 'check_month' => '2026-11']))->getContent();
    $chkBox = preg_match('/id="rateCheckResult"[^>]*>(.*?)<\/div>\s*@?/s', $chk, $mm) ? trim(preg_replace('/\s+/', ' ', strip_tags($mm[1]))) : '';
    check('"Which rate applies?" answers on the page', str_contains($chkBox, format_amount(2200)), $chkBox ?: 'no result box');

    // ------------------------------------------------------------------------
    section('Hilda\'s November payroll (paid by the hour)');
    // ------------------------------------------------------------------------
    $gen = $call('GET', "/admin/staff/payroll-generate/{$H->id}/11/2026");
    $ghtml = $gen->getContent();
    check('the payroll screen opens', $gen->getStatusCode() === 200, (string) $gen->getStatusCode());
    check('it has the hours section and the claim form box', str_contains($ghtml, 'Hours taught this month') && str_contains($ghtml, 'name="claim_reference"'));
    check('with no hours it cannot be saved yet, and says why', str_contains($ghtml, 'No hours have been entered for November 2026') && preg_match('/id="btnShowConfirmModal"\s+disabled/', $ghtml) === 1);

    $lines = function (array $rows) {
        $f = ['hours_posted' => 1];
        foreach ($rows as $row) {
            $f['hour_activity'][] = $row[0];
            $f['hour_subject'][] = $row[1];
            $f['hour_program'][] = $row[2];
            $f['hour_quantity'][] = $row[3];
            $f['hour_rate'][] = $row[4] ?? '';
            $f['hour_note'][] = $row[5] ?? '';
        }

        return $f;
    };
    $preview = function ($user, array $extra) use ($call, $nov) {
        $res = $call('POST', '/admin/staff/payroll-preview', ['user_id' => $user->id, 'salary_month' => $nov] + $extra);

        return json_decode($res->getContent(), true) ?: ['problems' => ['HTTP ' . $res->getStatusCode()]];
    };

    $rows = [
        ['lecture', $S1, $P1, '10'],                 // her card rate 4,000
        ['lecture', $S2, $P2, '6'],                  // her staff rate 2,500
        ['marking', '', '', '40', '200', 'CA scripts'], // typed per script
        ['lecture', '', '', '', '', ''],             // blank row: ignored
    ];
    $c = $preview($H, $lines($rows));
    $expectEarning = 10 * 4000 + 6 * 2500 + 40 * 200;
    check('the preview prices each line: 40,000 + 15,000 + 8,000', $close($c['total_earning'] ?? 0, $expectEarning), $m($c['total_earning'] ?? 0));
    check('hours worked counts hours only, not scripts (16)', $close($c['hours_worked'] ?? 0, 16));
    check('each line says where its rate came from', array_column($c['hour_lines'] ?? [], 'rate_source') === ['card', 'staff', 'typed'], json_encode(array_column($c['hour_lines'] ?? [], 'rate_source')));
    check('lines keep their row on the screen (the blank row is skipped)', array_column($c['hour_lines'] ?? [], 'row') === [0, 1, 2]);
    check('a typed rate that differs from the one that applies is pointed out', collect($c['notes'] ?? [])->contains(fn ($n) => str_contains($n, 'the rate typed (200) differs')));
    $tax = $breakdown->forSalary($expectEarning, $novDate, $breakdown->exemptionsFor($H->id, $novDate));
    $expectTax = array_sum(array_map(fn ($l) => round($l['employee'], 2), $tax));
    check('the tax is the tax table on the hours pay', $close($c['tax'] ?? -1, $expectTax), $m($c['tax'] ?? 0) . ' vs ' . $m($expectTax));
    check('nothing stops it', empty($c['problems']), json_encode($c['problems'] ?? []));

    $bad = $preview($H, $lines([['lecture', $S1, $P1, '-2'], ['lecture', $S1, $P1, 'abc'], ['lecture', $S1, $P1, '800'], ['invigilation', $S2, $P2, '3', '0']]));
    $p = implode(' / ', $bad['problems'] ?? []);
    check('negative, non-numeric and impossible hours are refused, by line number', str_contains($p, 'Hours line 1') && str_contains($p, 'Hours line 2') && str_contains($p, 'Hours line 3: 800 hours'), $p);
    check('a typed rate of 0 is refused', str_contains($p, 'Hours line 4: the rate must be'), $p);
    check('and no "no hours" message on top of the line problems', !str_contains($p, 'No hours have been entered'));

    $noRate = $preview($Z, $lines([['invigilation', $S2, $P2, '3']]));
    check('a line no rate fits asks for the rate', str_contains(implode(' ', $noRate['problems'] ?? []), 'no rate applies to it'), json_encode($noRate['problems'] ?? []));
    $unknown = $preview($Z, $lines([['dancing', $S2, $P2, '3', '1000']]));
    check('an activity that does not exist is refused', str_contains(implode(' ', $unknown['problems'] ?? []), 'choose what the hours were for'));
    $dup = $preview($H, $lines([['lecture', $S1, $P1, '2'], ['lecture', $S1, $P1, '2']]));
    check('the same course twice is pointed out', collect($dup['notes'] ?? [])->contains(fn ($n) => str_contains($n, 'appears more than once')));
    $wrongProg = $preview($H, $lines([['lecture', $S1, $P2, '2']]));
    check('a course on a programme it is not on is pointed out', collect($wrongProg['notes'] ?? [])->contains(fn ($n) => str_contains($n, 'is not on the course list')) || DB::table('program_subject')->where(['program_id' => $P2, 'subject_id' => $S1])->exists());
    $many = $preview($H, $lines([['lecture', $S1, $P1, '130']]));
    check('more hours than the warning threshold (120) is pointed out', collect($many['notes'] ?? [])->contains(fn ($n) => str_contains($n, 'more than the 120')));

    // Save.
    $form = ['user_id' => $H->id, 'salary_month' => $nov, 'claim_reference' => 'CF-2026-11-H'] + $lines($rows);
    foreach (['basic_salary', 'total_earning', 'total_allowance', 'total_deduction', 'gross_salary', 'tax', 'employer_tax', 'net_salary'] as $k) {
        $form[$k] = $k === 'basic_salary' ? 2500 : round($c[$k]);
    }
    $call('POST', '/admin/staff/payroll', $form);
    $msg = $flash();
    $hp = Payroll::where('user_id', $H->id)->where('salary_month', $nov)->first();
    check('the payroll is saved', (bool) $hp, $msg);
    if ($hp) {
        check('with the earning, hours and claim form reference', $close($hp->total_earning, $expectEarning) && $close($hp->hours_worked, 16) && $hp->claim_reference === 'CF-2026-11-H');
        $saved = PayrollHourLine::where('payroll_id', $hp->id)->orderBy('sort')->get();
        check('three hour lines are stored with their rate and where it came from', $saved->count() === 3
            && $saved[0]->rate == 4000 && $saved[0]->rate_source === 'card' && $saved[0]->hourly_rate_id
            && $saved[1]->rate == 2500 && $saved[1]->rate_source === 'staff'
            && $saved[2]->rate == 200 && $saved[2]->rate_source === 'typed' && $saved[2]->card_rate == 2500 && $saved[2]->note === 'CA scripts', $saved->toJson());
        check('the tax is itemised and adds up', $close(DB::table('payroll_tax_lines')->where('payroll_id', $hp->id)->sum('employee_amount'), $hp->tax));
    }

    // A page left open while the figures changed underneath is refused.
    $stale = $form;
    $stale['total_earning'] = $expectEarning + 5000;
    $call('POST', '/admin/staff/payroll', $stale);
    check('a page showing other figures than the server works out is refused', str_contains($flash(), 'do not match'));

    // Opening it again.
    $again = $call('GET', "/admin/staff/payroll-generate/{$H->id}/11/2026")->getContent();
    check('opening it again shows the saved lines and the claim form', str_contains($again, 'value="CF-2026-11-H"') && str_contains($again, 'value="40"') && str_contains($again, 'value="200"') && substr_count($again, 'class="hour-row"') >= 3);
    check('its earning is the saved one', $close($input($again, 'total_earning'), $expectEarning, 1));

    // Changing the rate on the card.
    $own = HourlyRate::where('user_id', $H->id)->first();
    $call('PUT', "/admin/staff/hourly-rate/{$own->id}", ['rate' => 4500, 'user_id' => $H->id, 'program_id' => $P1]);
    $flash();
    check('a used rate\'s amount can be changed', HourlyRate::find($own->id)->rate == 4500);
    $call('PUT', "/admin/staff/hourly-rate/{$own->id}", ['rate' => 4500, 'user_id' => $H->id, 'program_id' => $P2]);
    check('but not who it applies to once used', HourlyRate::find($own->id)->program_id == $P1 && str_contains($flash(), 'cannot be changed'));
    $call('DELETE', "/admin/staff/hourly-rate/{$own->id}");
    check('a used rate cannot be deleted', HourlyRate::find($own->id) !== null && str_contains($flash(), 'cannot be deleted'));
    check('the saved payroll keeps the rate it was generated with', PayrollHourLine::where('payroll_id', $hp->id)->orderBy('sort')->first()->rate == 4000);
    $c2 = $preview($H, $lines($rows));
    check('generating it again uses the new rate (45,000 for 10 h)', $close($c2['hour_lines'][0]['amount'] ?? 0, 45000));
    $call('POST', "/admin/staff/hourly-rate/{$own->id}/toggle");
    $flash();
    $c3 = $preview($H, $lines($rows));
    check('switched off, the rate no longer applies (her staff rate instead)', ($c3['hour_lines'][0]['rate'] ?? 0) == 2500);
    $call('POST', "/admin/staff/hourly-rate/{$own->id}/toggle");
    $flash();

    // ------------------------------------------------------------------------
    section('Payslip, paying and posting');
    // ------------------------------------------------------------------------
    $slip = $call('GET', "/admin/staff/payroll-print/{$hp->id}");
    $shtml = $slip->getContent();
    check('the payslip opens', $slip->getStatusCode() === 200, (string) $slip->getStatusCode());
    check('it lists each line with its quantity and rate, and the claim form', str_contains($shtml, 'Marking scripts') && str_contains($shtml, '40 scripts') && str_contains($shtml, '10 h') && str_contains($shtml, 'Claim form: CF-2026-11-H'));
    $pdf = app(PayslipService::class)->pdf($hp->fresh());
    check('the PDF payslip is produced', str_starts_with($pdf, '%PDF'));

    $acct = StaffBankAccount::where('user_id', $H->id)->first();
    $call('POST', "/admin/staff/payroll-pay/{$hp->id}", ['pay_date' => '2026-11-30', 'payment_method' => 4, 'bank_account_id' => $acct->id]);
    $payMsg = $flash();
    $hp->refresh();
    check('the payroll is paid', (int) $hp->status === 1, $payMsg);
    $je = JournalEntry::where('reference_type', 'payroll')->where('reference_id', $hp->id)->first();
    if ($je) {
        check('and posted: the entry is the gross pay plus the employer\'s share', $close($je->total_debit, (float) $hp->gross_salary + (float) $hp->employer_tax) && $close($je->total_debit, $je->total_credit));
    } else {
        check('and posted (or the screen said why not)', str_contains($payMsg, 'No journal entry was created'), $payMsg);
    }
    $call('POST', '/admin/staff/payroll', $form);
    check('a paid payroll cannot be saved over', str_contains($flash(), 'has been paid') && PayrollHourLine::where('payroll_id', $hp->id)->count() === 3);

    // ------------------------------------------------------------------------
    section('Salaried staff with extra teaching hours');
    // ------------------------------------------------------------------------
    $fPage = $call('GET', "/admin/staff/payroll-generate/{$F->id}/11/2026")->getContent();
    check('the screen offers "Extra teaching hours", empty', str_contains($fPage, 'Extra teaching hours') && substr_count($fPage, 'class="hour-row"') === 1); // the template row only
    $fc = $preview($F, ['hours_posted' => 1]);
    check('with no extra hours the pay is the salary', $close($fc['total_earning'] ?? 0, 200000) && array_key_exists('hours_worked', $fc) && $fc['hours_worked'] === null && empty($fc['problems']), json_encode([$fc['total_earning'] ?? null, $fc['hours_worked'] ?? null, $fc['problems'] ?? null]));
    $fc = $preview($F, $lines([['lecture', $S1, $P1, '4']]));
    check('4 extra hours at the P1 rate (3,000) are added to the salary', $close($fc['total_earning'] ?? 0, 212000) && $close($fc['base_earning'] ?? 0, 200000), $m($fc['total_earning'] ?? 0));
    $fForm = ['user_id' => $F->id, 'salary_month' => $nov, 'claim_reference' => ''] + $lines([['lecture', $S1, $P1, '4']]);
    foreach (['total_earning', 'gross_salary', 'tax', 'net_salary'] as $k) {
        $fForm[$k] = round($fc[$k]);
    }
    $call('POST', '/admin/staff/payroll', $fForm);
    $flash();
    $fp = Payroll::where('user_id', $F->id)->where('salary_month', $nov)->first();
    check('it is saved with the salary and the hours', $fp && $close($fp->total_earning, 212000) && $fp->hourLines()->count() === 1 && $fp->claim_reference === null);
    $fslip = $call('GET', "/admin/staff/payroll-print/{$fp->id}")->getContent();
    check('the payslip shows the basic salary and the extra hours apart', str_contains($fslip, 'Basic Salary') && str_contains($fslip, '200,000') && str_contains($fslip, '12,000'), preg_replace('/\s+/', ' ', substr(strip_tags(substr($fslip, strpos($fslip, 'Earnings') ?: 0, 1500)), 0, 400)));

    // ------------------------------------------------------------------------
    section('Bulk generating');
    // ------------------------------------------------------------------------
    $call('POST', '/admin/staff/payroll-bulk', ['action' => 'generate', 'month' => 11, 'year' => 2026, 'users' => [$Z->id, $H->id]]);
    $flash();
    $res = session('payroll_bulk_result') ?? [];
    $skippedText = implode(' / ', $res['skipped'] ?? []);
    check('Zeno, with no hours, is skipped and told why', str_contains($skippedText, 'Zeno') && str_contains($skippedText, 'No hours have been entered'), $skippedText);
    check('Hilda, already paid, is skipped', str_contains($skippedText, 'Hilda') && str_contains($skippedText, 'already paid'));
    check('no payroll was made for Zeno', !Payroll::where('user_id', $Z->id)->exists());

    $ctx = DB::table('student_enrolls')->whereNotNull('session_id')->whereNotNull('section_id')->where('program_id', $P2)
        ->select('session_id', 'semester_id', 'section_id')->first()
        ?? DB::table('student_enrolls')->whereNotNull('session_id')->whereNotNull('section_id')->select('session_id', 'semester_id', 'section_id')->first();
    foreach ([[3, '08:00:00', '11:00:00'], [10, '13:00:00', '16:00:00'], [12, null, null]] as [$d, $a, $b]) {
        DB::table('staff_hourly_attendances')->insert([
            'user_id' => $Z->id, 'subject_id' => $S2, 'program_id' => $P2,
            'session_id' => $ctx->session_id, 'semester_id' => $ctx->semester_id, 'section_id' => $ctx->section_id,
            'date' => $novDate->copy()->addDays($d)->toDateString(), 'start_time' => $a, 'end_time' => $b, 'attendance' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $call('POST', '/admin/staff/payroll-bulk', ['action' => 'generate', 'month' => 11, 'year' => 2026, 'users' => [$Z->id]]);
    $flash();
    $zp = Payroll::where('user_id', $Z->id)->where('salary_month', $nov)->first();
    check('with hours in the attendance register, Zeno\'s payroll is generated', (bool) $zp, json_encode(session('payroll_bulk_result')));
    if ($zp) {
        $zl = $zp->hourLines()->get();
        check('from the register: 6 h of S2 in P2 at the year rate (2,200), the session without times left out', $zl->count() === 1 && $close($zl[0]->quantity, 6) && $zl[0]->rate == 2200 && $close($zp->total_earning, 13200), $zl->toJson());
    }

    // ------------------------------------------------------------------------
    section('Hours report');
    // ------------------------------------------------------------------------
    $rep = $call('GET', '/admin/staff/payroll-hours-report?from=2026-11&to=2026-11');
    $rhtml = $rep->getContent();
    check('the hours report opens', $rep->getStatusCode() === 200, (string) $rep->getStatusCode());
    check('it lists Hilda, Zeno and Fabian with their amounts', str_contains($rhtml, 'Hilda Hours') && str_contains($rhtml, 'Zeno Hours') && str_contains($rhtml, 'Fabian Hours') && str_contains($rhtml, format_amount(63000)), preg_replace('/\s+/', ' ', substr(strip_tags(substr($rhtml, strpos($rhtml, 'hoursByStaff') ?: 0, 2000)), 0, 400)));
    $paidOnly = $call('GET', '/admin/staff/payroll-hours-report?from=2026-11&to=2026-11&status=paid')->getContent();
    $paidTable = substr($paidOnly, strpos($paidOnly, 'id="hoursByStaff"') ?: 0);
    check('"paid only" leaves out the unpaid payrolls', str_contains($paidTable, 'Hilda Hours') && !str_contains($paidTable, 'Zeno Hours') && !str_contains($paidTable, 'Fabian Hours'));
    ob_start();
    $csv = $call('GET', '/admin/staff/payroll-hours-report?from=2026-11&to=2026-11&staff=' . $H->id . '&export=csv');
    $csv->sendContent();
    $csvText = ob_get_clean();
    check('the CSV has a row per line, with the claim form', substr_count(trim($csvText), "\n") === 3 && str_contains($csvText, 'CF-2026-11-H') && str_contains($csvText, 'Typed on the payroll'), substr($csvText, 0, 300));

    // ------------------------------------------------------------------------
    section('Settings and the screens around it');
    // ------------------------------------------------------------------------
    $set = $call('GET', '/admin/staff/payroll-setting')->getContent();
    check('the payroll settings page has the hours warning', str_contains($set, 'name="hours_warning_threshold"'));
    check('the payroll list opens for staff paid by the hour', $call('GET', '/admin/staff/payroll?salary_type=2&month=11&year=2026')->getStatusCode() === 200);
    check('the staff record form explains the salary for hourly staff', str_contains($call('GET', "/admin/staff/user/{$H->id}/edit")->getContent(), 'or 0 to use the hourly rate card') || str_contains($call('GET', "/admin/user/{$H->id}/edit")->getContent(), 'or 0 to use the hourly rate card'));
    $menu = $call('GET', '/admin/staff/hourly-rate')->getContent();
    check('the menu links the rate card and the hours report', str_contains($menu, '/admin/staff/hourly-rate') && str_contains($menu, '/admin/staff/payroll-hours-report'));

    // Who may open what.
    $outsider = App\User::where('status', 1)->whereNotIn('id', [$admin->id])->get()
        ->first(fn ($u) => !$u->can('payroll-setting') && !$u->can('payroll-report') && !$u->hasRole('Super Admin'));
    if ($outsider) {
        Auth::guard('web')->login($outsider);
        check('without payroll settings rights the rate card is refused', $call('GET', '/admin/staff/hourly-rate')->getStatusCode() === 403);
        check('without payroll report rights the hours report is refused', $call('GET', '/admin/staff/payroll-hours-report')->getStatusCode() === 403);
        check('and adding a rate is refused', $call('POST', '/admin/staff/hourly-rate', ['rate' => 5])->getStatusCode() === 403);
        Auth::guard('web')->login($admin);
    }

    $log = is_file($logFile) ? substr(file_get_contents($logFile), $logBefore) : '';
    $errors = array_filter(explode("\n", $log), fn ($l) => str_contains($l, '.ERROR:') && !str_contains($l, 'Payslip email failed') && !str_contains($l, 'last_seen'));
    check('nothing was logged as an error', empty($errors), implode(' / ', array_map(fn ($l) => substr($l, 0, 240), $errors)));
} catch (\Throwable $e) {
    check('the suite ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    PayrollSetting::flush();
}

check('nothing left behind', !App\User::where('staff_id', 'like', 'HRS-%')->exists() && !HourlyRate::where('note', 'HND lectures')->exists());

echo "\npayroll_hours_test: passed $passed, failed $failed\n";
exit($failed ? 1 : 0);
