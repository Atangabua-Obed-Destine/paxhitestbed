<?php
/**
 * End to end: data migration, phase 3 - switching migrated students' logins on.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (built for CATUC).
 *
 *   1. A Students upload of five (three current - one with an email, two
 *      without - a graduate and a leaver) arrives with no login at all.
 *   2. Staff pick a group (current students) and see who first: nothing
 *      changes until they confirm, and a group that changed since is refused.
 *   3. Switched on: temporary passwords, printed slips, an email to the one
 *      student who has an address; the upload can no longer be withdrawn.
 *   4. A student signs in with the matricule on the slip (typed loosely) and
 *      must choose their own password before anything else; the slip's
 *      password is refused as the new one; they add an email.
 *   5. From then on they sign in with that email or matricule and their own
 *      password; the slip no longer works and drops off the print run.
 *   6. A lost slip: a new temporary password for one student; the old one
 *      stops working. Older forms that send "email" still sign in.
 *   7. Staff using "Login as student" are not made to choose the password.
 *   8. Any matricule a student has held signs them in (a returning graduate's
 *      first matricule finds her).
 *   9. The graduates are switched on as a second group; the leaver waits; the
 *      Data migration page lists both groups with how many have signed in.
 *
 * Mail is faked. Everything is rolled back unless E2E_COMMIT=1, which keeps
 * the upload and its two groups for a demonstration.
 *
 * Usage: php scripts/migration_logins_e2e.php
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MigrationActivation;
use App\Models\MigrationBatch;
use App\Models\Student;
use App\Services\Migration\LoginActivation;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

$COMMIT = getenv('E2E_COMMIT') === '1';
$TAG = $COMMIT ? '' : 'T' . date('His');
$k = fn (string $matricule) => $matricule . $TAG;
$OUT = getenv('E2E_OUT') ?: null;
$log = [];
$facts = [];
function step(string $section, string $label, $ok, string $detail = ''): void
{
    global $log;
    $ok = (bool) $ok;
    $log[] = compact('section', 'label', 'ok', 'detail');
    echo ($ok ? '  ok    ' : '  FAIL  ') . "[$section] $label" . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
Mail::fake();
$send = function (string $method, string $uri, array $params = [], array $files = []) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params, [], $files);
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$path = fn ($res) => preg_replace('#^https?://[^/]+(/paxhitestbed/public)?#', '', (string) $res->headers->get('Location'));
$after = function ($res) use ($send, $path) {
    $to = $path($res);
    if ($to === '') {
        return html_entity_decode(strip_tags((string) $res->getContent()));
    }

    return html_entity_decode(strip_tags((string) $send('GET', $to)->getContent()));
};
$clear = function () use ($session) {
    $session->forget('flasher::envelopes');
    $session->forget('errors');
};
$errors = function () use ($session) {
    $bag = $session->get('errors');

    return $bag ? implode(' | ', $bag->getBag('default')->all()) : '';
};
$studentOut = function () use ($send) {
    $send('POST', '/student/logout');
    Auth::guard('student')->logout();
};
$signIn = function (string $login, string $password, string $field = 'login') use ($send, $path, $clear) {
    $clear();
    $res = $send('POST', '/student/login', [$field => $login, 'password' => $password]);

    return [Auth::guard('student')->check(), $path($res), $res];
};

$tmp = sys_get_temp_dir() . '/e2e_migration';
@mkdir($tmp);
$admin = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$HND = App\Models\Program::findOrFail(4);

DB::beginTransaction();
Auth::guard('web')->login($admin);

/* ============ 1. An upload with no logins ============ */
$S = '1 Upload';
$book = new Spreadsheet();
$sheet = $book->getActiveSheet();
$sheet->setTitle('Fill in');
$sheet->fromArray([
    ['matricule*', 'surname*', 'first_names*', 'sex*', 'date_of_birth*', 'nationality', 'phone', 'email', 'national_id', 'programme*', 'intake_year*', 'status*', 'current_semester', 'left_year', 'left_reason', 'guardian_name', 'guardian_phone', 'address'],
    [$k('CAT26L201'), 'EWANE', 'Sandrine', 'F', '02/03/2007', 'Cameroonian', '677200201', 'sandrine.ewane' . $TAG . '@example.test', '', $HND->shortcode, '2026', 'active', 'Y1 S1', '', '', '', '', ''],
    [$k('CAT26L202'), 'NJI', 'Collins', 'M', '15/06/2006', 'Cameroonian', '677200202', '', '', $HND->shortcode, '2026', 'active', 'Y1 S1', '', '', '', '', ''],
    [$k('CAT25L203'), 'FON', 'Mirabel', 'F', '21/09/2005', 'Cameroonian', '677200203', '', '', $HND->shortcode, '2025', 'active', 'Y1 S2', '', '', '', '', ''],
    [$k('CAT22L204'), 'AKO', 'Bertrand', 'M', '11/11/2001', 'Cameroonian', '', '', '', $HND->shortcode, '2022', 'graduated', '', '', '', '', '', ''],
    [$k('CAT23L205'), 'MOKOM', 'Linda', 'F', '08/08/2003', 'Cameroonian', '', '', '', $HND->shortcode, '2023', 'left', '', '2024', 'moved abroad', '', '', ''],
], null, 'A1', true);
$file = "$tmp/catuc_logins.xlsx";
IOFactory::createWriter($book, 'Xlsx')->save($file);
$res = $send('POST', '/admin/admission/data-migration/upload', [], ['file' => new UploadedFile($file, 'catuc_logins.xlsx', null, null, true)]);
preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $m);
$send('POST', '/admin/admission/data-migration/import', ['token' => $m[1] ?? '', 'confirm' => 1]);
$batch = MigrationBatch::where('file_name', 'catuc_logins.xlsx')->orderByDesc('id')->first();
$students = $batch ? $batch->students()->get()->keyBy('student_id') : collect();
[$sandrine, $collins, $mirabel, $bertrand, $linda] = array_map(fn ($m) => $students[$k($m)] ?? null, ['CAT26L201', 'CAT26L202', 'CAT25L203', 'CAT22L204', 'CAT23L205']);
step($S, 'Five students imported (3 current, 1 graduate, 1 who left), none of them able to sign in', $students->count() === 5 && $students->every(fn ($s) => (int) $s->login === 0 && !$s->must_change_password), (string) $students->count());
[$in] = $signIn($k('CAT26L201'), 'whatever1');
step($S, 'Signing in with the matricule before go-live fails', !$in);
$page = $after($send('GET', '/admin/admission/data-migration/batch/' . $batch->id));
step($S, 'The upload page offers "Switch logins on": 5 of 5 have no login yet', str_contains($page, 'Switch logins on') && str_contains($page, '5 of 5 students from this upload have no login yet'));
$facts['batch'] = $batch->id;

/* ============ 2. Choosing a group ============ */
$S = '2 Preview';
$res = $send('GET', '/admin/admission/data-migration/batch/' . $batch->id . '/logins?status[]=1');
$html = html_entity_decode(strip_tags((string) $res->getContent()));
step($S, 'Current students: 3 will be able to sign in, and nothing has changed yet', $res->getStatusCode() === 200 && str_contains($html, '3 students will be able to sign in. Nothing has changed yet.') && Student::where('migration_batch_id', $batch->id)->where('login', 1)->count() === 0);
step($S, 'The list names them, not the graduate or the leaver', str_contains($html, $k('CAT26L201')) && str_contains($html, $k('CAT25L203')) && !str_contains($html, $k('CAT22L204')) && !str_contains($html, $k('CAT23L205')));
step($S, 'It says 2 of them have no email and can add one', str_contains($html, '2 of them have no email address'));
$clear();
$res = $send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/logins', ['status' => ['1'], 'expected' => 2, 'confirm' => 1]);
$landing = $after($res);
step($S, 'A count that no longer matches the list is refused: nothing switched on', Student::where('migration_batch_id', $batch->id)->where('login', 1)->count() === 0 && str_contains($landing, 'The group changed since you looked at it (3 now)'));

/* ============ 3. Switched on ============ */
$S = '3 Activate';
$clear();
$res = $send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/logins', ['status' => ['1'], 'expected' => 3, 'confirm' => 1, 'email' => 1]);
$activation = MigrationActivation::where('migration_batch_id', $batch->id)->orderByDesc('id')->first();
$landing = $after($res);
foreach ([$sandrine, $collins, $mirabel, $bertrand, $linda] as $s) {
    $s->refresh();
}
step($S, 'The three current students can sign in, each with a temporary password to change', $activation && $activation->students === 3
    && collect([$sandrine, $collins, $mirabel])->every(fn ($s) => (int) $s->login === 1 && $s->must_change_password && (int) $s->activation_id === $activation->id));
step($S, 'The graduate and the leaver still cannot', (int) $bertrand->login === 0 && (int) $linda->login === 0);
step($S, 'Staff land on the group\'s page: 3 to sign in, slips to print', str_contains($landing, '3 logins switched on') && str_contains($landing, 'Print 3 slips') && str_contains($landing, '3 still to sign in'));
$mailed = Mail::sent(App\Mail\SendPassword::class);
step($S, 'Only the student with an email address was emailed, with her matricule and password', $activation->emailed === 1 && $mailed->count() === 1
    && ($mailed->first()->data['student_id'] ?? '') === $sandrine->student_id && Hash::check($mailed->first()->data['password'] ?? '', $sandrine->password));
$slips = (string) $send('GET', '/admin/admission/data-migration/logins/' . $activation->id . '/slips')->getContent();
$pw = [];
foreach ([$sandrine, $collins, $mirabel] as $s) {
    $pw[$s->id] = LoginActivation::slipPassword($s);
}
step($S, 'The slips carry each matricule and a password that really opens the account', substr_count($slips, 'class="slip"') === 3
    && collect([$sandrine, $collins, $mirabel])->every(fn ($s) => str_contains($slips, $s->student_id) && str_contains($slips, $pw[$s->id]) && Hash::check($pw[$s->id], $s->password)));
step($S, 'Slip passwords are 8 characters with no 0/O or 1/l/I to misread', collect($pw)->every(fn ($p) => preg_match('/^[a-hj-km-np-z2-9]{8}$/', $p)), implode(' ', $pw));
$page = $after($send('GET', '/admin/admission/data-migration/batch/' . $batch->id));
step($S, 'The upload can no longer be withdrawn', !str_contains($page, 'Withdraw this upload') && str_contains($page, '3 students of this upload already have a login'));
$facts['activation'] = $activation->id;

/* ============ 4. First sign-in ============ */
$S = '4 First sign-in';
$loose = strtolower(substr($collins->student_id, 0, 5)) . ' ' . substr($collins->student_id, 5);
[$in, $to] = $signIn($loose, $pw[$collins->id]);
step($S, 'Collins signs in with his matricule typed loosely ("' . $loose . '") and the slip password', $in && (int) Auth::guard('student')->id() === $collins->id, $to);
$res = $send('GET', '/student/dashboard');
step($S, 'His dashboard sends him to choose his own password first', $path($res) === '/student/first-password', $path($res));
$res = $send('GET', '/student/transcript');
step($S, 'So does any other page (his transcript)', $path($res) === '/student/first-password');
$res = $send('GET', '/student/first-password');
$html = html_entity_decode(strip_tags((string) $res->getContent()));
step($S, 'The page greets him, shows his matricule and offers an optional email', $res->getStatusCode() === 200 && str_contains($html, 'Welcome, Collins') && str_contains((string) $res->getContent(), $collins->student_id) && str_contains($html, 'Your email address (optional)'));
$clear();
$send('POST', '/student/first-password', ['password' => $pw[$collins->id], 'password_confirmation' => $pw[$collins->id]]);
step($S, 'The slip password is refused as his new one', $collins->fresh()->must_change_password && str_contains($errors(), 'not the one on your slip'), $errors());
$clear();
$send('POST', '/student/first-password', ['password' => 'Bambili2026!', 'password_confirmation' => 'Bambili2026?']);
step($S, 'Two different entries are refused', $collins->fresh()->must_change_password && str_contains($errors(), 'not the same'), $errors());
$clear();
$send('POST', '/student/first-password', ['password' => 'Bambili2026!', 'password_confirmation' => 'Bambili2026!', 'email' => $sandrine->email]);
step($S, 'Another student\'s email is refused', $collins->fresh()->must_change_password && str_contains($errors(), 'belongs to another student'), $errors());
$clear();
$collinsEmail = strtolower('collins.nji' . $TAG . '@example.test');
$res = $send('POST', '/student/first-password', ['password' => 'Bambili2026!', 'password_confirmation' => 'Bambili2026!', 'email' => strtoupper($collinsEmail)]);
$collins->refresh();
step($S, 'His own password and email are saved; he goes on to his portal', !$collins->must_change_password && $collins->email === $collinsEmail && Hash::check('Bambili2026!', $collins->password) && $path($res) === '/student', $path($res));
$res = $send('GET', '/student/transcript');
step($S, 'Other pages open now', $res->getStatusCode() === 200 || !str_contains($path($res), 'first-password'), (string) $res->getStatusCode());

/* ============ 5. From then on ============ */
$S = '5 After';
$studentOut();
[$in] = $signIn($collins->student_id, $pw[$collins->id]);
step($S, 'The slip password no longer works', !$in);
[$in] = $signIn($collinsEmail, 'Bambili2026!');
step($S, 'He signs in with his new email and own password', $in && (int) Auth::guard('student')->id() === $collins->id);
$res = $send('GET', '/student/transcript');
step($S, '... and is not asked to change it again', !str_contains($path($res), 'first-password'));
$studentOut();
[$in] = $signIn($collins->student_id, 'Bambili2026!');
step($S, 'His matricule works as well as the email', $in);
$studentOut();
$slips = (string) $send('GET', '/admin/admission/data-migration/logins/' . $activation->id . '/slips')->getContent();
step($S, 'His slip drops off the print run (2 left)', substr_count($slips, 'class="slip"') === 2 && !str_contains($slips, $collins->student_id));
$page = $after($send('GET', '/admin/admission/data-migration/logins/' . $activation->id));
step($S, 'The group\'s page counts 1 signed in, 2 still to sign in', str_contains($page, '1 has signed in and chosen their own password') && str_contains($page, '2 still to sign in'));

/* ============ 6. A lost slip ============ */
$S = '6 Lost slip';
$clear();
$res = $send('POST', '/admin/admission/data-migration/logins/' . $activation->id . '/student/' . $mirabel->id . '/reissue');
$mirabel->refresh();
$newPw = LoginActivation::slipPassword($mirabel);
$landing = $after($res);
step($S, 'Mirabel lost her slip: she gets a new temporary password, still to be changed', $newPw && $newPw !== $pw[$mirabel->id] && $mirabel->must_change_password && str_contains($landing, 'New password ready for Mirabel'));
[$in] = $signIn($mirabel->student_id, $pw[$mirabel->id]);
step($S, 'The lost slip no longer opens her account', !$in);
[$in] = $signIn($mirabel->student_id, $newPw, 'email');
step($S, 'The new one does, even from an older form that sends it as "email"', $in && (int) Auth::guard('student')->id() === $mirabel->id);
$studentOut();
$one = (string) $send('GET', '/admin/admission/data-migration/logins/' . $activation->id . '/slips?student=' . $mirabel->id)->getContent();
step($S, 'Her single slip prints with the new password', substr_count($one, 'class="slip"') === 1 && str_contains($one, $newPw));
step($S, 'The reissue is kept in the group\'s history', collect($activation->fresh()->history)->where('what', 'reissued')->where('student_id', $mirabel->id)->count() === 1);

/* ============ 7. Staff signed in as the student ============ */
$S = '7 Login as';
Auth::guard('student')->login($sandrine);
$session->put('impersonate_admin_id', $admin->id);
$res = $send('GET', '/student/transcript');
step($S, 'Staff using "Login as student" reach her pages without choosing her password', !str_contains($path($res), 'first-password') && $sandrine->fresh()->must_change_password, $path($res) . ' ' . $res->getStatusCode());
$session->forget('impersonate_admin_id');
$res = $send('GET', '/student/transcript');
step($S, 'Without staff, she is sent to choose it', $path($res) === '/student/first-password');
$studentOut();

/* ============ 8. Any matricule held ============ */
$S = '8 Matricules';
$finder = app(App\Services\Auth\StudentLogin::class);
$grace = Student::find(209);
step($S, 'A returning graduate\'s first matricule (PAX25MBH071) finds her, now PAX26MBB001', $grace && optional($finder->find('PAX25MBH071'))->id === 209 && optional($finder->find('pax26mbb001'))->id === 209);
step($S, 'An email is matched whatever its capitals', $grace && optional($finder->find(strtoupper($grace->email)))->id === 209);
step($S, 'An unknown matricule finds nobody', $finder->find('CAT99Z999') === null);

/* ============ 9. A second group ============ */
$S = '9 Graduates';
$res = $send('GET', '/admin/admission/data-migration/batch/' . $batch->id . '/logins?status[]=2');
step($S, 'Graduates: 1 waiting', str_contains(html_entity_decode(strip_tags((string) $res->getContent())), '1 student will be able to sign in'));
$send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/logins', ['status' => ['2'], 'expected' => 1, 'confirm' => 1]);
$second = MigrationActivation::where('migration_batch_id', $batch->id)->orderByDesc('id')->first();
step($S, 'Bertrand (graduate) switched on as a second group; Linda (left) still waits', $second && $second->id !== $activation->id && (int) $bertrand->fresh()->login === 1 && (int) $linda->fresh()->login === 0 && Mail::sent(App\Mail\SendPassword::class)->count() === 1);
$page = $after($send('GET', '/admin/admission/data-migration/batch/' . $batch->id));
step($S, 'The upload page: 1 of 5 still without a login, both groups listed', str_contains($page, '1 of 5 students from this upload have no login yet') && str_contains($page, 'Groups switched on') && str_contains($page, '#' . $second->id . ' · Graduates'));
$index = (string) $send('GET', '/admin/admission/data-migration')->getContent();
step($S, 'Data migration lists the groups with how many signed in (1 / 3)', str_contains($index, 'Logins switched on') && str_contains($index, '1 / 3'));
$res = $send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/logins', ['status' => ['1'], 'expected' => 0, 'confirm' => 1]);
step($S, 'A group with nobody left waiting cannot be switched on again', MigrationActivation::where('migration_batch_id', $batch->id)->count() === 2);
$facts['second'] = optional($second)->id;

Auth::guard('web')->logout();
$passed = count(array_filter($log, fn ($l) => $l['ok']));
if ($COMMIT && $passed === count($log)) {
    DB::commit();
    echo "\n(committed)\n";
} else {
    DB::rollBack();
    echo "\n(rolled back" . ($COMMIT ? ': not every check passed' : '') . ")\n";
}
if ($OUT) {
    file_put_contents($OUT, json_encode(['facts' => $facts, 'log' => $log], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
echo "\n$passed passed, " . (count($log) - $passed) . " failed\n";
exit(count($log) - $passed > 0 ? 1 : 0);
