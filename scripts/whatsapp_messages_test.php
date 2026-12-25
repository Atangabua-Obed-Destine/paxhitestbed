<?php

/**
 * "Send on WhatsApp": the words, the figures, whose phone, and who may press it.
 *
 * The message opens in the member of staff's own WhatsApp with the words ready,
 * so everything that can go wrong is in what it says and whom it is for: a
 * balance that does not match the screen, a reminder to somebody who owes
 * nothing, a landline or a stranger's number, a colleague without the right.
 *
 * Nothing is sent anywhere, and everything written is rolled back.
 *
 *   php scripts/whatsapp_messages_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Application;
use App\Models\Fee;
use App\Models\FeesCategory;
use App\Models\PaymentReceipt;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\WhatsAppMessage;
use App\Services\Activity\StudentActivity;
use App\Services\FeePaymentRecorder;
use App\Services\WhatsApp\MessageWriter;
use App\Support\WhatsAppNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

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

section('Phone numbers, as they are really typed');
foreach ([
    '677111001' => ['237677111001'],
    '+237 677 11 10 01' => ['237677111001'],
    '00237677111001' => ['237677111001'],
    '237677111001' => ['237677111001'],
    '(237) 677-111-001' => ['237677111001'],
    '677111001 / 699222002' => ['237677111001', '237699222002'],
    '677111001, 699 22 20 02' => ['237677111001', '237699222002'],
    '677 11 10 01 699 22 20 02' => ['237677111001', '237699222002'],
    '+237677111001 +237699222002' => ['237677111001', '237699222002'],
    '677111001/677111001' => ['237677111001'],
    '233221100' => [],              // a landline
    '+237 233 22 11 00' => [],
    '67711100' => [],               // a digit short
    '6771110011' => [],             // a digit too many
    '+44 7700 900123' => ['447700900123'],
    '0044 7700 900123' => ['447700900123'],
    '07700900123' => [],            // another country, but it does not say which
    'none' => [],
    '' => [],
] as $typed => $want) {
    check(sprintf('"%s" gives %s', $typed, $want ? implode(' and ', $want) : 'nothing'), WhatsAppNumber::all((string) $typed) === $want, json_encode(WhatsAppNumber::all((string) $typed)));
}
check('No phone at all gives nothing', WhatsAppNumber::all(null) === []);
check('Shown as a person reads it', WhatsAppNumber::show('237677111001') === '+237 677 11 10 01');

DB::beginTransaction();
try {
    $writer = app(MessageWriter::class);
    $recorder = app(FeePaymentRecorder::class);
    $super = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();
    Auth::guard('web')->setUser($super);

    // A student of our own on a real enrolment's programme, owing nothing.
    $model = StudentEnroll::whereHas('student')->whereNotNull('session_id')->latest('id')->first();
    $student = $model->student->replicate();
    $student->forceFill(['student_id' => 'WATEST001', 'registration_no' => 'WATEST001', 'email' => 'wa-test@example.test', 'first_name' => 'Ada', 'last_name' => 'Tests', 'phone' => '677 11 10 01', 'status' => '1'])->save();
    $enrol = $model->replicate();
    $enrol->forceFill(['student_id' => $student->id, 'matricule' => 'WATEST001'])->save();
    Fee::where('student_enroll_id', $enrol->id)->delete();

    $category = FeesCategory::where('is_first_installment', 1)->first() ?: FeesCategory::first();
    $other = FeesCategory::where('id', '!=', $category->id)->where('is_second_installment', 0)->where('is_first_installment', 0)->first();
    $fee = fn ($cat, $amount, $due) => Fee::create([
        'student_enroll_id' => $enrol->id, 'category_id' => $cat->id, 'fee_amount' => $amount, 'fine_amount' => 0, 'discount_amount' => 0,
        'paid_amount' => 0, 'assign_date' => today()->subMonths(2)->toDateString(), 'due_date' => $due, 'status' => '0', 'created_by' => $super->id,
    ]);
    $money = fn ($n) => StudentActivity::money($n);
    $before = [DB::table('fees')->count(), DB::table('payment_receipts')->count(), DB::table('journal_entries')->count(), DB::table('jobs')->count()];

    section('Somebody who owes nothing');
    $m = $writer->write('reminder', $student->id);
    check('No reminder is written', $m['text'] === null && str_contains((string) $m['why'], 'owes nothing'), (string) $m['why']);

    section('A reminder');
    $late = $fee($category, 200000, today()->subDays(20)->toDateString());
    $soon = $fee($other, 50000, today()->addDays(20)->toDateString());
    $m = $writer->write('reminder', $student->id);
    $owedLate = $recorder->outstanding($late->fresh());
    $owedSoon = $recorder->outstanding($soon->fresh());
    check('It greets the student by name', str_contains($m['text'], 'Hello Ada Tests'));
    check('The late fee is under Late, with its amount and date', (bool) preg_match('/\*Late\*\n- ' . preg_quote($category->title, '/') . '.*: ' . preg_quote($money($owedLate), '/') . ' \(was due on ' . today()->subDays(20)->format('d M Y') . '\)/', $m['text']), $m['text']);
    check('The other one is under To pay, with its date', (bool) preg_match('/\*To pay\*\n- ' . preg_quote($other->title, '/') . '.*: ' . preg_quote($money($owedSoon), '/') . ' \(by ' . today()->addDays(20)->format('d M Y') . '\)/', $m['text']), $m['text']);
    check('The total is what the screens say is owed', str_contains($m['text'], 'Total: *' . $money($owedLate + $owedSoon) . '*'));
    check('It says where to send a receipt', str_contains($m['text'], '/student/login') || str_contains($m['text'], (string) config('portals.student_host') ?: '/student'));
    check('It is short enough for WhatsApp', mb_strlen($m['text']) < 1500, (string) mb_strlen($m['text']));
    check('No warning for an ordinary student', $m['warnings'] === [], json_encode($m['warnings']));

    section('What the person should know before reminding');
    $sent = PaymentReceipt::create(['fee_id' => $late->id, 'student_id' => $student->id, 'payment_reference' => 'WATEST-REF', 'payment_date' => today(), 'amount' => 75000, 'payment_method' => 3, 'verification_status' => 'pending']);
    $m = $writer->write('reminder', $student->id);
    check('A receipt nobody has checked is said, with its amount', count($m['warnings']) === 1 && str_contains($m['warnings'][0], $money(75000)), json_encode($m['warnings']));
    $student->forceFill(['status' => '0'])->save();
    check('A student no longer active is said', count($writer->write('reminder', $student->id)['warnings']) === 2);
    $student->forceFill(['status' => '1'])->save();

    section('The answer to the receipt they sent');
    $m = $writer->write('answer-fee', $sent->id);
    check('No answer while it is not checked', $m['text'] === null && str_contains($m['why'], 'not been checked'));
    $sent->update(['verification_status' => 'rejected', 'verification_note' => 'The receipt cannot be read.']);
    $m = $writer->write('answer-fee', $sent->id);
    check('Refused: it says so, and why', str_contains($m['text'], 'could not be accepted') && str_contains($m['text'], 'Why: The receipt cannot be read.'));
    check('Refused: the bar on the next page names them and says refused', $writer->offer('answer-fee', $sent->id) === 'Tell Ada Tests that their receipt was refused, and why?', (string) $writer->offer('answer-fee', $sent->id));
    check('Refused: it does not say thank you for a payment', !str_contains($m['text'], 'accepted. Thank you'));
    $sent->update(['verification_status' => 'reversed']);
    check('A payment that was undone has no answer', $writer->write('answer-fee', $sent->id)['text'] === null);

    section('A payment received');
    check('No bar when there is nothing to send, or nothing there at all', $writer->offer('receipt', $late->id) === null && $writer->offer('receipt', 999999999) === null);
    check('No receipt before any payment', $writer->write('receipt', $late->id)['text'] === null);
    $recorder->record($late->fresh(['category.discounts', 'category.fines', 'studentEnroll.student']), 80000, ['pay_date' => today()->toDateString(), 'payment_method' => 2, 'payment_account_id' => null, 'note' => null, 'user_id' => $super->id]);
    $m = $writer->write('receipt', $late->id);
    $left = $recorder->outstanding($late->fresh()) + $recorder->outstanding($soon->fresh());
    check('The amount is the payment, not the fee', str_contains($m['text'], 'Amount: *' . $money(80000) . '*'), $m['text']);
    check('What is left is what the screens say', str_contains($m['text'], 'Left to pay: *' . $money($left) . '*'), $m['text']);
    check('The bar after a payment names them', $writer->offer('receipt', $late->id) === 'Send Ada Tests the receipt?');
    check('The receipt number is on it', (bool) preg_match('/Receipt no\.: \S+/', $m['text']));
    $typed = PaymentReceipt::where('fee_id', $late->id)->where('verification_status', 'approved')->latest('id')->first();
    $m2 = $writer->write('answer-fee', $typed->id);
    check('A payment the office typed in gets the receipt, not "the receipt you sent"', str_contains($m2['text'], 'we have received your payment') && !str_contains($m2['text'], 'you sent on') && $writer->offer('answer-fee', $typed->id) === 'Send Ada Tests the receipt?', $m2['text']);
    $year = optional($enrol->session)->title;
    check('The fee is named with its year', str_contains($m['text'], 'For: ' . trim($category->title . ' ' . $year)), $m['text']);
    preg_match('~Check this receipt: (\S+)~', $m['text'], $u);
    $page = isset($u[1]) ? app(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create(str_replace(rtrim(url('/'), '/'), 'http://localhost', $u[1]), 'GET')) : null;
    check('Its link opens and says the receipt is genuine', $page && $page->getStatusCode() === 200 && str_contains($page->getContent(), 'This receipt is genuine'), (string) optional($page)->getStatusCode());
    check('That page says nothing of what is still owed', $page && $page->getStatusCode() === 200 && !str_contains(str_replace("\u{00A0}", ' ', $page->getContent()), $money($left)));
    Auth::guard('web')->setUser($super);

    $recorder->record($late->fresh(['category.discounts', 'category.fines', 'studentEnroll.student']), $recorder->outstanding($late->fresh()), ['pay_date' => today()->toDateString(), 'payment_method' => 2, 'payment_account_id' => null, 'note' => null, 'user_id' => $super->id]);
    $soon->update(['status' => '3']);
    $m = $writer->write('receipt', $late->id);
    check('All paid, the other fee cancelled: nothing left to pay', str_contains($m['text'], 'You have nothing left to pay.'), $m['text']);

    section('An applicant');
    if ($applicant = Application::first()) {
        $applicant->forceFill(['phone' => '+237 699 22 20 02'])->save();
        $entry = Fee::create(['applicant_id' => $applicant->id, 'category_id' => $other->id, 'fee_amount' => 10000, 'fine_amount' => 0, 'discount_amount' => 0, 'paid_amount' => 10000, 'assign_date' => today(), 'due_date' => today(), 'status' => '1', 'created_by' => $super->id]);
        $r = PaymentReceipt::create(['applicant_id' => $applicant->id, 'fee_id' => $entry->id, 'payment_reference' => 'WATEST-APP', 'payment_date' => today(), 'amount' => 10000, 'payment_method' => 3, 'verification_status' => 'approved', 'verified_at' => now()->addMinutes(5)]);
        $m = $writer->write('answer-fee', $r->id);
        check('The answer is for the applicant\'s own number', $m['person'] instanceof Application && MessageWriter::numbers($m['person']) === ['237699222002']);
        $r->update(['verified_at' => $r->created_at]);
        $m2 = $writer->write('answer-fee', $r->id);
        check('Typed in by the office: the receipt, without a page they cannot open', str_contains($m2['text'], 'we have received your payment') && !str_contains($m2['text'], 'http') && !str_contains($m2['text'], 'eft to pay'), $m2['text']);
        check('It says nothing of fees left to pay', !str_contains($m['text'], 'left to pay') && !str_contains($m['text'], 'Left to pay'));
    } else {
        echo "  SKIP  no applicant in this database\n";
    }

    section('Over the web: the window, the note kept, and the rights');
    $http = app(Illuminate\Contracts\Http\Kernel::class);
    $call = function (string $method, string $path, array $data = []) use ($http) {
        app()->forgetInstance('request');
        $request = Request::create('http://localhost/' . $path, $method, $data, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_USER_AGENT' => 'whatsapp-test']);
        $request->setLaravelSession(app('session.store'));

        return $http->handle($request);
    };
    app()->instance(App\Http\Middleware\VerifyCsrfToken::class, new class(app(), app('encrypter')) extends App\Http\Middleware\VerifyCsrfToken {
        public function handle($request, Closure $next)
        {
            return $next($request);
        }
    });
    $r = $call('GET', "admin/whatsapp/receipt/$late->id");
    $d = json_decode($r->getContent(), true);
    check('The window gets the name, the number and the words', $r->getStatusCode() === 200 && $d['name'] === 'Ada Tests' && $d['numbers'][0]['value'] === '237677111001' && $d['text'] !== null, $r->getStatusCode() . ' ' . substr($r->getContent(), 0, 200));
    check('Nothing is kept by only looking', WhatsAppMessage::where('student_id', $student->id)->count() === 0);

    $r = $call('POST', "admin/whatsapp/receipt/$late->id", ['number' => '237677111001', 'text' => 'Hello Ada, a word of my own.']);
    $kept = WhatsAppMessage::where('student_id', $student->id)->get();
    check('Opening it is kept once: who, to which number, the words as changed', $r->getStatusCode() === 200 && $kept->count() === 1 && $kept[0]->number === '237677111001' && $kept[0]->body === 'Hello Ada, a word of my own.' && (int) $kept[0]->created_by === (int) $super->id && $kept[0]->status === 'opened', $r->getStatusCode() . ' ' . substr($r->getContent(), 0, 200));
    $d = json_decode($call('GET', "admin/whatsapp/receipt/$late->id")->getContent(), true);
    check('The next person to look is told', str_contains((string) $d['before'], 'Opened in WhatsApp on'), json_encode($d['before'] ?? null));
    check('A number that is not theirs is refused', $call('POST', "admin/whatsapp/receipt/$late->id", ['number' => '237600000000', 'text' => 'x'])->getStatusCode() === 422 && WhatsAppMessage::where('student_id', $student->id)->count() === 1);
    check('A kind that does not exist is not found', $call('GET', "admin/whatsapp/payslip/1")->getStatusCode() === 404);
    check('A fee that does not exist is not found', $call('GET', 'admin/whatsapp/receipt/999999999')->getStatusCode() === 404);

    $student->forceFill(['phone' => '233 22 11 00'])->save();
    $d = json_decode($call('GET', "admin/whatsapp/receipt/$late->id")->getContent(), true);
    check('A landline: no number, what was typed is shown, the words can still be copied', $d['numbers'] === [] && $d['typed'] === '233 22 11 00' && $d['text'] !== null);
    $student->forceFill(['phone' => '677 11 10 01'])->save();

    config(['testbed.enabled' => true]);
    $d = json_decode($call('GET', "admin/whatsapp/receipt/$late->id")->getContent(), true);
    check('The training copy says so, so no number is used', $d['training'] === true);
    config(['testbed.enabled' => false]);

    $plain = App\User::whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))->first()->replicate();
    $plain->forceFill(['email' => 'wa-plain@example.test', 'staff_id' => 'WATEST-S', 'status' => '1'])->save();
    foreach ([
        ['fees-student-print', ['receipt' => 200, 'reminder' => 403, 'answer-fee' => 403]],
        ['fees-student-due', ['receipt' => 403, 'reminder' => 200, 'answer-fee' => 403]],
        ['payment-receipt-verify', ['receipt' => 403, 'reminder' => 403, 'answer-fee' => 200]],
    ] as [$right, $expect]) {
        $plain->syncRoles([]);
        $plain->syncPermissions([$right]);
        app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Auth::guard('web')->setUser($plain->fresh());
        foreach ($expect as $kind => $code) {
            $got = $call('GET', "admin/whatsapp/$kind/" . ['receipt' => $late->id, 'reminder' => $student->id, 'answer-fee' => $sent->id][$kind])->getStatusCode();
            check("With only $right, $kind answers $code", $got === $code, (string) $got);
        }
        $code = $call('POST', "admin/whatsapp/receipt/$late->id", ['number' => '237677111001', 'text' => 'x'])->getStatusCode();
        check("With only $right, keeping a receipt note answers " . ($right === 'fees-student-print' ? 200 : 403), $code === ($right === 'fees-student-print' ? 200 : 403), (string) $code);
    }
    Auth::guard('web')->logout();
    app('auth')->forgetGuards();
    check('Nobody signed in: refused', in_array($call('GET', "admin/whatsapp/receipt/$late->id")->getStatusCode(), [401, 302, 403], true));

    section('It only writes words');
    check('No job was queued, nothing was posted by a message', DB::table('jobs')->count() === $before[3]);
} catch (Throwable $e) {
    check('The test ran to its end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
check('Everything was put back', !Student::where('student_id', 'WATEST001')->exists() && !WhatsAppMessage::where('body', 'Hello Ada, a word of my own.')->exists());

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
