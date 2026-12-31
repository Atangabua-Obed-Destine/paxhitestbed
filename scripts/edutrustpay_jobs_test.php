<?php
/**
 * The nightly reporting jobs: which months they look at, what is sent again,
 * what is never replaced by nothing, what is said when a month cannot be
 * prepared, and when it is tried again. The console is answered for here;
 * nothing is sent anywhere.
 *
 * Usage: php scripts/edutrustpay_jobs_test.php
 */

require __DIR__ . '/support/edutrustpay_school.php';

use App\Http\Controllers\Admin\EdutrustPayController;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Services\EdutrustPay\CashBook;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\LastRuns;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\ReportingMonths;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Services\EdutrustPay\SettingsResolver;
use App\Services\EdutrustPay\UpdateCheck;
use App\Support\PaymentMethod;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

school(function (EtpSchool $s) {
    $run = fn (string $command, array $arguments = []) => Artisan::call($command, $arguments);
    $night = function (array $arguments = LastRuns::NIGHTLY) use ($run) {
        $before = (int) DB::table('edutrustpay_outbox')->max('id');
        $codes = [];

        foreach (LastRuns::JOBS as $command) {
            $codes[] = $run($command, $arguments);
        }

        $queued = DB::table('edutrustpay_outbox')->where('id', '>', $before)->orderBy('id')->get(['kind', 'period', 'sequence'])
            ->map(fn ($i) => "$i->kind $i->period v$i->sequence")->all();
        $run('edutrustpay:flush', ['--only-deliver' => true]);

        return ['ok' => array_sum($codes) === 0, 'queued' => $queued];
    };
    $checkIn = function () use ($run): array {
        $run('edutrustpay:heartbeat');

        return Canonical::decode(EdutrustPayOutbox::where('kind', 'heartbeat')->firstOrFail()->payload);
    };
    $wait = fn (string $time) => Carbon::setTestNow(Carbon::now()->add($time));
    $s->console();

    echo "\n== A school that keeps no accounts here ==\n";
    $books = DB::table('journal_entries')->whereNull('deleted_at')->pluck('id');
    $put = fn (?string $away) => $books->chunk(1000)->each(fn ($ids) => DB::table('journal_entries')->whereIn('id', $ids)->update(['deleted_at' => $away]));
    $put('2019-01-01 00:00:00');
    DB::table('edutrustpay_outbox')->delete();
    check('only the months it is asked for, not the whole of two school years', [ReportingMonths::toCheck('report'), ReportingMonths::toCheck('report', 3, true)] === [['2019-05'], ['2019-03', '2019-04', '2019-05', '2019-06']], ReportingMonths::toCheck('report', 3, true));
    $bill = $s->row('fees', ['student_enroll_id' => $s->student(), 'category_id' => $s->category, 'fee_amount' => 50000, 'paid_amount' => 20000, 'pay_date' => '2019-05-09', 'payment_method' => 1, 'status' => 2, 'assign_date' => '2019-04-01', 'due_date' => '2019-04-30']);
    $none = $night();
    $april = $s->sent('report', '2019-04');
    check('its reports go without income, spending and cash, instead of nought', $none['ok'] && ! isset($april['financial']['cash'], $april['integrity']) && ! array_intersect(['ledger', 'integrity', 'payables'], $april['capabilities']), $april ?? $none);
    check('with what its students owe', $april['financial']['receivables']['total'] === '50000.00' && $s->sent('report', '2019-05')['financial']['receivables']['total'] === '30000.00', $april['financial'] ?? null);
    check('and what nobody billed yet is not nought either', ! isset($s->sent('report', '2019-03')['financial']), $s->sent('report', '2019-03')['financial'] ?? null);
    check('the page says why', str_contains(implode(' ', LastRuns::of('report')['remarks']), 'no entry in the accounts'), LastRuns::of('report')['remarks']);
    check('for every month looked at, those with one reason together', array_diff(['March 2019: No fee had been billed by then, so fees billed and collected, and the fees of the school year, are not sent. What was received by then is in the daybook.',
        'April 2019: No fee had been received by then, so fees billed and collected are not sent. What was billed is in the fees of the school year.',
        'March 2019 to May 2019: There was no entry in the accounts by then, so income, spending and cash are not sent. They go from the month of the first entry.'], $why = LastRuns::of('report')['remarks']) === [], $why);
    check('and why nothing is said of staff cost', str_contains(implode(' ', $why), 'No salary had been paid through the payroll here by 20 June 2019') && in_array('March 2019 to May 2019: No salary had been paid through the payroll here by then, so staff cost and the taxes to pay over are not sent.', $why, true), $why);
    check('a daybook goes for the month that has money in it, not an empty one for the others', EdutrustPayOutbox::where('kind', 'daybook')->pluck('period')->all() === ['2019-05'], EdutrustPayOutbox::where('kind', 'daybook')->pluck('period')->all());
    $s->entry('2019-06-03', ['cash' => 1000, 'sales' => -1000]);
    $night();
    check('from the first entry on, the accounts are sent', [$s->sent('report', '2019-06')['financial']['cash']['closing'], isset($s->sent('report', '2019-05')['financial']['cash'])] === ['1000.00', false], $s->sent('report', '2019-06')['financial']);
    DB::table('journal_entries')->where('fiscal_year_id', $s->year)->delete();
    DB::table('fees')->where('id', $bill)->delete();
    DB::table('edutrustpay_outbox')->delete();
    $put(null);

    echo "\n== Which months ==\n";
    foreach (['2018-11-05', '2018-12-06', '2019-02-07', '2019-03-08', '2019-05-09', '2019-06-10'] as $day) {
        $s->booked('incomes', 10000, $day, PaymentMethod::CASH);
    }

    check('from the first entry in the accounts to the month that ended', [ReportingMonths::toCheck('report')[0], count(ReportingMonths::toCheck('report'))] === ['2018-11', 7], ReportingMonths::toCheck('report'));
    check('and the month in progress when asked', last(ReportingMonths::toCheck('report', 3, true)) === '2019-06');
    $s->row('edutrustpay_outbox', ['kind' => 'report', 'period' => '2015-04', 'sequence' => 1, 'payload' => '{}', 'status' => 'delivered']);
    check('and any month ever sent', ReportingMonths::toCheck('report')[0] === '2015-04');
    DB::table('edutrustpay_outbox')->delete();

    echo "\n== The first night, and a night when nothing changed ==\n";
    $first = $night();
    check('every month goes once: 8 reports, 8 daybooks', $first['ok'] && count($first['queued']) === 16, $first);
    check('all were delivered', EdutrustPayOutbox::where('status', 'delivered')->count() === 16);
    check('the month in progress went as still open', $s->sent('report', '2019-06')['status'] === 'provisional');
    $s->close('2019-02');
    $night();
    check('a night when nothing changed sends nothing', ($n = $night()) === ['ok' => true, 'queued' => []], $n);

    echo "\n== What sends an old month again ==\n";
    $s->entry('2018-12-20', ['students' => 7000, 'fees' => -7000]);
    check('an entry dated back seven months: that report, and nothing else', ($n = $night()['queued']) === ['report 2018-12 v2'], $n);
    $old = EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2018-11'])->first();
    DB::table('edutrustpay_outbox')->where('id', $old->id)->update(['payload' => str_replace('"method":"cash"', '"method":"card"', $old->payload)]);
    check('a daybook sent with the wrong way of paying: that daybook', ($n = $night()['queued']) === ['daybook 2018-11 v2'], $n);
    check('and it now says cash', $s->sent('daybook', '2018-11')['lines'][0]['method'] === 'cash');
    $income = $s->booked('incomes', 4000, '2019-06-19', PaymentMethod::BANK);
    check('money today: the month in progress goes again', ($n = $night()['queued']) === ['report 2019-06 v2', 'daybook 2019-06 v2'], $n);
    check('the nightly run without --to-date leaves the month in progress alone', ! in_array('2019-06', ReportingMonths::toCheck('daybook', 3), true));

    echo "\n== What is never replaced by nothing ==\n";
    $entry = (int) DB::table('journal_entries')->where('fiscal_year_id', $s->year)->where('entry_date', '2019-05-09')->value('id');
    $s->reverse($entry, '2019-05-20');
    DB::table('incomes')->where('date', '2019-05-09')->delete();
    $night();
    check('an entry taken back empties its month\'s daybook, and that goes', $s->sent('daybook', '2019-05')['lines'] === []);

    $march = DB::table('journal_entries')->where('fiscal_year_id', $s->year)->whereBetween('entry_date', ['2019-03-01', '2019-03-31']);
    $kept = [(clone $march)->get(), DB::table('journal_entry_lines')->whereIn('journal_entry_id', (clone $march)->pluck('id'))->get(), DB::table('incomes')->where('date', '2019-03-08')->get()];
    DB::table('incomes')->where('date', '2019-03-08')->delete();
    $march->delete();
    $lost = $night();
    check('the entries of a month are gone: nothing goes for it', ! collect($lost['queued'])->contains(fn ($q) => str_contains($q, '2019-03')), $lost['queued']);
    check('the console keeps what it had', count($s->sent('daybook', '2019-03')['lines']) === 1);
    check('the job says it failed', ! $lost['ok']);
    $note = $checkIn();
    check('and the check-in says which month, in plain words', str_starts_with($note['note'], 'Alive, but this could not be prepared here: monthly report for March 2019; daybook for March 2019'), $note['note']);
    check('asked for on purpose, it goes', $run('edutrustpay:daybook', ['period' => ['2019-03'], '--allow-empty' => true]) === 0
        && EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-03'])->orderByDesc('sequence')->first()->sequence === 2);
    check('and is no longer among what could not be prepared', (LastRuns::of('daybook')['problems'] ?? null) === []);

    foreach (['journal_entries', 'journal_entry_lines', 'incomes'] as $i => $table) {
        DB::table($table)->insert($kept[$i]->map(fn ($row) => (array) $row)->all());
    }

    $wait('1 day');
    check('once the entries are back all is well', $night()['ok'] && $checkIn()['note'] === 'Alive.', LastRuns::of('report'));

    echo "\n== With the accounts lost and the records still there ==\n";
    DB::beginTransaction();
    $line = $s->row('budget_lines', ['code' => 'T1', 'name' => 'Shop (test)', 'section' => 'income', 'status' => 1]);
    $s->row('budgets', ['title' => 'Budget (test)', 'budget_code' => 'ETPT', 'is_institutional' => 1, 'fiscal_year' => '2019', 'start_date' => '2018-10-01', 'end_date' => '2019-07-31', 'total_amount' => 0]);
    $s->booked('incomes', 6000, '2019-05-14', PaymentMethod::CASH, true, $line);
    $s->entry('2018-12-15', ['bank' => 90000, 'capital' => -90000]);
    $night();
    $newest = fn () => DB::table('edutrustpay_outbox')->where('kind', '!=', 'heartbeat')->selectRaw('kind, period, MAX(sequence) as version')->groupBy('kind', 'period')->get()
        ->mapWithKeys(fn ($i) => ["$i->kind $i->period" => (int) $i->version])->all();
    $before = $newest();
    check('daybooks and budget sheets were sent', isset($before['daybook 2019-05'], $before['budget_sheet 2019-05'], $before['budget_sheet 2018-11']), array_keys($before));
    $held = DB::table('edutrustpay_outbox')->where('kind', 'report')->distinct()->orderBy('period')->pluck('period')->all();
    DB::table('journal_entries')->where('fiscal_year_id', $s->year)->delete();
    $now = Canonical::decode(Canonical::encode(app()->make(DaybookExporter::class)->document('2019-05')));
    check('they would change', ! app()->make(DaybookExporter::class)->isEmpty($now) && app()->make(DaybookExporter::class)->changed(EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-05'])->orderByDesc('sequence')->first(), $now), $now['lines']);
    $lost = $night();
    check('none of the three goes over what was sent', $newest() === $before, array_diff_assoc($newest(), $before));
    check('the jobs say that they failed, and what to do if it was meant', ! $lost['ok'] && str_contains(LastRuns::of('daybook')['problems'][0]['detail'] ?? '', 'The entries of November 2018 are no longer in the accounts')
        && str_contains(last(LastRuns::of('budget_sheet')['problems'])['detail'] ?? '', 'php artisan edutrustpay:report ' . implode(' ', $held) . ' --allow-empty'), [LastRuns::of('daybook')['problems'], LastRuns::of('budget_sheet')['problems']]);
    EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-05'])->update(['status' => EdutrustPayOutbox::PENDING]);
    $payload = EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-05'])->orderByDesc('sequence')->value('payload');
    $run('edutrustpay:daybook', ['period' => ['2019-05']]);
    check('nor over a good one that is still waiting here', EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-05'])->orderByDesc('sequence')->value('payload') === $payload);
    $run('edutrustpay:report', ['period' => $held, '--allow-empty' => true]);
    $run('edutrustpay:flush', ['--only-deliver' => true]);
    $after = $night();
    check('meant, and said once for the reports: the rest follows', $after['ok'] && in_array('budget_sheet 2019-05 v' . ($before['budget_sheet 2019-05'] + 1), $after['queued'], true), $after);
    DB::rollBack();
    $wait('1 day');
    check('and with the accounts there nothing is held back', $night() === ['ok' => true, 'queued' => []]);

    echo "\n== What the check-in counts as not getting through ==\n";
    $item = fn (string $kind, ?string $month, int $sequence, string $status) => $s->row('edutrustpay_outbox', ['kind' => $kind, 'period' => $month, 'sequence' => $sequence, 'payload' => '{}',
        'status' => $status, 'last_status_code' => $status === 'failed' ? 409 : 202, 'delivered_at' => $status === 'delivered' ? Carbon::now() : null, 'updated_at' => Carbon::now()]);
    $item('report', '2016-01', 1, 'failed');
    $item('report', '2016-01', 2, 'delivered');
    check('a refused report replaced by a later version is not a failure', [($n = $checkIn())['note'], $n['failed_reports']] === ['Alive.', 0], $n);
    $item('daybook', '2016-01', 3, 'failed');
    check('the daybook of the same month is another matter', [($n = $checkIn())['note'], $n['failed_reports']] === ['Alive, but reports are failing to deliver from this end.', 1], $n);
    check('the page and the delivery count the same one', app(OutboxService::class)->problems()->count() === 1);
    $run('edutrustpay:flush', ['--retry-failed' => true, '--only-deliver' => true]);
    check('retrying sends that one, and leaves the replaced one alone', EdutrustPayOutbox::where('status', 'failed')->pluck('kind')->all() === ['report'] && app(OutboxService::class)->problems()->isEmpty());
    EdutrustPayOutbox::where('period', '2016-01')->delete();

    echo "\n== When the console asks to slow down ==\n";
    $asked = 0;
    $s->console(function () use (&$asked) {
        return ++$asked > 2 ? Http::response(['message' => 'Too Many Attempts.'], 429) : Http::response(['status' => 'accepted'], 202);
    });
    foreach ([1, 2, 3, 4] as $n) {
        $item('daybook', '2016-0' . $n, 1, 'pending');
    }
    $result = app(OutboxService::class)->flush();
    check('two went, one waits, the last was not even tried, none failed', $result === ['attempted' => 3, 'delivered' => 2, 'deferred' => 1, 'failed' => 0], $result);
    EdutrustPayOutbox::where('period', 'like', '2016%')->delete();

    echo "\n== When something else answers in the console's place ==\n";
    $outbox = app(OutboxService::class);
    $states = fn () => EdutrustPayOutbox::where('period', 'like', '2016%')->orderBy('id')->pluck('status')->all();
    $said = fn () => EdutrustPayController::explain(EdutrustPayOutbox::where('period', '2016-01')->firstOrFail());
    $two = function () use ($item) {
        EdutrustPayOutbox::where('period', 'like', '2016%')->delete();
        $item('daybook', '2016-01', 1, 'pending');
        $item('report', '2016-02', 1, 'pending');
    };
    $others = [
        'the sign-in page of a hotspot' => Http::response('<!DOCTYPE html><html><body>Sign in to use the internet</body></html>'),
        'an empty answer' => Http::response(''),
        'another service, in JSON' => Http::response(['status' => 'ok']),
        'a word that is not of the console' => Http::response('"accepted"', 202),
    ];

    foreach ($others as $who => $answer) {
        $two();
        $s->console(fn () => $answer);
        $result = $outbox->flush();
        check("$who is no delivery: it waits, and the rest is not tried", [$result, $states()] === [['attempted' => 1, 'delivered' => 0, 'deferred' => 1, 'failed' => 0], ['pending', 'pending']], [$result, $states()]);
    }

    $two();
    $s->console(fn () => Http::response('<html><body>403 Forbidden</body></html>', 403));
    check('a web page that says no is no refusal of the console: both wait', [$outbox->flush()['deferred'], $states()] === [2, ['pending', 'pending']], $states());
    $two();
    $s->console(fn () => Http::response('<html><body>413 Request Entity Too Large</body></html>', 413));
    check('but too large stays too large', [$outbox->flush()['failed'], $states()] === [2, ['failed', 'failed']], $states());
    $two();
    $s->console(fn () => $others['another service, in JSON']);
    $outbox->flush();
    check('it says that the answer is not one of the console', str_contains($said(), 'The answer is not one the EdutrustPay console gives'), $said());
    $two();
    $s->console(fn () => $others['the sign-in page of a hotspot']);
    $outbox->flush();
    check('and for a web page, to sign in or to check the address', str_contains($said(), 'answered with a web page instead of the EdutrustPay console') && str_contains($said(), 'sign in'), $said());
    $s->console(fn () => Http::response(['status' => 'duplicate']));
    $wait('1 hour');
    check('signed in, both go; what the console already had counts as delivered', $outbox->flush()['delivered'] === 2 && $states() === ['delivered', 'delivered'], $states());

    $s->console(fn () => $others['the sign-in page of a hotspot']);
    $run('edutrustpay:heartbeat', ['--send' => true]);
    check('a check-in answered by such a page waits too', EdutrustPayOutbox::where('kind', 'heartbeat')->value('status') === 'pending');
    $s->console();
    $wait('1 hour');
    $outbox->flush();
    check('and goes at the next delivery', EdutrustPayOutbox::where('kind', 'heartbeat')->value('status') === 'delivered');

    EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-04'])->update(['last_response' => '<html>Sign in</html>', 'last_status_code' => 200]);
    $night();
    $again = EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-04'])->orderByDesc('sequence')->first();
    check('a month an older version took for delivered goes again, under the same number', [$again->last_status_code, $again->status, $again->sequence] === [202, 'delivered', 1], [$again->last_status_code, $again->status, $again->sequence]);

    echo "\n== No internet for a week ==\n";
    $week = function ($answer) use ($s, $two, $wait, $outbox) {
        $two();
        $s->console(fn () => $answer ?? throw new Illuminate\Http\Client\ConnectionException('Could not resolve host'));

        for ($hour = 0; $hour < 7 * 24; $hour++) {
            $wait('1 hour');
            $outbox->flush();
        }
    };
    $week(null);
    check('no answer at all is no refusal: both wait', [$states(), $outbox->problems()->count()] === [['pending', 'pending'], 0], [$states(), $outbox->problems()->count()]);
    check('and it says so', str_contains($said(), 'No answer from the console'), $said());
    $s->console();
    $wait('1 hour');
    $outbox->flush();
    check('with the internet back both go at the next hourly delivery', $states() === ['delivered', 'delivered'], $states());
    $week($others['the sign-in page of a hotspot']);
    check('a sign-in page all week: the same', $states() === ['pending', 'pending'], $states());
    $week(Http::response('<html><body>502 Bad Gateway</body></html>', 502));
    check('something on the way that says the console is not there: the same', $states() === ['pending', 'pending'], $states());
    $s->console(fn () => Http::response(['message' => 'Server Error'], 500));
    $wait('1 hour');
    $outbox->flush();
    $tries = EdutrustPayOutbox::where('period', 'like', '2016%')->pluck('attempts')->all();
    check('then the console itself fails on them once: the week before is not held against them', [$states(), $tries] === [['pending', 'pending'], [1, 1]], [$states(), $tries]);
    $week(Http::response(['message' => 'Server Error'], 500));
    check('the console itself fails on it, twelve times: that is shown', $states() === ['failed', 'failed'], $states());
    EdutrustPayOutbox::where('period', 'like', '2016%')->delete();
    Carbon::setTestNow('2019-06-20 12:00:00');

    echo "\n== A month prepared again while it is being sent ==\n";
    foreach (['accepted' => 202, 'no answer' => null, 'refused' => 422] as $answer => $code) {
        $s->console();
        $night();
        $has = [];     // what this console holds, by version
        $meanwhile = null; // what happens here during the request
        $s->console(function ($request) use (&$has, &$meanwhile, $code) {
            $body = $request->body();
            $version = json_decode($body, true)['sequence'] ?? 0;
            [$happens, $meanwhile] = [$meanwhile, null];

            if ($happens) {
                $happens();

                if ($code !== 202) {
                    return $code ? Http::response(['error' => 'invalid', 'message' => 'Not valid.'], $code) : throw new Illuminate\Http\Client\ConnectionException('Timed out');
                }
            }

            if (isset($has[$version]) && $has[$version] !== $body) {
                return Http::response(['error' => 'sequence_conflict', 'current_sequence' => max(array_keys($has))], 409);
            }

            $has[$version] = $body;

            return Http::response(['status' => 'accepted'], 202);
        });
        $change = function (float $amount) use ($s, $run) {
            $s->booked('incomes', $amount, '2019-06-11', PaymentMethod::CASH);
            $run('edutrustpay:daybook', ['period' => ['2019-06']]);
        };
        $newest = fn () => EdutrustPayOutbox::where(['kind' => 'daybook', 'period' => '2019-06'])->orderByDesc('sequence')->first();
        $change(1100);
        $meanwhile = fn () => $change(1200);
        $result = $outbox->flush();
        check("$answer: the new figures wait, and are not taken for sent", [$newest()->status, $newest()->last_status_code, $newest()->next_attempt_at] === ['pending', null, null], [$result, $newest()->only(['status', 'last_status_code', 'next_attempt_at', 'sequence'])]);
        $outbox->flush();
        check("$answer: the next delivery brings them to the console", $newest()->status === 'delivered' && last($has) === $newest()->payload, [array_keys($has), $newest()->only(['status', 'sequence'])]);
    }
    $s->console();

    echo "\n== A school switched off on the console ==\n";
    $off = 'This school is switched off on the console. Ask the console\'s administrator to switch it on.';
    $two();
    $s->console(fn () => Http::response(['error' => 'institution_inactive', 'message' => $off, 'contract_version' => '1.11'], 403));
    $result = $outbox->flush();
    check('what it refuses for that reason waits, and is not counted as refused', [$result, $states(), $outbox->problems()->count()] === [['attempted' => 1, 'delivered' => 0, 'deferred' => 1, 'failed' => 0], ['pending', 'pending'], 0], [$result, $states()]);
    check('it says so in the words of the console', str_contains($said(), $off) && str_contains($said(), 'goes on its own'), $said());
    $s->console(fn () => Http::response(['error' => 'institution_inactive', 'message' => 'This institution is not currently active.'], 401));
    $outbox->flush();
    check('an older console says it with the code of a wrong key, and is understood too', $states() === ['pending', 'pending'] && str_contains($said(), 'not currently active') && ! str_contains($said(), 'secret is wrong'), $said());

    for ($hour = 0; $hour < 40; $hour++) {
        $wait('1 hour');
        $outbox->flush();
    }

    check('however long that takes', $states() === ['pending', 'pending'], $states());
    $s->console();
    $wait('1 hour');
    $outbox->flush();
    check('switched on, everything goes at the next delivery', $states() === ['delivered', 'delivered'], $states());
    EdutrustPayOutbox::where('period', 'like', '2016%')->delete();

    echo "\n== A job that could not run at all, and trying again the same day ==\n";
    $broken = false;
    app()->bind(DaybookExporter::class, function ($app) use (&$broken) {
        return $broken ? throw new RuntimeException('Connection refused') : new DaybookExporter($app->make(CashBook::class));
    });
    $broken = true;
    $bad = $night();
    check('the other two did their work', ! $bad['ok'] && LastRuns::of('report')['problems'] === [] && LastRuns::of('budget_sheet')['problems'] === []);
    check('the check-in says it without the error itself', $checkIn()['note'] === 'Alive, but this could not be prepared here: daybook. It is tried again during the day.', $checkIn()['note']);
    check('not tried again at once', LastRuns::due() === []);
    $wait('1 hour');
    check('but at the next hourly delivery', array_keys($due = LastRuns::due()) === ['daybook'] && $due['daybook']['months'] === [], $due);
    $run('edutrustpay:flush');
    check('still broken: it stays known', LastRuns::of('daybook')['problems'][0]['detail'] === 'Connection refused', LastRuns::of('daybook'));
    $broken = false;
    $wait('1 hour');
    $run('edutrustpay:flush');
    check('repaired: the delivery prepared it, and nothing is said any more', LastRuns::of('daybook')['problems'] === [] && $checkIn()['note'] === 'Alive.', LastRuns::of('daybook'));

    $broken = true;
    for ($hour = 0; $hour < 10; $hour++) {
        $run('edutrustpay:flush');
        $wait('1 hour');
        $hour === 0 && $run('edutrustpay:daybook', LastRuns::NIGHTLY);
    }
    check('it is not tried more than six times in a day', LastRuns::of('daybook')['runs'] <= 6 && LastRuns::due() === [], LastRuns::of('daybook'));
    $broken = false;

    echo "\n== A night the computer was off ==\n";
    Carbon::setTestNow('2019-06-25 03:30:00');
    $night();
    Carbon::setTestNow('2019-06-26 02:00:00');
    check('before the night is over nothing is due', LastRuns::due() === [], LastRuns::due());
    Carbon::setTestNow('2019-06-26 08:00:00');
    check('in the morning all three are, with the nightly settings', array_keys($due = LastRuns::due()) === array_keys(LastRuns::JOBS) && $due['report'] === ['months' => [], 'arguments' => LastRuns::NIGHTLY], $due);
    $run('edutrustpay:flush');
    check('and the first delivery prepares them', LastRuns::due() === [] && LastRuns::of('report')['at'] === Carbon::now()->toIso8601String());

    echo "\n== A computer that is off at half past five ==\n";
    $checkIns = [];
    $s->console(function ($request) use (&$checkIns) {
        if (! str_ends_with($request->url(), '/heartbeat')) {
            return Http::response(['status' => 'accepted'], 202);
        }

        $checkIns[] = [Carbon::now()->format('j H:i'), json_decode($request->body(), true)];

        return Http::response(['status' => 'ok']);
    });
    $at = function (string $time) use ($run) {
        Carbon::setTestNow('2019-06-' . $time);
        $run('edutrustpay:flush');
    };
    $run('edutrustpay:heartbeat', ['--send' => true]);
    $at('26 14:00:00');
    $at('27 00:30:00');
    $at('27 05:30:00');
    check('one check-in the day before: none is due before six', array_column($checkIns, 0) === ['26 08:00'], array_column($checkIns, 0));
    $broken = true;
    $at('27 09:30:00');
    $at('27 10:30:00');
    check('the first delivery after makes it, once', array_column($checkIns, 0) === ['26 08:00', '27 09:30'], array_column($checkIns, 0));
    check('after what was late, so it says how that went', [last($checkIns)[1]['pending_reports'], last($checkIns)[1]['note']] === [0, 'Alive, but this could not be prepared here: daybook. It is tried again during the day.'], last($checkIns)[1]);
    $broken = false;
    Carbon::setTestNow('2019-06-28 05:30:00');
    $run('edutrustpay:heartbeat', ['--send' => true]);
    $at('28 11:30:00');
    check('on a day it was on at half past five, no second one', count($checkIns) === 3, array_column($checkIns, 0));
    array_map('unlink', glob(storage_path('app/edutrustpay-runs/check_in.json')));
    EdutrustPayOutbox::where('kind', 'heartbeat')->update(['delivered_at' => '2019-06-20 05:30:00']);
    $at('28 12:30:00');
    check('just updated, and the last check-in long ago: at the first delivery', count($checkIns) === 4, array_column($checkIns, 0));
    array_map('unlink', glob(storage_path('app/edutrustpay-runs/check_in.json')));
    EdutrustPayOutbox::where('kind', 'heartbeat')->delete();
    $at('28 13:30:00');
    check('a school just set up: not the same day', count($checkIns) === 4, array_column($checkIns, 0));

    // On in office hours only: every day at the first delivery, not an hour later each day.
    LastRuns::checkedIn();
    $checkIns = [];
    for ($day = 29; $day < 29 + 14; $day++) {
        foreach ([8, 11, 15] as $hour) {
            // A delivery starts a few seconds sooner or later each time.
            Carbon::setTestNow(Carbon::parse('2019-06-01')->addDays($day - 1)->setTime($hour, 0, ($day * 7 + $hour) % 5));
            LastRuns::checkInDue() && $run('edutrustpay:heartbeat', ['--send' => true]);
        }
    }
    check('a computer on from eight to three checks in every day at eight', array_column($checkIns, 0) === array_map(fn (int $day) => Carbon::parse('2019-06-01')->addDays($day - 1)->format('j') . ' 08:00', range(29, 42)), array_column($checkIns, 0));
    // The clock is the school's own: half past six there, half past five by Greenwich.
    $zone = date_default_timezone_get();
    date_default_timezone_set('Africa/Douala');
    Carbon::setTestNow(Carbon::parse('2019-07-13 04:30:00', 'UTC')->setTimezone('Africa/Douala'));
    $early = LastRuns::checkInDue();
    Carbon::setTestNow(Carbon::parse('2019-07-13 05:30:00', 'UTC')->setTimezone('Africa/Douala'));
    check('six by the clock of the school', ! $early && LastRuns::checkInDue());
    date_default_timezone_set($zone);
    $s->console();

    echo "\n== Jobs started without the month in progress ==\n";
    $doctorSays = function () use ($run): string {
        $run('edutrustpay:doctor');

        return Artisan::output();
    };
    $night();
    check('nothing to say when each was started with --to-date', LastRuns::leftOutThisMonth() === null && ! str_contains($doctorSays(), 'month in progress is not sent'), LastRuns::leftOutThisMonth());
    $run('edutrustpay:report', ['--months' => 3]);
    $run('edutrustpay:daybook', ['--months' => 3]);
    check('it is said which were not', str_contains((string) LastRuns::leftOutThisMonth(), 'without --to-date: monthly report, daybook. Add'), LastRuns::leftOutThisMonth());
    check('and the doctor says it', str_contains($text = $doctorSays(), 'The month in progress is not sent. Only months that have ended'), $text);
    $run('edutrustpay:report', ['period' => ['2019-05']]);
    check('a run of one month by hand changes nothing about it', str_contains((string) LastRuns::leftOutThisMonth(), 'monthly report, daybook'), LastRuns::leftOutThisMonth());

    echo "\n== Is the scheduler running? ==\n";
    Carbon::setTestNow('2019-06-26 10:00:00');
    $forget = fn () => array_map(fn ($path) => @unlink($path), [SchedulerPulse::path(), SchedulerPulse::path() . '-jobs']);
    $forget();
    check('never seen: not set up', SchedulerPulse::state() === 'never');
    foreach (LastRuns::JOBS as $command) {
        $run($command, LastRuns::NIGHTLY);
    }
    $run('edutrustpay:heartbeat');
    check('the jobs run once by hand: nothing starts them here', SchedulerPulse::state() === 'never', SchedulerPulse::reporting());
    $run('edutrustpay:flush');
    check('a delivery too, by hand or not: not known yet', SchedulerPulse::state() === 'once', SchedulerPulse::reporting());
    $wait('20 minutes');
    $run('edutrustpay:flush');
    check('tried again: still not known', SchedulerPulse::state() === 'once');
    $wait('5 hours');
    check('and hours later: not set up', SchedulerPulse::state() === 'never');
    $run('edutrustpay:flush');
    $wait('1 hour');
    $run('edutrustpay:flush');
    check('Windows tasks that run each job directly, an hour later again: running', SchedulerPulse::reporting()['state'] === 'running' && SchedulerPulse::reporting()['by'] === 'jobs', SchedulerPulse::reporting());
    $wait('4 hours');
    check('no delivery for four hours: stopped', SchedulerPulse::state() === 'stopped');
    $wait('12 hours');
    $run('edutrustpay:flush');
    check('the first one after a night: running, it need not prove it again', SchedulerPulse::state() === 'running');
    $forget();
    SchedulerPulse::beat();
    check('schedule:run once: not known yet', SchedulerPulse::reporting()['state'] === 'once' && SchedulerPulse::reporting()['by'] === 'scheduler');
    $wait('1 minute');
    SchedulerPulse::beat();
    check('and a minute later again: running', SchedulerPulse::state() === 'running');
    $run('edutrustpay:flush');
    $wait('30 minutes');
    check('it stopped half an hour ago: a job it started then does not hide that', SchedulerPulse::state() === 'stopped');
    file_put_contents(SchedulerPulse::path(), (string) Carbon::now()->subMinute()->getTimestamp());
    check('the mark of the version before this one still counts for the scheduler', SchedulerPulse::state() === 'running');
    $forget();
    file_put_contents(SchedulerPulse::path() . '-jobs', (string) Carbon::now()->subMinute()->getTimestamp());
    check('but for a job started on its own it could be a command run by hand', SchedulerPulse::state() === 'once');
    $forget();

    echo "\n== Test connection ==\n";
    $setting = EdutrustPaySetting::current();
    $setting->fill(['enabled' => true, 'endpoint' => 'http://console.test', 'institution_ref' => 'ref-one', 'key_id' => 'etp_test', 'secret_ciphertext' => str_repeat('s', 40)])->save();
    $asked = [];
    $test = function ($answer) use ($s, &$asked): array {
        $s->console(function ($request) use ($answer, &$asked) {
            $asked = $request->data();

            return $answer;
        });
        (new EdutrustPayController())->test(app(SettingsResolver::class));
        $setting = EdutrustPaySetting::current();

        return [$setting->last_test_ok, $setting->last_test_message];
    };
    $save = function (array $changed) use ($setting): ?bool {
        EdutrustPaySetting::current()->fill(['last_tested_at' => Carbon::now(), 'last_test_ok' => true, 'last_test_message' => 'x'])->save();
        (new EdutrustPayController())->update(Request::create('/', 'PUT', $changed + ['enabled' => 1, 'endpoint' => 'http://console.test', 'institution_ref' => 'ref-one', 'key_id' => 'etp_test']));

        return EdutrustPaySetting::current()->last_test_ok;
    };
    $whose = fn (string $ref) => ['name' => 'College of the Example', 'ref' => $ref];

    [$ok, $text] = $test(Http::response(['status' => 'ok', 'institution' => $whose('ref-one')]));
    check('it says whose key it is, by name', $ok && str_contains($text, 'Connected as College of the Example'), $text);
    check('and sent the reference it was given', ($asked['institution_ref'] ?? null) === 'ref-one', $asked);
    [$ok, $text] = $test(Http::response(['error' => 'institution_mismatch', 'message' => 'x', 'institution' => $whose('ref-two')], 422));
    check('a key of another school, refused by the console', ! $ok && str_contains($text, 'belongs to College of the Example') && str_contains($text, 'Copy the reference and the key again'), $text);
    [$ok, $text] = $test(Http::response(['status' => 'ok', 'institution' => $whose('ref-two')]));
    check('or seen here', ! $ok && str_contains($text, 'belongs to College of the Example'), $text);
    [$ok, $text] = $test(Http::response(['status' => 'ok']));
    check('an older console names nobody, and it says so', $ok && str_contains($text, 'does not say which school'), $text);
    [$ok, $text] = $test(Http::response(['error' => 'institution_inactive', 'message' => $off], 403));
    check('a school switched off: the sentence of the console', ! $ok && str_starts_with($text, $off) && ! str_contains($text, 'Unexpected'), $text);
    [$ok, $text] = $test(Http::response(['error' => 'something_else', 'message' => 'Not from this address.'], 403));
    check('any other no: its sentence too', ! $ok && str_contains($text, 'Not from this address.'), $text);
    [$ok, $text] = $test(Http::response(['error' => 'invalid_signature'], 401));
    check('a wrong key', ! $ok && str_contains($text, 'The key id or secret is wrong'), $text);
    [$ok, $text] = $test(Http::response('<html>Sign in</html>'));
    check('a sign-in page is not the console', ! $ok && str_contains($text, 'web page'), $text);
    [$ok, $text] = $test(Http::response('Service Unavailable', 503));
    check('a console that is ill', ! $ok && str_contains($text, 'HTTP 503'), $text);
    check('the last test says nothing about another reference, key or address', [$save([]), $save(['institution_ref' => 'ref-two']), $save(['institution_ref' => 'ref-two', 'key_id' => 'etp_other']), $save([])] === [true, null, null, null]);
    $doctor = function ($contract, $answer) use ($s, $run): string {
        $s->console(fn ($request) => str_ends_with($request->url(), '/contract') ? $contract : $answer);
        $run('edutrustpay:doctor');

        return Artisan::output();
    };
    $text = $doctor(Http::response(['contract_version' => ContractVersion::CURRENT]), Http::response(['error' => 'institution_mismatch', 'institution' => $whose('ref-two')], 422));
    check('the doctor says the same', str_contains($text, 'belongs to College of the Example') && ! str_contains($text, 'All checks passed'), $text);
    $text = $doctor(Http::response('<html>Sign in</html>'), Http::response('<html>Sign in</html>'));
    check('and is not taken in by a sign-in page', str_contains($text, 'does not answer as the EdutrustPay console') && str_contains($text, 'answered with a web page') && ! str_contains($text, 'All checks passed'), $text);
    $s->console();

    echo "\n== An update that was not finished ==\n";
    Carbon::setTestNow('2019-06-26 08:30:00');
    $contract = 'Run: composer reinstall edutrustpay/reporting-contract';
    $output = function (string $command, array $arguments = []) use ($run): array {
        return [$run($command, $arguments), Artisan::output()];
    };
    check('nothing to say when it was', app(UpdateCheck::class)->forgotten() === [], app(UpdateCheck::class)->forgotten());

    $old = sys_get_temp_dir() . '/etp-old-contract-' . getmypid();
    $php = $old . '/ask.php';
    @mkdir($old . '/src', 0777, true);
    copy(base_path('packages/reporting-contract/src/Money.php'), $old . '/src/Money.php');
    app()->bind(UpdateCheck::class, fn () => new UpdateCheck($old));

    foreach (LastRuns::JOBS as $command) {
        [$code, $text] = $output($command, ['period' => ['2019-05']]);
        check("an old copy of the contract: $command does its work and says what to run", $code === 0 && str_contains($text, $contract), $text);
    }

    [$code, $text] = $output('edutrustpay:doctor');
    check('the doctor says it too, and goes on to the end', $code === 1 && str_contains($text, $contract) && str_contains($text, 'problem(s) found'), $text);

    app()->bind(UpdateCheck::class, fn () => new UpdateCheck(outboxIsCurrent: false));

    foreach (LastRuns::JOBS as $command) {
        [$code, $text] = $output($command, ['period' => ['2019-05']]);
        check("a migration not run: $command does its work and says what to run", $code === 0 && str_contains($text, 'Run: php artisan migrate') && ! str_contains($text, $contract), $text);
    }

    [$code, $text] = $output('edutrustpay:doctor');
    check('and so does the doctor', $code === 1 && str_contains($text, 'Run: php artisan migrate'), $text);
    app()->bind(UpdateCheck::class, fn () => new UpdateCheck($old, false));

    // The parts not sent, asked with a contract that knows no hospitals yet.
    file_put_contents($php, '<?php namespace EdutrustPay\Contract;
        final class Capability { public static function all(): array { return ["ledger", "budget", "bank_recon"]; } }
        chdir(' . var_export(base_path(), true) . '); require "vendor/autoload.php"; $app = require "bootstrap/app.php";
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo implode(",", \App\Services\EdutrustPay\PeriodReportBuilder::notSent());');
    $answer = shell_exec('"' . PHP_BINARY . '" "' . $php . '" 2>&1');
    check('the page can list what is not sent with an old copy', $answer === 'budget,bank_recon', $answer);

    $locked = collect(json_decode(file_get_contents(base_path('composer.lock')), true)['packages'])->firstWhere('name', 'edutrustpay/reporting-contract');
    $shipped = json_decode(file_get_contents(base_path('packages/reporting-contract/composer.json')), true);
    check('the contract has a version, the same in composer.lock, so composer install renews it', isset($shipped['version']) && $locked['version'] === $shipped['version'], [$shipped['version'] ?? null, $locked['version']]);

    echo "\n== The settings page ==\n";
    Carbon::setTestNow('2019-06-26 09:00:00');
    LastRuns::record('daybook', ['2019-03'], 0, [['month' => '2019-03', 'detail' => 'The accounts have no entry at all']], null);
    LastRuns::record('report', ['2019-04', '2019-05'], 1, [], LastRuns::NIGHTLY, ['15 000 FCFA have no way of paying recorded.']);
    LastRuns::record('budget_sheet', [], 0, [['month' => null, 'detail' => 'Connection refused']], ['--months' => 3]);
    Illuminate\Support\Facades\View::share('errors', new Illuminate\Support\ViewErrorBag());

    SchedulerPulse::jobBeat();

    if ($admin = App\User::where('is_admin', 1)->first()) {
        Illuminate\Support\Facades\Auth::guard('web')->login($admin);
        $page = preg_replace('/\s+/', ' ', strip_tags((new EdutrustPayController())->index(app(SettingsResolver::class), app(OutboxService::class))->render()));
        check('says what could not be prepared, and why', str_contains($page, 'Daybook prepared Not for March 2019, tried 1 second ago') && str_contains($page, 'March 2019: The accounts have no entry at all'), mb_substr($page, max(0, (int) strpos($page, 'Is it sending?')), 900));
        check('says it in words that can be read when no month is named', str_contains($page, 'Budget sheet prepared Could not be prepared, tried 1 second ago, and tried again during the day') && str_contains($page, 'Connection refused'), mb_substr($page, max(0, (int) strpos($page, 'Budget sheet prepared')), 200));
        check('says what went well', str_contains($page, '2 months looked at, 1 new or changed'));
        check('does not say "Running" after one delivery', str_contains($page, 'Not known yet A delivery was started 1 second ago, perhaps by hand') && ! str_contains($page, 'Running last ran'), mb_substr($page, (int) strpos($page, 'Automatic sending'), 300));
        check('says what to know about the figures', str_contains($page, '15 000 FCFA have no way of paying recorded.'));
        check('says that the month in progress is not sent, and by which job', str_contains($page, 'The month in progress is not sent') && str_contains($page, 'budget sheet. Add --to-date'), mb_substr($page, (int) strpos($page, 'Is it sending?'), 900));
        check('says what the last update still needs', str_contains($page, 'The last update of this system was not finished') && str_contains($page, $contract) && str_contains($page, 'Run: php artisan migrate'));
        check('lists no hospital parts', ! str_contains($page, 'pharmacy') && str_contains($page, 'bank recon'));
    }

    array_map('unlink', [$old . '/src/Money.php', $php]);
    rmdir($old . '/src');
    rmdir($old);
});
