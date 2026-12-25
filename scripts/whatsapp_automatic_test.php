<?php

/**
 * The WhatsApp messages the system sends by itself: who gets one, when, once
 * only, and what happens when Meta says no.
 *
 * Meta is played by Http::fake: nothing leaves this machine, and any call that
 * is not expected makes the test fail. Everything written is rolled back.
 *
 *   php scripts/whatsapp_automatic_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Application;
use App\Models\Fee;
use App\Models\FeesCategory;
use App\Models\MarksDeadline;
use App\Models\PaymentReceipt;
use App\Models\Setting;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\FeePaymentRecorder;
use App\Services\WhatsApp\Facts;
use App\Services\WhatsApp\Incoming;
use App\Services\WhatsApp\Meta;
use App\Services\WhatsApp\News;
use App\Services\WhatsApp\Outbox;
use App\Services\WhatsApp\Planner;
use App\Services\WhatsApp\Texts;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$passed = 0;
$failed = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $what" . (!$ok && $detail !== '' ? " — $detail" : '') . "\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

config(['testbed.enabled' => false, 'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array', 'whatsapp.graph' => 'https://graph.example.test']);

// Meta, for the test. $meta decides the next answers; $calls keeps what was asked.
$calls = [];
$n = 0;
$meta = null;
$good = function ($request) use (&$n) {
    $url = $request->url();
    if (str_contains($url, '/messages')) {
        return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.T' . (++$n)]]]);
    }
    if (str_contains($url, '/message_templates')) {
        return $request->method() === 'GET'
            ? Http::response(['data' => array_map(fn ($k) => ['name' => Texts::name($k), 'status' => 'APPROVED', 'category' => 'UTILITY', 'language' => 'en', 'rejected_reason' => 'NONE'], Texts::all())])
            : Http::response(['id' => '1', 'status' => 'PENDING', 'category' => 'UTILITY']);
    }

    return Http::response(['success' => true, 'display_phone_number' => '+237 6 77 00 00 00', 'verified_name' => 'Test School', 'quality_rating' => 'GREEN', 'whatsapp_business_manager_messaging_limit' => 'TIER_250']);
};
$meta = $good;
Http::preventStrayRequests();
Http::fake(function ($request) use (&$calls, &$meta) {
    $calls[] = $request;

    return $meta($request);
});
$no = fn (int $code, int $http = 400, int $sub = 0) => fn () => Http::response(['error' => ['code' => $code, 'error_subcode' => $sub, 'message' => "Meta error {$code}"]], $http);
$messages = function () use (&$calls) {
    return array_values(array_filter($calls, fn ($c) => str_contains($c->url(), '/messages')));
};

DB::beginTransaction();
try {
    foreach (['whatsapp_messages', 'whatsapp_batches', 'whatsapp_consents', 'whatsapp_accounts'] as $t) {
        DB::table($t)->delete();
    }
    $super = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();
    Auth::guard('web')->setUser($super);
    $recorder = app(FeePaymentRecorder::class);

    // Everybody else owes nothing, so the lists hold only the students made here.
    DB::table('fees')->whereIn('status', ['0', '2'])->update(['status' => '3']);

    $model = StudentEnroll::whereHas('student')->whereNotNull('session_id')->latest('id')->first();
    $made = 0;
    $student = function (string $first, ?string $phone, ?bool $agreed = true) use ($model, &$made) {
        $code = 'WAAUTO' . (++$made);
        $s = $model->student->replicate();
        $s->forceFill(['student_id' => $code, 'registration_no' => $code, 'email' => strtolower($code) . '@example.test', 'first_name' => $first, 'last_name' => 'Tests', 'phone' => $phone, 'status' => '1'])->save();
        $e = $model->replicate();
        $e->forceFill(['student_id' => $s->id, 'matricule' => $code])->save();
        Fee::where('student_enroll_id', $e->id)->delete();
        if ($agreed !== null) {
            WhatsAppConsent::answer($s, $agreed, 'portal');
        }
        $s->enrol = $e;
        $s->offsetUnset('enrol');

        return [$s->fresh(), $e];
    };
    $category = FeesCategory::where('is_first_installment', 1)->first() ?: FeesCategory::first();
    $fee = fn ($enrol, $amount, $due) => Fee::create([
        'student_enroll_id' => $enrol->id, 'category_id' => $category->id, 'fee_amount' => $amount, 'fine_amount' => 0, 'discount_amount' => 0,
        'paid_amount' => 0, 'assign_date' => today()->subMonths(3)->toDateString(), 'due_date' => $due, 'status' => '0', 'created_by' => $super->id,
    ]);
    $pay = fn (Fee $f, $amount) => $recorder->record($f->fresh(['category.discounts', 'category.fines', 'studentEnroll.student']), $amount, ['pay_date' => today()->toDateString(), 'payment_method' => 2, 'payment_account_id' => null, 'note' => null, 'user_id' => $super->id]);

    // A weekday at ten, so the hours are not in the way.
    $ten = Carbon::today()->setTime(10, 0);
    if ($ten->isSunday()) {
        $ten->addDay();
    }
    Carbon::setTestNow($ten);
    $new = function () {
        foreach ([Outbox::class, Planner::class, Facts::class, News::class] as $c) {
            app()->forgetInstance($c);
        }
        app()->forgetScopedInstances();
    };
    $run = function (?Carbon $at = null) use ($new) { $new(); return app(Outbox::class)->run($at); };
    $day = function (?Carbon $at = null) use ($new) {
        $new();
        WhatsAppAccount::current()->forceFill(['planned_on' => null])->save();

        return app(Planner::class)->day($at);
    };
    $account = fn () => WhatsAppAccount::current();
    $set = function (array $modes = [], array $settings = [], array $rest = []) use ($account) {
        $a = $account();
        $a->forceFill(['modes' => $modes + ($a->modes ?? []), 'settings' => $settings + ($a->settings ?? [])] + $rest)->save();
    };

    section('Nothing before the school chooses it');
    [$ada, $adaE] = $student('Ada', '677 11 10 01');
    $adaFee = $fee($adaE, 200000, $ten->copy()->subDays(20)->toDateString());
    check('A new school is off, and every message is off', !$account()->enabled && collect(Texts::kinds())->every(fn ($k) => $account()->mode($k) === 'off'));
    check('Parents are off, and nobody is asked', $account()->setting('parents') === false && $account()->setting('ask') === false && !WhatsAppAccount::asks());
    check('No list is made', $day() === [] && WhatsAppMessage::count() === 0);
    $set(['fee_late' => 'auto'], [], ['enabled' => true]);
    check('Switched on but not connected: still nothing', $day() === [] && WhatsAppMessage::count() === 0);
    $set([], [], ['phone_number_id' => '1000000001', 'waba_id' => '2000000002', 'access_token' => str_repeat('T', 60), 'app_secret' => str_repeat('a1', 16)]);
    check('Connected, but Meta has not approved the text: nothing', ($day()['fee_late'] ?? 0) === 0 && WhatsAppMessage::count() === 0);
    check('The keys are locked in the database', !str_contains((string) DB::table('whatsapp_accounts')->value('access_token'), 'TTTT') && $account()->token() === str_repeat('T', 60));
    check('The keys never come out with the account', !str_contains($account()->toJson(), 'TTTT') && !str_contains($account()->toJson(), 'a1a1'));

    section('Connecting');
    $r = (new Meta($account()))->check();
    check('The check reads the number and its texts', $r['ok'] && $account()->display_number === '+237 6 77 00 00 00' && collect(Texts::all())->every(fn ($k) => $account()->approved($k)), $r['words']);
    check('Meta is told to report back', collect($calls)->contains(fn ($c) => str_contains($c->url(), '/2000000002/subscribed_apps')));
    check('The key goes in the header, never in the address', collect($calls)->every(fn ($c) => $c->hasHeader('Authorization', 'Bearer ' . str_repeat('T', 60)) && !str_contains($c->url(), 'TTTT')));
    foreach (Texts::all() as $k) {
        $t = Texts::text($k);
        preg_match_all('/\{\{(\d+)\}\}/', $t, $m);
        check("Meta's rules for the text \"{$k}\"", mb_strlen($t) <= 1024 && !preg_match('/^\s*\{\{|\}\}\s*$/', $t) && !preg_match('/\}\}\s*\{\{/', $t)
            && $m[1] === array_map('strval', range(1, count(Texts::example($k)))) && preg_match('/^[a-z0-9_]+$/', Texts::name($k)) && mb_strlen(Texts::FOOTER) <= 60, $t);
    }

    section('A late fee');
    [$ben, $benE] = $student('Ben', '677 11 10 02', null);
    $fee($benE, 100000, $ten->copy()->subDays(20)->toDateString());
    [$cam, $camE] = $student('Cam', '677 11 10 03', false);
    $fee($camE, 100000, $ten->copy()->subDays(20)->toDateString());
    [$dan, $danE] = $student('Dan', '233 22 11 00');
    $fee($danE, 100000, $ten->copy()->subDays(20)->toDateString());
    [$eve, $eveE] = $student('Eve', '677 11 10 05');
    $fee($eveE, 100000, $ten->copy()->subDays(1)->toDateString());
    $set(['fee_late' => 'check']);
    $got = $day();
    $list = WhatsAppBatch::where('kind', 'fee_late')->first();
    check('Only the one who agreed is on the list', ($got['fee_late'] ?? 0) === 1 && $list && $list->messages()->count() === 1 && $list->messages()->first()->student_id === $ada->id, json_encode($got));
    $why = collect($list->left_out ?? [])->mapWithKeys(fn ($l) => [$l['name'] => $l['why']]);
    check('Those left out are named with the reason', str_contains($why['Ben Tests'] ?? '', 'not said yes') && str_contains($why['Cam Tests'] ?? '', 'Does not want') && str_contains($why['Dan Tests'] ?? '', 'No usable'), json_encode($why));
    check('One day late is too soon to call late', !isset($why['Eve Tests']) && !WhatsAppMessage::where('student_id', $eve->id)->exists());
    $m = $list->messages()->first();
    check('It says who, what, how much and when', str_contains($m->body, 'Hello Ada Tests') && str_contains($m->body, $category->title) && str_contains($m->body, App\Services\Activity\StudentActivity::money($recorder->outstanding($adaFee->fresh()))) && str_contains($m->body, $ten->copy()->subDays(20)->format('d M Y')) && str_contains($m->body, 'STOP'), $m->body);
    $calls = [];
    $run();
    check('Nothing goes before the list is let go', $messages() === [] && $m->fresh()->status === 'check');
    check('Making the list again the same day adds nobody twice', ($day()['fee_late'] ?? 0) === 0 && WhatsAppMessage::where('kind', 'fee_late')->count() === 1);

    section('Letting a list go');
    WhatsAppMessage::where('id', $m->id)->update(['status' => 'waiting']);
    $list->update(['status' => 'sent']);
    $night = $ten->copy()->setTime(21, 0);
    check('Not at night', $run($night)['sent'] === 0 && $messages() === []);
    $sunday = $ten->copy()->next(Carbon::SUNDAY)->setTime(10, 0);
    check('Not on a Sunday', str_contains((string) $run($sunday)['why'], 'Sunday') && $messages() === []);
    $done = $run();
    $sent = $messages();
    $body = $sent ? $sent[0]->data() : [];
    check('In the morning it goes, once', $done['sent'] === 1 && count($sent) === 1 && $run()['sent'] === 0 && count($messages()) === 1, json_encode($done));
    check('To the right phone, with the approved text and its values', ($body['to'] ?? '') === '237677111001' && ($body['template']['name'] ?? '') === Texts::name('fee_late') && count($body['template']['components'][0]['parameters'] ?? []) === count(Texts::example('fee_late')), json_encode($body));
    $m->refresh();
    check('It is written down as sent, with Meta\'s number', $m->status === 'sent' && $m->wamid === 'wamid.T' . $n && $m->sent_at);

    section('Late again: every so often, and not for ever');
    $at = fn ($d) => $ten->copy()->addDays($d);
    $late = function (int $d) use ($at, $day) {
        $when = $at($d)->isSunday() ? $at($d)->addDay() : $at($d);
        Carbon::setTestNow($when);
        $before = WhatsAppMessage::where('kind', 'fee_late')->where('to_parent', false)->count();
        $day();

        return WhatsAppMessage::where('kind', 'fee_late')->where('to_parent', false)->count() - $before;
    };
    WhatsAppConsent::where('person_id', $eve->id)->update(['agreed' => false]);
    $set(['fee_late' => 'auto']);
    check('Not the next day, nor after ten days', $late(1) === 0 && $late(10) === 0);
    check('Again after two weeks', $late(15) === 1);
    check('A third time two weeks later, then never again', $late(31) === 1 && $late(47) === 0 && $late(90) === 0);
    Carbon::setTestNow($ten);
    WhatsAppConsent::where('person_id', $eve->id)->update(['agreed' => true]);
    WhatsAppMessage::where('status', 'waiting')->delete();

    section('Paid between the list and the sending');
    [$fay, $fayE] = $student('Fay', '677 11 10 06');
    $fayFee = $fee($fayE, 60000, $ten->copy()->subDays(9)->toDateString());
    $day();
    $m = WhatsAppMessage::where('student_id', $fay->id)->first();
    check('She is in the line', $m && $m->status === 'waiting');
    $pay($fayFee, 60000 + max(0, $recorder->outstanding($fayFee->fresh()) - 60000));
    $calls = [];
    $run();
    check('She is left out, and not asked for money she has paid', $m->fresh()->status === 'skipped' && str_contains($m->fresh()->error, 'Paid in the meantime') && $messages() === [], $m->fresh()->status . ' ' . $m->fresh()->error);

    section('A receipt sent but not checked yet');
    [$gus, $gusE] = $student('Gus', '677 11 10 07');
    $gusFee = $fee($gusE, 60000, $ten->copy()->subDays(9)->toDateString());
    $slip = PaymentReceipt::create(['fee_id' => $gusFee->id, 'student_id' => $gus->id, 'payment_reference' => 'WAAUTO-1', 'payment_date' => today(), 'amount' => 60000, 'payment_method' => 3, 'verification_status' => 'pending']);
    $day();
    check('No reminder while the bursary has not looked at it', !WhatsAppMessage::where('student_id', $gus->id)->exists());
    $slip->delete();

    section('A fee due soon');
    $set(['fee_late' => 'off', 'fee_due' => 'auto']);
    [$hal, $halE] = $student('Hal', '677 11 10 08');
    $base = $ten->copy()->next(Carbon::MONDAY)->setTime(10, 0);       // so no reminder day is a Sunday
    $due = $base->copy()->addDays(8);                                   // Tuesday week
    $halFee = $fee($halE, 90000, $due->toDateString());
    $soon = function (Carbon $d) use ($hal, $day) { Carbon::setTestNow($d); $day(); return WhatsAppMessage::where('kind', 'fee_due')->where('student_id', $hal->id)->count(); };
    check('Eight days before: nothing yet', $soon($base->copy()) === 0);
    check('Seven days before: the first', $soon($base->copy()->addDay()) === 1);
    check('Six to two days before: no more', $soon($base->copy()->addDays(2)) === 1 && $soon($base->copy()->addDays(5)) === 1);
    check('The day before: the second', $soon($base->copy()->addDays(7)) === 2);
    check('On the day itself: no third', $soon($base->copy()->addDays(8)) === 2);
    $halFee->update(['due_date' => $due->copy()->addDays(30)->toDateString()]);
    Carbon::setTestNow($base->copy()->addDays(8)->setTime(11, 0));
    $calls = [];
    $run();
    check('The date was moved before they left: neither goes', $messages() === [] && WhatsAppMessage::where('student_id', $hal->id)->where('status', 'skipped')->count() === 2, WhatsAppMessage::where('student_id', $hal->id)->pluck('status')->implode(','));
    Carbon::setTestNow($ten);
    $set(['fee_due' => 'off']);

    section('A payment received');
    $set(['paid' => 'auto', 'refused' => 'auto']);
    $new();
    WhatsAppMessage::where('status', 'waiting')->delete();
    [$ida, $idaE] = $student('Ida', '677 11 10 09');
    $idaFee = $fee($idaE, 150000, $ten->copy()->addDays(40)->toDateString());
    $pay($idaFee, 50000);
    check('Noted while the page works, not before it is done', !WhatsAppMessage::where('student_id', $ida->id)->exists());
    check('One message for it', app(News::class)->tell() === 1 && WhatsAppMessage::where('student_id', $ida->id)->where('kind', 'paid')->count() === 1);
    $m = WhatsAppMessage::where('student_id', $ida->id)->first();
    check('It waits five minutes, so a slip can still be undone', $m->send_after->equalTo($ten->copy()->addMinutes(News::WAIT_MINUTES)));
    check('It says how much came and what is left', str_contains($m->body, App\Services\Activity\StudentActivity::money(50000)) && str_contains($m->body, App\Services\Activity\StudentActivity::money($recorder->outstanding($idaFee->fresh()))), $m->body);
    $calls = [];
    $run();
    check('Not in those five minutes', $messages() === []);
    $run($ten->copy()->addMinutes(6));
    check('After them', count($messages()) === 1 && $m->fresh()->status === 'sent');
    $receipt = PaymentReceipt::where('fee_id', $idaFee->id)->where('verification_status', 'approved')->latest('id')->first();
    $receipt->touch();
    $receipt->update(['verification_note' => 'looked at again']);
    check('Touching the payment later tells nobody again', app(News::class)->tell() === 0);

    $pay($idaFee, 20000);
    app(News::class)->tell();
    $m = WhatsAppMessage::where('student_id', $ida->id)->latest('id')->first();
    PaymentReceipt::where('fee_id', $idaFee->id)->latest('id')->first()->update(['verification_status' => 'reversed']);
    $calls = [];
    $run($ten->copy()->addMinutes(6));
    check('Undone within the five minutes: no thank-you for it', $m->fresh()->status === 'skipped' && $messages() === [], $m->fresh()->status);
    [$jo, $joE] = $student('Jo', '677 11 10 10', null);
    $pay($fee($joE, 50000, $ten->copy()->addDays(40)->toDateString()), 50000);
    check('No message to somebody who never agreed, even about their own payment', app(News::class)->tell() === 0 && !WhatsAppMessage::where('student_id', $jo->id)->exists());

    section('An instalment of a payment plan, and one payment over several fees');
    $new();
    [$kay, $kayE] = $student('Kay', '677 11 10 40');
    $kayFee = $fee($kayE, 100000, $ten->copy()->addDays(40)->toDateString());
    $plan = App\Models\PaymentPlan::create(['student_id' => $kay->id, 'fee_id' => $kayFee->id, 'total_amount' => 100000, 'installments_count' => 2, 'late_fee_percentage' => 0, 'grace_period_days' => 7, 'created_by' => $super->id, 'approved_by' => $super->id, 'approved_at' => now(), 'status' => 'active']);
    foreach ([1, 2] as $i) {
        App\Models\PaymentPlanInstallment::create(['payment_plan_id' => $plan->id, 'installment_number' => $i, 'amount' => 50000, 'due_date' => $ten->copy()->addMonths($i)->toDateString(), 'grace_period_ends' => $ten->copy()->addMonths($i)->addDays(7)->toDateString(), 'status' => 'pending']);
    }
    $kayFee->update(['payment_plan_id' => $plan->id]);
    $plan->fresh('installments')->installments->first()->recordPayment(50000, ['payment_method' => 1, 'payment_date' => today()->toDateString(), 'paid_by_type' => 'App\User', 'paid_by_id' => $super->id]);
    $told = app(News::class)->tell();
    $m = WhatsAppMessage::where('student_id', $kay->id)->where('kind', 'paid')->get();
    check('One message, with the amount and what is left', $told === 1 && $m->count() === 1 && substr_count($m[0]->body, App\Services\Activity\StudentActivity::money(50000)) === 2, (string) optional($m->first())->body);
    [$liv, $livE] = $student('Liv', '677 11 10 41');
    $group = 'WAAUTO-GROUP';
    foreach ([30000, 45000] as $i => $amount) {
        $f = $fee($livE, $amount, $ten->copy()->addDays(40)->toDateString());
        PaymentReceipt::create(['fee_id' => $f->id, 'student_id' => $liv->id, 'payment_reference' => "WAAUTO-G{$i}", 'payment_group' => $group, 'payment_date' => today(), 'amount' => $amount, 'payment_method' => 2, 'verification_status' => 'approved']);
    }
    $told = app(News::class)->tell();
    $m = WhatsAppMessage::where('student_id', $liv->id)->where('kind', 'paid')->get();
    check('Money handed over once is one message, with the whole amount', $told === 1 && $m->count() === 1 && str_contains($m[0]->body, App\Services\Activity\StudentActivity::money(75000)), (string) optional($m->first())->body);

    section('A receipt refused');
    $slip = PaymentReceipt::create(['fee_id' => $idaFee->id, 'student_id' => $ida->id, 'payment_reference' => 'WAAUTO-2', 'payment_date' => today(), 'amount' => 40000, 'payment_method' => 3, 'verification_status' => 'pending']);
    $a = app(App\Services\PaymentReceiptDecision::class)->reject('fee', $slip->id, "The picture\n\n   cannot be read.");
    $new2 = app(News::class)->tell();
    $m = WhatsAppMessage::where('student_id', $ida->id)->where('kind', 'refused')->first();
    check('The student is told, with the reason on one line', $a['ok'] && $new2 === 1 && $m && str_contains($m->body, 'The picture cannot be read.'), json_encode($a) . ' ' . optional($m)->body);
    $calls = [];
    $run($ten->copy()->addMinutes(6));
    $values = array_column($messages()[0]->data()['template']['components'][0]['parameters'] ?? [], 'text');
    check('No value has a new line, a tab or four spaces: Meta refuses those', $values && !collect($values)->contains(fn ($v) => preg_match('/[\n\t]| {4}/', $v) || $v === ''), json_encode($values));

    section('When Meta says no');
    $make = function (string $first, string $phone) use ($student, $fee, $ten, $new) {
        [$s, $e] = $student($first, $phone);
        $f = $fee($e, 50000, $ten->copy()->subDays(9)->toDateString());
        $new();
        $m = app(Outbox::class)->prepare('fee_late', $s, ['subject' => $s->id, 'once' => 'test:' . $s->id]);

        return $m instanceof WhatsAppMessage ? $m : throw new RuntimeException('not prepared: ' . json_encode($m));
    };
    $set(['fee_late' => 'auto']);
    WhatsAppMessage::where('status', 'waiting')->delete();
    $x1 = $make('Kim', '677 11 10 11');
    $x2 = $make('Lea', '677 11 10 12');
    $meta = $no(131042);
    $calls = [];
    $r = $run();
    check('No bank card: everything stops after the first try', count($messages()) === 1 && $account()->problem_code === '131042' && str_contains($r['why'], 'bank card'), json_encode($r));
    check('Both are still in the line', $x1->fresh()->status === 'waiting' && $x2->fresh()->status === 'waiting' && $x1->fresh()->tries === 0);
    $run();
    check('And nothing is tried again by itself', count($messages()) === 1);
    $meta = $good;
    check('Put right and checked, both go', (new Meta($account()))->check()['ok'] && $run()['sent'] === 2 && $x1->fresh()->status === 'sent' && $x1->fresh()->error === null);

    $x = $make('Max', '677 11 10 13');
    $meta = $no(190, 401);
    $run();
    check('A token that is no good: stops, and says to make a new one', str_contains((string) $account()->problem, 'access token') && $x->fresh()->status === 'waiting');
    $meta = $good;
    (new Meta($account()))->check();
    $meta = $no(131026);
    $y = $make('Ned', '677 11 10 14');
    $r = $run();
    check('A number without WhatsApp: that one fails, the others are tried', $r['failed'] === 2 && $x->fresh()->status === 'failed' && $y->fresh()->status === 'failed' && !$account()->problem_code && str_contains($y->fresh()->error, 'does not have WhatsApp'));
    $x = $make('Ola', '677 11 10 15');
    $meta = $no(130429, 429);
    $run();
    $x->refresh();
    check('Too busy: tried again in five minutes', $x->status === 'waiting' && $x->tries === 1 && $x->send_after->gt(now()->addMinutes(4)));
    $meta = $good;
    check('Not before', $run()['sent'] === 0);
    check('Then it goes', $run(now()->addMinutes(6))['sent'] === 1 && $x->fresh()->status === 'sent');
    $x = $make('Pam', '677 11 10 16');
    $meta = function () { throw new ConnectionException('cURL error 28: Operation timed out after 25001 milliseconds with 0 bytes received'); };
    $run();
    check('No answer from Meta: said to be unsure', $x->fresh()->status === 'unsure');
    $meta = $good;
    $calls = [];
    $run(now()->addHours(2));
    check('And never sent a second time by itself', $messages() === [] && $x->fresh()->status === 'unsure');
    $x = $make('Quin', '677 11 10 17');
    $meta = function () { throw new ConnectionException('cURL error 6: Could not resolve host: graph.example.test'); };
    $run();
    check('The line is down before anything left: tried again later', $x->fresh()->status === 'waiting' && $x->fresh()->tries === 1);
    $x->fresh()->delete();
    $x = $make('Ray', '677 11 10 18');
    $meta = $no(132015);
    $run();
    check('Meta paused the text: that kind stops, the rest goes on', $x->fresh()->status === 'failed' && !$account()->approved('fee_late') && $account()->approved('paid') && !$account()->problem_code);
    $meta = $good;
    (new Meta($account()))->check();
    $x = $make('Sue', '677 11 10 19');
    WhatsAppMessage::where('id', $x->id)->update(['status' => 'sending', 'updated_at' => now()->subMinutes(11)]);
    $calls = [];
    $run();
    check('The power went while sending: unsure, not sent again', $x->fresh()->status === 'unsure' && $messages() === []);
    $x = $make('Tom', '677 11 10 20');
    WhatsAppMessage::where('id', $x->id)->update(['created_at' => now()->subDays(4)]);
    $run();
    check('Waited four days: too old to be of use', $x->fresh()->status === 'skipped');
    check('A wrong account number stops everything; one badly made message does not', Meta::what('100', 33) === 'stop' && Meta::what('100') === 'person');

    section('Meta\'s limit of people a day');
    $set([], [], ['limit_tier' => 'TIER_250']);
    check('Read from Meta: 250, 2000, 10K, none', $account()->dailyLimit() === 250 && (function () { $a = new WhatsAppAccount(['limit_tier' => 'TIER_2K']); $b = new WhatsAppAccount(['limit_tier' => 'TIER_10K']); $c = new WhatsAppAccount(['limit_tier' => 'TIER_UNLIMITED']); return $a->dailyLimit() === 2000 && $b->dailyLimit() === 10000 && $c->dailyLimit() === PHP_INT_MAX && (new WhatsAppAccount())->dailyLimit() === 250; })());
    $new();
    $reached = count(app(Outbox::class)->reachedToday());
    $set([], [], ['limit_tier' => 'TIER_' . ($reached + 1)]);
    $x1 = $make('Una', '677 11 10 21');
    $x2 = $make('Val', '677 11 10 22');
    $r = $run();
    check('One place left: one goes, the other waits for tomorrow', $r['sent'] === 1 && $r['left'] === 1 && str_contains($r['why'], 'tomorrow') && $x2->fresh()->status === 'waiting', json_encode($r));
    $set([], [], ['limit_tier' => 'TIER_250']);
    $run();

    section('Somebody writes STOP');
    $hook = function (array $value, string $field = 'messages', ?string $secret = null) {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2000000002', 'changes' => [['field' => $field, 'value' => $value]]]]]);
        app()->forgetInstance('request');
        $request = Request::create('http://localhost/whatsapp/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, $secret ?? str_repeat('a1', 16))], $raw);

        return app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    };
    $write = fn (string $from, string $text, string $id) => $hook(['messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]]]);
    $before = WhatsAppMessage::where('direction', 'in')->count();
    check('An unsigned or wrongly signed call is refused and changes nothing', $hook(['messages' => []], 'messages', 'wrong')->getStatusCode() === 403 && WhatsAppMessage::where('direction', 'in')->count() === $before);
    $una = $x1->student;
    $r = $write('237677111021', ' stop. ', 'wamid.in1');
    check('She gets nothing more', $r->getStatusCode() === 200 && WhatsAppConsent::of($una)->agreed === false && WhatsAppConsent::of($una)->how === 'reply', (string) $r->getStatusCode());
    $new();
    check('Not even about her own payment', is_string(app(Outbox::class)->prepare('fee_late', $una->fresh(), ['subject' => $una->id, 'once' => 'after-stop'])));
    check('The office has nothing to answer', WhatsAppMessage::where('wamid', 'wamid.in1')->whereNotNull('seen_at')->exists());
    $write('237677111021', 'START', 'wamid.in2');
    check('START brings the messages back', WhatsAppConsent::of($una->fresh())->agreed === true);
    $write('237677111022', 'Good morning, I already paid at the bank', 'wamid.in3');
    $write('237677111022', 'Good morning, I already paid at the bank', 'wamid.in3');
    $reply = WhatsAppMessage::where('wamid', 'wamid.in3')->get();
    check('A real answer is kept once, with the student\'s name, for the office', $reply->count() === 1 && $reply[0]->personName() === 'Val Tests' && $reply[0]->seen_at === null && WhatsAppConsent::of($x2->student)->agreed === true);
    $write('237699999999', 'Who is this?', 'wamid.in4');
    check('From a number nobody knows: kept, without a name', WhatsAppMessage::where('wamid', 'wamid.in4')->first()->personName() === '');

    section('What became of a message');
    $status = fn (string $wamid, string $s, array $more = []) => $hook(['statuses' => [['id' => $wamid, 'status' => $s, 'timestamp' => (string) now()->timestamp, 'recipient_id' => '1'] + $more]]);
    $w = $x1->fresh()->wamid;
    $status($w, 'read');
    $status($w, 'delivered');
    $status($w, 'sent');
    check('"Read" is not undone by an earlier "arrived" coming late', $x1->fresh()->status === 'read' && $x1->fresh()->delivered_at && $x1->fresh()->read_at);
    $status($w, 'failed', ['errors' => [['code' => 131026]]]);
    check('Nor by a "failed" about a message that was read', $x1->fresh()->status === 'read');
    $w = $x2->fresh()->wamid;
    $status($w, 'failed', ['errors' => [['code' => 131026, 'title' => 'Undeliverable']]]);
    check('Failed later: said, with the reason', $x2->fresh()->status === 'failed' && str_contains($x2->fresh()->error, 'WhatsApp'));
    $hook(['event' => 'REJECTED', 'message_template_name' => Texts::name('results'), 'reason' => 'INVALID_FORMAT'], 'message_template_status_update');
    check('Meta refuses a text: that kind stops, with the reason', !$account()->approved('results') && $account()->template('results')['reason'] === 'INVALID_FORMAT');
    (new Meta($account()))->check();

    $get = function (string $word) {
        app()->forgetInstance('request');

        return app(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create('http://localhost/whatsapp/webhook?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=' . urlencode($word), 'GET'));
    };
    $r = $get($account()->verify_token);
    check('Meta\'s first call gets its number back', $r->getStatusCode() === 200 && $r->getContent() === '12345' && !$r->headers->getCookies() && $account()->webhook_verified_at);
    check('With another word it gets nothing', $get('guess')->getStatusCode() === 403 && $get('')->getStatusCode() === 403);

    section('Parents');
    [$wen, $wenE] = $student('Wen', '677 11 10 23');
    DB::table('student_relatives')->insert(['student_id' => $wen->id, 'relation' => 'Father', 'name' => 'Mr Tests', 'phone' => '699 22 20 01', 'created_at' => now(), 'updated_at' => now()]);
    $fee($wenE, 50000, $ten->copy()->subDays(9)->toDateString());
    $day();
    check('Off: the parent gets nothing', WhatsAppMessage::where('student_id', $wen->id)->count() === 1);
    WhatsAppMessage::where('student_id', $wen->id)->delete();
    $set([], ['parents' => true]);
    $day();
    check('On, but the student did not agree to it: still nothing', WhatsAppMessage::where('student_id', $wen->id)->where('to_parent', true)->count() === 0);
    WhatsAppMessage::where('student_id', $wen->id)->delete();
    WhatsAppConsent::answer($wen, true, 'portal', null, true);
    $day();
    $p = WhatsAppMessage::where('student_id', $wen->id)->where('to_parent', true)->first();
    check('On and agreed: one to the parent\'s own number, about the fees', $p && $p->number === '237699222001' && str_contains($p->body, 'school fees of Wen Tests'), (string) optional($p)->body);
    $set([], ['parents' => false]);
    $calls = [];
    $run();
    check('Switched off again before it left: the parent\'s is not sent', $p->fresh()->status === 'skipped' && collect($messages())->every(fn ($c) => $c->data()['to'] !== '237699222001'));

    section('Results');
    $set(['results' => 'check', 'fee_late' => 'off']);
    $type = App\Models\ExamType::first();
    $subject = DB::table('subjects')->value('id');
    $rows = fn (Carbon $visible, array $who) => array_map(fn ($p) => ['enroll' => $p[1]->id, 'student' => $p[0]->id, 'subject' => (int) $subject, 'type' => (int) $type->id, 'visible' => $visible->copy(), 'program' => 1, 'session' => (int) $p[1]->session_id, 'semester' => (int) $p[1]->semester_id], $who);
    // Published for good is asked again at sending; here that answer is given.
    app()->bind(App\Services\Academic\ResultsAnnouncer::class, fn () => new class extends App\Services\Academic\ResultsAnnouncer {
        public static array $out = [];
        public function published(array $items): array { return self::$out; }
    });
    $fakeResults = get_class(app(App\Services\Academic\ResultsAnnouncer::class));
    $fakeResults::$out = $rows($ten, [[$wen, $wenE], [$ida, $idaE]]);
    $new();
    $made1 = app(Planner::class)->results($rows($ten, [[$wen, $wenE], [$ida, $idaE], [$jo, $joE]]), $type->title);
    $m = WhatsAppMessage::where('kind', 'results')->where('student_id', $wen->id)->first();
    check('A list for those who agreed, to be checked', $made1 === 2 && WhatsAppBatch::where('kind', 'results')->first()->status === 'check' && $m->status === 'check');
    check('It never says a mark', !preg_match('/\b\d{1,3}([.,]\d+)?\s*(\/|%|out of)/', $m->body) && str_contains($m->body, 'results are ready'), $m->body);
    check('Another course published an hour later: no second message', app(Planner::class)->results($rows($ten->copy()->addHour(), [[$wen, $wenE]]), $type->title) === 0);
    WhatsAppMessage::where('kind', 'results')->update(['status' => 'waiting']);
    $fakeResults::$out = [];
    $calls = [];
    $run($ten->copy()->addHour());
    check('Taken back before the messages left: nobody is told', $messages() === [] && $m->fresh()->status === 'skipped', $m->fresh()->status . ' ' . $m->fresh()->error);

    section('Lecturers with marks still to submit');
    $set(['results' => 'off', 'deadline' => 'auto']);
    $ca = App\Models\ExamType::where('is_final', 0)->where('status', 1)->first();
    $progress = app(App\Services\Academic\MarksProgress::class);
    $owes = null;
    foreach (App\Models\Session::orderByDesc('id')->pluck('id') as $sid) {
        foreach ([1, 2] as $half) {
            $rows1 = $progress->courses((int) $sid, $half, $ca)->where('state', '!=', App\Services\Academic\MarksProgress::DONE)->where('teacher_id', '>', 0);
            if ($rows1->isNotEmpty() && ($t1 = App\User::where('status', 1)->find($rows1->first()['teacher_id']))) {
                $owes = [$sid, $half, $t1, $rows1->where('teacher_id', $t1->id)->count()];
                break 2;
            }
        }
    }
    if ($owes) {
        [$sid, $half, $lecturer, $many] = $owes;
        MarksDeadline::query()->delete();
        $closes = $base->copy()->addDays(4)->setTime(17, 0);      // a Friday
        $deadline = MarksDeadline::create(['session_id' => $sid, 'semester_type' => $half, 'exam_type_id' => $ca->id, 'closes_at' => $closes, 'office_extra_days' => 0, 'set_by' => $super->id]);
        $lecturer->forceFill(['phone' => '677 11 10 42'])->save();
        $lect = function (Carbon $d) use ($lecturer, $day) { Carbon::setTestNow($d); $day(); return WhatsAppMessage::where('kind', 'deadline')->where('user_id', $lecturer->id)->count(); };
        check('Nobody who has not agreed', $lect($base->copy()->addDay()) === 0);
        WhatsAppConsent::answer($lecturer, true, 'portal');
        check('Four days before: nothing. Three: the first. Two: no more. The day before: the second', $lect($base->copy()) === 0 && $lect($base->copy()->addDay()) === 1 && $lect($base->copy()->addDays(2)) === 1 && $lect($base->copy()->addDays(3)) === 2);
        $m = WhatsAppMessage::where('kind', 'deadline')->where('user_id', $lecturer->id)->first();
        check('It says how many courses and until when', str_contains($m->body, $many . ' course') && str_contains($m->body, $closes->format('d M Y') . ' at 17:00'), $m->body);
        WhatsAppMessage::where('status', 'waiting')->where('kind', '!=', 'deadline')->delete();
        $calls = [];
        Carbon::setTestNow($closes->copy()->addHour());
        $run();
        check('After the deadline nothing goes', $messages() === [] && WhatsAppMessage::where('kind', 'deadline')->where('user_id', $lecturer->id)->pluck('status')->unique()->all() === ['skipped'], (string) $m->fresh()->error);
        Carbon::setTestNow($ten);
    } else {
        echo "  SKIP  no lecturer owes marks in this database\n";
    }
    $set(['deadline' => 'off']);

    section('News about an application');
    $set(['application' => 'auto']);
    if ($applicant = Application::whereNotNull('applicant_id')->latest('id')->first() ?: Application::latest('id')->first()) {
        $applicant->forceFill(['phone' => '677 11 10 30'])->save();
        WhatsAppConsent::answer($applicant, true, 'portal');
        $new();
        $applicant->recordStatus('decision_rejected', 'Not enough points', null, null, $super->id);
        $n1 = app(News::class)->tell();
        $m = WhatsAppMessage::where('kind', 'application')->latest('id')->first();
        check('One message, which does not say the decision', $n1 === 1 && $m && $m->number === '237677111030' && !preg_match('/reject|refus|not enough|admitted|accept/i', $m->body), (string) optional($m)->body);
    } else {
        echo "  SKIP  no application in this database\n";
    }

    section('The training copy');
    config(['testbed.enabled' => true]);
    WhatsAppMessage::where('status', 'waiting')->delete();
    $x = $make('Xen', '677 11 10 31');
    $set(['fee_late' => 'auto']);
    $calls = [];
    $r = $run();
    check('It goes through every step and calls nobody', $r['sent'] === 1 && $calls === [] && $x->fresh()->status === 'sent' && str_contains($x->fresh()->error, 'nothing was really sent'));
    check('Even when asked directly', (new Meta($account()))->sendText('237677111031', 'x')['ok'] === false && $calls === []);
    config(['testbed.enabled' => false]);

    section('The pages');
    $http = app(Illuminate\Contracts\Http\Kernel::class);
    app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class(app(), app('encrypter')) extends App\Http\Middleware\VerifyCsrfToken {
        public function handle($request, Closure $next)
        {
            return $next($request);
        }
    });
    $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost';
    $as = function ($user, string $method, string $path, array $data = [], string $guard = 'web') use ($http) {
        app()->instance('request', Request::create('http://localhost/'));
        foreach (['web', 'student', 'applicant'] as $g) {
            Auth::guard($g)->forgetUser();
        }
        Auth::shouldUse($guard);
        Auth::guard($guard)->setUser($user);
        app()->forgetInstance('request');
        $request = Request::create('http://localhost/' . $path, $method, $data, [], [], ['HTTP_USER_AGENT' => 'whatsapp-test', 'HTTP_REFERER' => 'http://localhost/admin']);
        $request->setLaravelSession(app('session.store'));

        return $http->handle($request);
    };
    $title = fn ($r) => $r->getStatusCode() . ' ' . (preg_match('~<title>(.*?)</title>~s', (string) $r->getContent(), $t) ? trim($t[1]) : mb_substr(strip_tags((string) $r->getContent()), 0, 160)) . ' ' . ($r->exception ? $r->exception->getMessage() : '');
    WhatsAppMessage::where('status', 'waiting')->delete();
    WhatsAppBatch::where('status', 'check')->update(['status' => 'dropped']);
    $set(['fee_late' => 'check']);
    [$y1, $y1E] = $student('Yan', '677 11 10 32');
    [$y2, $y2E] = $student('Zoe', '677 11 10 33');
    $fee($y1E, 50000, $ten->copy()->subDays(9)->toDateString());
    $fee($y2E, 50000, $ten->copy()->subDays(9)->toDateString());
    $day();
    $list = WhatsAppBatch::where('status', 'check')->where('kind', 'fee_late')->first();
    $r = $as($super, 'GET', 'admin/whatsapp-office');
    check('The office sees the list to check, and the reply', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'Lists to check') && str_contains($r->getContent(), 'I already paid at the bank'), $title($r));
    $r = $as($super, 'GET', 'admin/whatsapp-office/list/' . $list->id);
    check('And every word on it', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'Yan Tests') && str_contains($r->getContent(), 'has not reached us yet'), $title($r));
    $ids = $list->messages()->pluck('id', 'student_id');
    $as($super, 'POST', 'admin/whatsapp-office/list/' . $list->id . '/send', ['messages' => [$ids[$y1->id], 999999, $reply[0]->id]]);
    check('Unticked: left out. Ticked: in the line', WhatsAppMessage::find($ids[$y1->id])->status === 'waiting' && WhatsAppMessage::find($ids[$y2->id])->status === 'skipped' && $list->fresh()->status === 'sent' && $list->fresh()->decided_by === $super->id);
    check('A number that is not on this list cannot be slipped in', $reply[0]->fresh()->status === 'received');
    $as($super, 'POST', 'admin/whatsapp-office/list/' . $list->id . '/send', ['messages' => [$ids[$y2->id]]]);
    check('Pressing again changes nothing', WhatsAppMessage::find($ids[$y2->id])->status === 'skipped');
    $calls = [];
    $as($super, 'POST', 'admin/whatsapp-office/reply/' . $reply[0]->id . '/answer', ['text' => 'Please bring the slip.']);
    $as($super, 'POST', 'admin/whatsapp-office/reply/' . $reply[0]->id . '/answer', ['text' => 'Please bring the slip.']);
    check('An answer goes once, to the one who wrote', count($messages()) === 1 && $messages()[0]->data()['to'] === '237677111022' && $messages()[0]->data()['text']['body'] === 'Please bring the slip.' && $reply[0]->fresh()->seen_at !== null);
    $old = WhatsAppMessage::where('wamid', 'wamid.in4')->first();
    $old->update(['sent_at' => now()->subHours(25)]);
    $as($super, 'POST', 'admin/whatsapp-office/reply/' . $old->id . '/answer', ['text' => 'Too late']);
    check('Not after a day', count($messages()) === 1 && $old->fresh()->seen_at === null);
    $r = $as($super, 'GET', 'admin/whatsapp-office/settings');
    $html = (string) $r->getContent();
    check('The settings page shows no key', $r->getStatusCode() === 200 && !str_contains($html, 'TTTT') && !str_contains($html, 'a1a1a1') && str_contains($html, '/whatsapp/webhook'), $title($r));
    $ok = ['form' => 'what', 'enabled' => '1', 'days_before_1' => '7', 'days_before_2' => '1', 'late_every' => '14', 'late_times' => '3', 'deadline_1' => '3', 'deadline_2' => '1', 'from' => '08:00', 'until' => '19:00', 'modes' => ['fee_late' => 'check', 'paid' => 'auto']];
    $as($super, 'POST', 'admin/whatsapp-office/settings', $ok);
    check('Saving the choices keeps the keys', $account()->enabled && $account()->mode('fee_late') === 'check' && $account()->mode('results') === 'off' && $account()->token() === str_repeat('T', 60) && !$account()->setting('parents'));
    $as($super, 'POST', 'admin/whatsapp-office/settings', ['modes' => ['paid' => 'check']] + $ok);
    check('"Check first" for a message to one person is not a choice', $account()->mode('paid') === 'auto');
    $as($super, 'POST', 'admin/whatsapp-office/settings', ['until' => '07:00'] + $ok);
    check('Hours the wrong way round are refused', $account()->setting('until') === '19:00');
    $as($super, 'POST', 'admin/whatsapp-office/settings/connect', ['phone_number_id' => '1000000001', 'waba_id' => '2000000002', 'access_token' => '', 'app_secret' => '']);
    check('Empty key boxes keep the saved keys', $account()->token() === str_repeat('T', 60) && $account()->appSecret() === str_repeat('a1', 16));
    $calls = [];
    $as($super, 'POST', 'admin/whatsapp-office/settings/register', ['pin' => '123456']);
    check('Registering sends the six digits to Meta and keeps them nowhere', collect($calls)->contains(fn ($c) => str_contains($c->url(), '/1000000001/register') && $c->data()['pin'] === '123456') && !DB::table('audit_logs')->where('new_values', 'like', '%123456%')->exists());
    check('The keys are not in the audit trail', !DB::table('audit_logs')->where('auditable_type', WhatsAppAccount::class)->where(fn ($q) => $q->where('new_values', 'like', '%TTTT%')->orWhere('new_values', 'like', '%a1a1%'))->exists());

    $plain = App\User::where('status', '1')->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->whereDoesntHave('permissions')->first();
    if ($plain) {
        $codes = [];
        foreach ([['GET', 'admin/whatsapp-office'], ['GET', 'admin/whatsapp-office/list/' . $list->id], ['POST', 'admin/whatsapp-office/list/' . $list->id . '/send'], ['POST', 'admin/whatsapp-office/list/' . $list->id . '/drop'],
            ['POST', 'admin/whatsapp-office/reply/' . $old->id . '/seen'], ['POST', 'admin/whatsapp-office/reply/' . $old->id . '/answer'], ['POST', 'admin/whatsapp-office/answer/' . $ada->id], ['GET', 'admin/whatsapp-office/settings'],
            ['POST', 'admin/whatsapp-office/settings'], ['POST', 'admin/whatsapp-office/settings/connect'], ['POST', 'admin/whatsapp-office/settings/check'], ['POST', 'admin/whatsapp-office/settings/register'],
            ['POST', 'admin/whatsapp-office/settings/texts'], ['POST', 'admin/whatsapp-office/settings/test'], ['POST', 'admin/whatsapp-office/settings/disconnect']] as [$how, $where]) {
            $codes["$how $where"] = $as($plain, $how, $where)->getStatusCode();
        }
        check('Staff without the right are kept out of all of it', collect($codes)->every(fn ($c) => $c === 403), json_encode(array_filter($codes, fn ($c) => $c !== 403)));
    }

    section('Asking people');
    // The yearly platform fee is not what is being tested.
    app()->bind(App\Http\Middleware\CheckPlatformFeePayment::class, fn () => new class { public function handle($request, Closure $next) { return $next($request); } });
    $r = $as($jo, 'GET', 'student/dashboard', [], 'student');
    check('Not asked while the school has not switched it on', $r->getStatusCode() === 200 && !str_contains((string) $r->getContent(), 'write to you on WhatsApp'), $title($r));
    $set([], ['ask' => true]);
    $r = $as($jo, 'GET', 'student/dashboard', [], 'student');
    check('Asked on the first page, with the number we have', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'write to you on WhatsApp?') && str_contains((string) $r->getContent(), '+237 677 11 10 10') && !str_contains((string) $r->getContent(), 'parent or guardian, about'), $title($r));
    $as($jo, 'POST', 'student/profile/whatsapp', ['answer' => 'yes', 'parent' => '1'], 'student');
    $c = WhatsAppConsent::of($jo);
    check('Yes is kept; the parent box counts for nothing while parents are off', $c && $c->agreed && !$c->parent_agreed && $c->how === 'portal');
    $r = $as($jo, 'GET', 'student/dashboard', [], 'student');
    check('Not asked again', !str_contains((string) $r->getContent(), 'write to you on WhatsApp?'));
    $r = $as($jo, 'GET', 'student/profile', [], 'student');
    check('The profile page lets them change their mind', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'Stop the messages'), $title($r));
    $as($jo, 'POST', 'student/profile/whatsapp', ['answer' => 'no'], 'student');
    check('No is kept', WhatsAppConsent::of($jo)->agreed === false);
    $r = $as($super, 'GET', ltrim(preg_replace('~^.*?(?=/admin/)~', '', route('admin.student.show', $jo->id, false)), '/'));
    check('The office sees the answer on the student\'s file', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'Said no') && str_contains((string) $r->getContent(), 'They said yes'), $title($r));
    $as($super, 'POST', 'admin/whatsapp-office/answer/' . $jo->id, ['answer' => 'yes']);
    check('And can write down what they said at the desk, under the office\'s own name', WhatsAppConsent::of($jo)->agreed && WhatsAppConsent::of($jo)->how === 'office' && WhatsAppConsent::of($jo)->recorded_by === $super->id);
    $r = $as($super, 'GET', 'admin/profile');
    check('Staff find the question on their own profile', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'marks deadline is near'), $title($r));
    if ($plain) {
        $r = $as($plain, 'GET', 'admin/profile/whatsapp');
        check('A lecturer without a profile page has a page for it', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'marks deadline is near'), $title($r));
        $plain->forceFill(['phone' => '677 11 10 43'])->save();
        $as($plain, 'POST', 'admin/profile/whatsapp', ['answer' => 'yes']);
        check('And can answer there, for themselves only', WhatsAppConsent::agreed($plain) && !WhatsAppConsent::agreed($super));
    }
    if (!empty($applicant) && $applicant->applicant_id && ($who = App\Models\Applicant::find($applicant->applicant_id))) {
        WhatsAppConsent::where('person_type', 'applicant')->where('person_id', $who->id)->delete();
        $r = $as($who, 'GET', 'application/dashboard', [], 'applicant');
        check('An applicant is asked on their page', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), 'write to you on WhatsApp?'), $title($r));
        $as($who, 'POST', 'application/whatsapp', ['answer' => 'yes'], 'applicant');
        check('And the answer counts for their application', WhatsAppConsent::agreed($applicant->fresh()));
        $applicant->forceFill(['student_id' => $ben->id])->save();
        $ben->forceFill(['phone' => $applicant->phone])->save();
        check('Admitted with the same number, they are not asked again', WhatsAppConsent::agreed($ben->fresh()));
        $ben->forceFill(['phone' => '677 11 10 99'])->save();
        check('With another number, they are', WhatsAppConsent::of($ben->fresh()) === null);
    } else {
        echo "  SKIP  no applicant with an account in this database\n";
    }
    Auth::guard('web')->setUser($super);

    section('Disconnecting');
    $as($super, 'POST', 'admin/whatsapp-office/settings/disconnect');
    check('The keys are gone and nothing is sent; the history stays', !$account()->connected() && !$account()->enabled && DB::table('whatsapp_accounts')->value('access_token') === null && WhatsAppMessage::count() > 20);
} catch (Throwable $e) {
    $failed++;
    echo "\n  FAIL  stopped: " . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n" . implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 8)) . "\n";
} finally {
    Carbon::setTestNow();
    while (DB::transactionLevel()) {
        DB::rollBack();
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
