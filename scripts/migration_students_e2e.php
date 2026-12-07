<?php
/**
 * End to end: data migration, phase 1 - past years and students.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (built for CATUC).
 *
 *   1. Staff set up two recorded past years; a recorded year can never be made
 *      current, and a year that is not in the past is refused.
 *   2. The Students template downloads: Read me, Fill in, Codes.
 *   3. A file full of mistakes (CSV, semicolons, French headings) is checked:
 *      every mistake is named, nothing can be imported, nothing is written.
 *   4. A clean file (Excel) is checked, previewed and imported: current
 *      students enrolled in their semester with this year's fees, graduates and
 *      leavers recorded, nobody able to sign in.
 *   5. The same file again creates nothing.
 *   6. The upload is withdrawn: everything it made is gone, the receivables
 *      ledger still agrees with the fees.
 *   7. Withdrawal is refused once a student has a login.
 *   8. Two fixes found while planning: a fee's configured due date lands in the
 *      enrolment's academic year (it used to be year 0001), and "Send
 *      password" names the student properly.
 *
 * Mail is faked. Everything is rolled back unless E2E_COMMIT=1, which keeps
 * the recorded years and one imported upload for a demonstration.
 *
 * Usage: php scripts/migration_students_e2e.php
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MigrationBatch;
use App\Models\Session as AcademicSession;
use App\Models\Student;
use App\Models\StudentEnroll;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

$COMMIT = getenv('E2E_COMMIT') === '1';
// A rehearsal run must not collide with the demonstration students a committed
// run left behind: its matricules and e-mails carry a suffix of their own.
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
$page = function ($res) {
    return html_entity_decode(strip_tags((string) $res->getContent()));
};
$flash = function () use ($session) {
    $out = [];
    foreach ((array) $session->get('flasher::envelopes', []) as $e) {
        $out[] = method_exists($e, 'getMessage') ? $e->getMessage() : '';
    }
    if ($errors = $session->get('errors')) {
        $out = array_merge($out, $errors->getBag('default')->all());
    }

    return implode(' | ', $out);
};
// Messages show on the page a redirect lands on, so read that page too.
$after = function ($res) use ($send) {
    $to = (string) $res->headers->get('Location');
    if ($to === '') {
        return html_entity_decode(strip_tags((string) $res->getContent()));
    }
    $path = parse_url($to, PHP_URL_PATH);
    $path = preg_replace('#^/paxhitestbed/public#', '', (string) $path);

    return html_entity_decode(strip_tags((string) $send('GET', $path)->getContent()));
};
$clear = function () use ($session) {
    $session->forget('flasher::envelopes');
    $session->forget('errors');
};

$tmp = sys_get_temp_dir() . '/e2e_migration';
@mkdir($tmp);
$admin = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$HND = App\Models\Program::findOrFail(4);
$current = AcademicSession::where('current', 1)->firstOrFail();
$tieBefore = app(App\Services\Accounting\FeeAccrual::class)->tieOut();

DB::beginTransaction();
Auth::guard('web')->login($admin);

/* ============ 1. Recorded years ============ */
$S = '1 Years';
$years = [['2023/2024', '2023-10-02', '2024-07-31'], ['2024/2025', '2024-10-01', '2025-07-31']];
foreach ($years as [$title, $start, $end]) {
    if (!AcademicSession::where('title', $title)->exists()) {
        $send('POST', '/admin/admission/data-migration/years', ['title' => $title, 'start_date' => $start, 'end_date' => $end]);
    }
}
$recorded = AcademicSession::whereIn('title', ['2023/2024', '2024/2025'])->get();
step($S, 'Two past years set up on Data migration, marked recorded, not current, nothing opened', $recorded->count() === 2
    && $recorded->every(fn ($y) => $y->is_recorded && !$y->current && !$y->applications_open && !$y->progression_open));
step($S, 'The current year is still ' . $current->title, (int) AcademicSession::where('current', 1)->value('id') === $current->id);
$clear();
$landing = $after($send('POST', '/admin/admission/data-migration/years', ['title' => '2026/2027 copy', 'start_date' => '2026-11-01', 'end_date' => '2027-06-30']));
step($S, 'A year that is not in the past is refused, with the reason', !AcademicSession::where('title', '2026/2027 copy')->exists() && str_contains($landing, 'must end before the current year'));
$clear();
$send('GET', '/admin/academic/session-current/' . $recorded->first()->id);
step($S, 'A recorded year cannot be made the current year', (int) AcademicSession::where('current', 1)->value('id') === $current->id && !$recorded->first()->fresh()->current);
$clear();

/* ============ 2. Template ============ */
$S = '2 Template';
$res = $send('GET', '/admin/admission/data-migration/template/students');
$templatePath = "$tmp/template.xlsx";
file_put_contents($templatePath, $res->getContent());
$book = IOFactory::load($templatePath);
$names = $book->getSheetNames();
$headings = $book->getSheetByName('Fill in')->rangeToArray('A1:R1')[0];
$codes = json_encode($book->getSheetByName('Codes')->toArray());
step($S, 'The Students template downloads as Excel with Read me, Fill in and Codes', $res->getStatusCode() === 200 && $names === ['Read me', 'Fill in', 'Codes'], implode(', ', $names));
step($S, 'Its columns start matricule*, surname*, first_names*, and required ones are starred', ($headings[0] ?? '') === 'matricule*' && in_array('programme*', $headings, true) && in_array('email', $headings, true));
step($S, 'Codes lists this school\'s programmes with their semesters (' . $HND->shortcode . ': Y1 S1, Y1 S2, Y2 S1)', str_contains($codes, $HND->shortcode) && str_contains($codes, 'Y1 S1, Y1 S2, Y2 S1'));

/* ============ 3. A file full of mistakes ============ */
$S = '3 Mistakes';
$brendaEmail = Student::where('student_id', 'PAX25MBH070')->value('email');
$bad = "sep=;\n" . implode(';', ['Matricule', 'Nom', 'Prénoms', 'Sexe', 'Date de naissance', 'Filière', 'Année d\'entrée', 'Statut', 'Semestre actuel', 'E-mail']) . "\n"
    . implode("\n", [
        'CAT21X001;NGU;Paul;M;12/03/2001;NOPE-PROG;2021;graduated;;',          // unknown programme
        'CAT22X002;TANYI;Mary;F;;' . $HND->shortcode . ';2022;graduated;;',      // no date of birth
        'CAT23X003;EBOT;John;M;01/01/2003;' . $HND->shortcode . ';2023;active;;', // current, no semester
        'CAT23X004;ASHU;Rita;F;05/05/2003;' . $HND->shortcode . ';2023;active;Y1 S1;' . $brendaEmail, // e-mail taken
        'CAT23X004;BIH;Clara;F;06/06/2003;' . $HND->shortcode . ';2023;graduated;;', // same matricule twice
        'PAX26MBB001;MBAH;Eric;M;07/07/2002;' . $HND->shortcode . ';2022;graduated;;', // someone else's matricule
        'CAT23X007;KUM;Ivo;X;31/02/2003;' . $HND->shortcode . ';2023;studying-ish;;', // bad sex, impossible date, bad status
    ]) . "\n";
$badPath = "$tmp/bad.csv";
file_put_contents($badPath, mb_convert_encoding($bad, 'Windows-1252', 'UTF-8'));
$studentsBefore = Student::count();
$res = $send('POST', '/admin/admission/data-migration/upload', [], ['file' => new UploadedFile($badPath, 'eleves_anciens.csv', 'text/csv', null, true)]);
$html = $page($res);
step($S, 'A semicolon CSV with French headings and old Windows encoding is read', $res->getStatusCode() === 200 && str_contains($html, 'Check before importing'), (string) $res->getStatusCode());
$expect = [
    'unknown programme' => 'programme "NOPE-PROG" is not one of the codes',
    'missing date of birth' => 'date_of_birth is empty',
    'current student without a semester' => 'current_semester is needed for a current student',
    'e-mail already used' => 'is already used by',
    'same matricule twice in the file' => 'The same matricule CAT23X004 is on rows',
    "someone else's matricule" => 'matricule PAX26MBB001 already belongs to Grace Fon',
    'sex not M or F' => 'sex must be M or F',
    'impossible date' => 'date_of_birth "31/02/2003" is not a date',
    'unknown status' => 'status must be active, graduated or left',
];
foreach ($expect as $what => $text) {
    step($S, 'Named: ' . $what, str_contains($html, $text), $text);
}
step($S, 'Nothing can be imported, and nothing was written', !str_contains($html, 'I have checked the preview') && Student::count() === $studentsBefore && str_contains($html, 'rows must be corrected'));

/* ============ 4. A clean file ============ */
$S = '4 Import';
$book = new Spreadsheet();
$sheet = $book->getActiveSheet();
$sheet->setTitle('Fill in');
$rows = [
    ['matricule*', 'surname*', 'First name', 'sex*', 'DOB', 'nationality', 'phone', 'email', 'national_id', 'programme*', 'intake_year*', 'status*', 'current_semester', 'left_year', 'left_reason', 'guardian_name', 'guardian_phone', 'address'],
    [$k('CAT26X101'), 'NKENG', 'Divine Ayuk', 'F', '14/02/2007', 'Cameroonian', '677100101', 'divine.nkeng' . $TAG . '@example.test', '', $HND->shortcode, '2026', 'active', 'Y1 S1', '', '', 'Ayuk Nkeng', '677100100', 'Bambili'],
    [$k('CAT25X102'), 'TABI', 'Emmanuel', 'M', '03/09/2005', 'Cameroonian', '677100102', '', '', $HND->shortcode, '2025', 'active', 'Year 1 Second', '', '', '', '', ''],
    [$k('CAT24X103'), 'ACHO', 'Blessing Mbi', 'F', '22/11/2004', 'Cameroonian', '', '', '', strtolower($HND->shortcode), '2024', 'Actif', 'Y2 S1', '', '', '', '', ''],
    [$k('CAT22X104'), 'FORBI', 'Julius', 'M', 37123, 'Cameroonian', '', 'julius.forbi' . $TAG . '@example.test', '', $HND->shortcode, '2022', 'graduated', '', '', '', '', '', ''],
    [$k('CAT21X105'), 'MANGA', 'Esther', 'F', '1999-07-30', 'Cameroonian', '', '', '', $HND->shortcode, '2021', 'Diplômé', '', '', '', '', '', ''],
    [$k('CAT23X106'), 'TATA', 'Peter', 'M', '10/10/2003', 'Cameroonian', '', '', '', $HND->shortcode, '2023', 'left', '', '2024', 'withdrew', '', '', ''],
    [$k('CAT24X107'), 'BIH', 'Rose', 'F', '05/01/2004', 'Cameroonian', '', '', '', $HND->shortcode, '2024', 'left', '', '2025', '', '', '', ''],
];
$sheet->fromArray($rows, null, 'A1', true);
$goodPath = "$tmp/catuc_students.xlsx";
IOFactory::createWriter($book, 'Xlsx')->save($goodPath);

$res = $send('POST', '/admin/admission/data-migration/upload', [], ['file' => new UploadedFile($goodPath, 'catuc_students.xlsx', null, null, true)]);
$html = (string) $res->getContent();
preg_match('/name="token" value="([0-9a-f-]{36})"/', $html, $m);
$token = $m[1] ?? null;
$text = $page($res);
step($S, 'The clean Excel file previews: 7 new students (3 current, 2 graduated, 2 left), nothing to correct', $token !== null && str_contains($html, 'Import 7 students') && str_contains($text, 'The file is clean'), $token ? 'token ' . substr($token, 0, 8) : substr($text, 0, 200));
step($S, 'French and mixed-case values are understood (Actif, Diplômé, "Year 1 Second", a lower-case programme code, an Excel date number)', str_contains($text, 'Y1 S2') || str_contains($text, 'SECOND SEMESTER - Y1'));
step($S, 'A student who left without a reason is a warning, not an error', str_contains($text, 'No left_reason given'));
step($S, 'Still nothing written at preview', Student::count() === $studentsBefore);

$clear();
$res = $send('POST', '/admin/admission/data-migration/import', ['token' => $token, 'confirm' => 1]);
$landing = $after($res);
$batch = MigrationBatch::latest('id')->first();
$imported = Student::whereIn('student_id', array_column(array_slice($rows, 1), 0))->get()->keyBy('student_id');
step($S, 'Imported as one upload; staff are told what was created', $batch && $batch->type === 'students' && $imported->count() === 7 && str_contains($landing, 'Imported 7 students (3 current, 2 graduated, 2 left)'));
step($S, 'Matricules kept exactly as in the file', $imported->keys()->sort()->values()->all() === collect(array_column(array_slice($rows, 1), 0))->sort()->values()->all());
step($S, 'Statuses: current = active, graduated = passed out, left = inactive with year and reason',
    (string) $imported[$k('CAT26X101')]->status === '1' && (string) $imported[$k('CAT22X104')]->status === '2' && (string) $imported[$k('CAT23X106')]->status === '0'
    && $imported[$k('CAT23X106')]->left_year === '2024' && $imported[$k('CAT23X106')]->left_reason === 'withdrew');
step($S, 'Students without an e-mail are accepted (no address made up)', $imported[$k('CAT25X102')]->email === null && $imported[$k('CAT21X105')]->email === null);
step($S, 'Dates read right: day first, ISO, and an Excel date number', (string) $imported[$k('CAT26X101')]->dob === '2007-02-14' && (string) $imported[$k('CAT21X105')]->dob === '1999-07-30'
    && (string) $imported[$k('CAT22X104')]->dob === \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject(37123)->format('Y-m-d'));
$intakes = App\Models\Batch::whereIn('title', ['2021', '2022', '2023', '2024', '2026'])->pluck('title')->sort()->values()->all();
step($S, 'Each student is in the batch of their intake year (made where the school had none)', $imported[$k('CAT21X105')]->batch_id && optional($imported[$k('CAT21X105')]->batch)->title === '2021' && count($intakes) === 5, implode(', ', $intakes));
$enrolls = StudentEnroll::whereIn('student_id', $imported->pluck('id'))->get();
step($S, 'Only the 3 current students are enrolled: in the current year, in the semester given, active', $enrolls->count() === 3
    && $enrolls->every(fn ($e) => (int) $e->session_id === $current->id && (string) $e->status === '1' && $e->matricule === optional($imported->firstWhere('id', $e->student_id))->student_id)
    && (int) $enrolls->firstWhere('student_id', $imported[$k('CAT24X103')]->id)->semester_id === 17
    && (int) $enrolls->firstWhere('student_id', $imported[$k('CAT25X102')]->id)->semester_id === 2);
$y1s1 = $enrolls->firstWhere('student_id', $imported[$k('CAT26X101')]->id);
step($S, 'They are registered for their semester\'s compulsory courses (11 in Y1 S1)', $y1s1 && $y1s1->subjects()->count() === 11, (string) optional($y1s1)->subjects()->count());
$fees = App\Models\Fee::whereIn('student_enroll_id', $enrolls->pluck('id'))->with('category')->get();
// Y2 S1 raises only the first instalment here: the testbed has no Year 2
// Second Semester for the second one to belong to.
step($S, "This year's fees raised by the normal rules (Y1 S1: both instalments; Y1 S2: the second; Y2 S1: the first, as the testbed has no Y2 S2)", $fees->count() === 4,
    $fees->map(fn ($f) => optional($f->category)->title . ' ' . (int) $f->fee_amount . ' due ' . $f->due_date)->implode('; '));
step($S, 'No fee is due outside the current academic year', $fees->every(fn ($f) => $f->due_date >= $current->start_date && $f->due_date <= $current->end_date));
step($S, 'No enrolment or fee lands in a recorded year', !StudentEnroll::whereIn('session_id', $recorded->pluck('id'))->whereIn('student_id', $imported->pluck('id'))->exists());
step($S, 'Every login is switched off until activation', $imported->every(fn ($s) => (int) $s->login === 0));
Auth::guard('web')->logout();
$send('POST', '/student/login', ['email' => 'divine.nkeng' . $TAG . '@example.test', 'password' => 'anything1']);
step($S, 'A migrated student cannot sign in yet', !Auth::guard('student')->check());
Auth::guard('web')->login($admin);
$facts['batch'] = $batch->id;
$facts['students'] = $imported->map(fn ($s) => ['id' => $s->id, 'status' => $s->status])->all();
$batchPage = $page($send('GET', '/admin/admission/data-migration/batch/' . $batch->id));
step($S, 'The upload page lists its students and offers withdrawal', str_contains($batchPage, $k('CAT26X101')) && str_contains($batchPage, 'Withdraw this upload'));

/* ============ 5. The same file again ============ */
$S = '5 Again';
$res = $send('POST', '/admin/admission/data-migration/upload', [], ['file' => new UploadedFile($goodPath, 'catuc_students.xlsx', null, null, true)]);
$again = $page($res);
step($S, 'Sending the same file again: all 7 are "already here", nothing to import', str_contains($again, 'Already here: skipped') && !str_contains((string) $res->getContent(), 'I have checked the preview'));

/* ============ 6. Withdraw ============ */
$S = '6 Withdraw';
$clear();
$landing = $after($send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/withdraw', ['reason' => 'E2E: test of withdrawal']));
$left = Student::whereIn('student_id', $imported->keys())->count();
step($S, 'Withdrawn: every student, enrolment and fee of the upload is gone', $left === 0 && !StudentEnroll::whereIn('id', $enrolls->pluck('id'))->exists() && !App\Models\Fee::whereIn('id', $fees->pluck('id'))->exists() && str_contains($landing, 'everything it created is gone'));
step($S, 'The upload stays on the list, marked withdrawn with the reason', $batch->fresh()->status === 'withdrawn' && $batch->fresh()->withdraw_reason === 'E2E: test of withdrawal');
$tieAfter = app(App\Services\Accounting\FeeAccrual::class)->tieOut();
step($S, 'The receivables ledger still agrees with the fees', ($tieAfter['agrees'] ?? false) && abs(($tieAfter['ledger'] ?? 0) - ($tieBefore['ledger'] ?? 0)) < 0.01, json_encode($tieAfter));

/* ============ 7. Withdrawal refused once used ============ */
$S = '7 Locked';
$clear();
$res = $send('POST', '/admin/admission/data-migration/upload', [], ['file' => new UploadedFile($goodPath, 'catuc_students.xlsx', null, null, true)]);
preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $m);
$send('POST', '/admin/admission/data-migration/import', ['token' => $m[1] ?? '', 'confirm' => 1]);
$batch2 = MigrationBatch::latest('id')->first();
step($S, 'Imported again after the withdrawal', $batch2->id !== $batch->id && Student::whereIn('student_id', $imported->keys())->count() === 7);
$one = Student::where('student_id', $k('CAT26X101'))->first();
$one->forceFill(['login' => 1])->save();
$clear();
$send('POST', '/admin/admission/data-migration/batch/' . $batch2->id . '/withdraw', ['reason' => 'E2E']);
$lockedPage = $page($send('GET', '/admin/admission/data-migration/batch/' . $batch2->id));
step($S, 'Once a student has a login, withdrawal is refused and the page says why', $batch2->fresh()->status === 'imported' && str_contains($lockedPage, 'already has a login') && !str_contains($lockedPage, 'Withdraw this upload'));
$one->forceFill(['login' => 0])->save();
$facts['batch'] = $batch2->id;

/* ============ 8. Two fixes ============ */
$S = '8 Fixes';
$config = App\Models\ProgramSemesterFee::where('program_id', $HND->id)->where('semester_id', 1)->first();
$config->forceFill(['due_month' => 11, 'due_day' => 15])->save();
$clear();
$send('POST', '/admin/admission/student', ['faculty' => $HND->faculty_id, 'batch' => App\Models\Batch::where('title', '2026')->value('id'), 'program' => $HND->id, 'session' => $current->id,
    'semester' => 1, 'section' => 1, 'first_name' => 'Fixcheck', 'last_name' => 'DUEDATE', 'email' => '', 'phone' => '677999000', 'gender' => 1, 'dob' => '2006-01-01', 'admission_date' => date('Y-m-d')]);
$made = Student::where('first_name', 'Fixcheck')->first();
$madeFee = $made ? App\Models\Fee::whereIn('student_enroll_id', $made->studentEnrolls()->pluck('id'))->where('category_id', $config->fees_category_id)->first() : null;
step($S, 'A student created without an e-mail on Registration is accepted', $made !== null && $made->email === null, $flash());
step($S, 'A configured due date (15 Nov) lands in the enrolment\'s academic year, not year 0001', $madeFee && str_starts_with((string) $madeFee->due_date, '2026-11-15'), (string) optional($madeFee)->due_date);
$withPassword = Student::where('student_id', 'PAX25MBH070')->first();
$send('POST', '/admin/admission/student-send-password/' . $withPassword->id);
$mailed = Mail::sent(App\Mail\SendPassword::class)->first();
step($S, '"Send password" names the student by first name and surname', $mailed && ($mailed->data['name'] ?? '') === $withPassword->first_name . ' ' . $withPassword->last_name, $mailed ? ($mailed->data['name'] ?? '') : 'not sent');

Auth::guard('web')->logout();
$passed = count(array_filter($log, fn ($l) => $l['ok']));
if ($COMMIT && $passed === count($log)) {
    // Keep the demonstration: recorded years and the second upload. Undo the
    // fix checks, which are not demonstration data.
    $config->forceFill(['due_month' => null, 'due_day' => null])->save();
    if ($made) {
        App\Models\Fee::whereIn('student_enroll_id', $made->studentEnrolls()->pluck('id'))->get()->each->delete();
        $made->studentEnrolls()->get()->each(function ($e) { $e->subjects()->detach(); $e->delete(); });
        $made->delete();
    }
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
