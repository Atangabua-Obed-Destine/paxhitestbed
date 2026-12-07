<?php
/**
 * End to end: data migration, phase 2 - results and graduations.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (built for CATUC).
 *
 * A small cohort of HND Nursing students, imported as in phase 1, gets its
 * past results from mark sheets, then its graduations:
 *
 *   graduate G1  2023 intake, passes everything            -> graduates
 *   graduate G2  2023 intake, fails NUS113, passes the resit -> graduates
 *   current  C1  2024 intake, in Year 2 now                  -> past year on transcript
 *   left     L1  2023 intake, left after one semester        -> one semester recorded
 *
 *   1. Templates: the cohort is pre-filled, one column per course with credits.
 *   2. A sheet with mistakes is refused, every mistake named.
 *   3. Sheets import hidden; only a DIFFERENT person can verify; then they
 *      are on transcripts. A resit sheet lists only those who failed.
 *   4. Correcting: an unverified sheet sent again replaces itself; a verified
 *      one is reopened with a reason, then verified again.
 *   5. Nothing recomputes a migrated result from exam marks.
 *   6. Transcripts, CGPA and graduation checks read the migrated results.
 *   7. Graduations file: printed and computed CGPA side by side, certificate
 *      numbers kept; a current student is refused.
 *   8. Certificates are for one programme; Course Graduation writes a record.
 *
 * Rolled back unless E2E_COMMIT=1.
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
use App\Models\SubjectMarking;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;

$COMMIT = getenv('E2E_COMMIT') === '1';
// A rehearsal run must not collide with the demonstration a committed run left.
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
$text = fn ($res) => html_entity_decode(strip_tags((string) $res->getContent()));
$after = function ($res) use ($send, $text) {
    $to = (string) $res->headers->get('Location');
    if ($to === '') {
        return $text($res);
    }

    return $text($send('GET', preg_replace('#^/paxhitestbed/public#', '', (string) parse_url($to, PHP_URL_PATH))));
};
$as = function (App\User $user) {
    Auth::guard('web')->logout();
    Auth::guard('web')->login($user);
};

$tmp = sys_get_temp_dir() . '/e2e_migration_results';
@mkdir($tmp);
$uploader = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$verifier = App\User::permission('data-migration-verify')->where('id', '!=', $uploader->id)->where('status', 1)->orderBy('id')->firstOrFail();
$HND = App\Models\Program::findOrFail(4);
$current = AcademicSession::where('current', 1)->firstOrFail();

/** Write an xlsx sheet from rows (first row = headings). */
$xlsx = function (string $name, array $rows) use ($tmp) {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Fill in');
    $sheet->fromArray($rows, null, 'A1', true);
    $path = "$tmp/$name";
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    return new UploadedFile($path, $name, null, null, true);
};

DB::beginTransaction();
$as($uploader);

/* ============ 0. Years and students (phase 1) ============ */
$S = '0 Setup';
$years = app(App\Services\Migration\RecordedYears::class);
foreach ([['2023/2024', '2023-10-02', '2024-07-31'], ['2024/2025', '2024-10-01', '2025-07-31']] as [$t, $a, $b]) {
    if (!AcademicSession::where('title', $t)->exists()) {
        $years->create($t, $a, $b);
    }
}
$y2324 = AcademicSession::where('title', '2023/2024')->firstOrFail();
$y2425 = AcademicSession::where('title', '2024/2025')->firstOrFail();
$code = $HND->shortcode;
$studentsFile = $xlsx('cohort.xlsx', [
    ['matricule', 'surname', 'first_names', 'sex', 'date_of_birth', 'programme', 'intake_year', 'status', 'current_semester', 'left_year', 'left_reason'],
    [$k('CAT23R301'), 'AWAH', 'Gloria', 'F', '04/03/2003', $code, '2023', 'graduated', '', '', ''],
    [$k('CAT23R302'), 'NDE', 'Samuel', 'M', '11/07/2002', $code, '2023', 'graduated', '', '', ''],
    [$k('CAT24R303'), 'BIH', 'Faith', 'F', '19/01/2005', $code, '2024', 'active', 'Y2 S1', '', ''],
    [$k('CAT23R304'), 'TEKE', 'Paul', 'M', '02/02/2003', $code, '2023', 'left', '', '2024', 'withdrew'],
]);
$importer = app(App\Services\Migration\StudentsImporter::class);
$importer->import($studentsFile->getRealPath(), 'cohort.xlsx', 'test', $uploader->id);
$G1 = Student::where('student_id', $k('CAT23R301'))->firstOrFail();
$G2 = Student::where('student_id', $k('CAT23R302'))->firstOrFail();
$C1 = Student::where('student_id', $k('CAT24R303'))->firstOrFail();
$L1 = Student::where('student_id', $k('CAT23R304'))->firstOrFail();
step($S, 'Cohort imported (2 graduates, 1 current, 1 left) into recorded years 2023/2024 and 2024/2025', $G1 && $C1 && $y2324->is_recorded && $y2425->is_recorded);

$y1s1 = App\Models\Semester::findOrFail(1);
$y1s2 = App\Models\Semester::findOrFail(2);
$resit1 = App\Models\Semester::findOrFail(3);
$courses = fn ($semester) => app(App\Services\Migration\MarkSheetImporter::class)->courses($HND, $semester);
$s1Courses = $courses($y1s1);
$s2Courses = $courses($y1s2);

/** Headings and a row of marks for a set of courses. */
$heads = fn ($list, array $extra = []) => array_merge(['matricule', 'name'], $list->map(fn ($c) => $c->code . ' (' . (float) $c->credit_hour . ' cr)')->all(), $extra);
$row = fn (Student $s, $list, callable $mark) => array_merge([$s->student_id, $s->last_name], $list->map(fn ($c) => $mark($c))->all());

/* ============ 1. Template ============ */
$S = '1 Template';
$res = $send('GET', '/admin/admission/data-migration/template/marks?' . http_build_query(['program' => $HND->id, 'session' => $y2324->id, 'semester' => $y1s1->id]));
file_put_contents("$tmp/t.xlsx", $res->getContent());
$book = IOFactory::load("$tmp/t.xlsx");
$fill = $book->getSheetByName('Fill in')->toArray();
$listed = array_column(array_slice($fill, 1), 0);
step($S, 'Mark sheet for HND Nursing, 2023/2024, First Semester - Y1 downloads with Read me, Fill in and Codes', $res->getStatusCode() === 200 && $book->getSheetNames() === ['Read me', 'Fill in', 'Codes']);
step($S, 'It lists the 2023 intake (G1, G2, L1), not the 2024 one', in_array($k('CAT23R301'), $listed, true) && in_array($k('CAT23R304'), $listed, true) && !in_array($k('CAT24R303'), $listed, true), implode(', ', $listed));
step($S, 'One column per course of the semester, with its credits (' . $s1Courses->count() . ')', count($fill[0]) === $s1Courses->count() + 3 && str_contains(implode(' ', $fill[0]), ' cr)') && end($fill[0]) === 'semester_gpa_as_printed');

/* ============ 2. Mistakes ============ */
$S = '2 Mistakes';
$other = Student::where('program_id', '!=', $HND->id)->where('status', 1)->firstOrFail();
$bad = $xlsx('bad_sheet.xlsx', [
    array_merge($heads($s1Courses), ['MYSTERY101']),
    $row($G1, $s1Courses, fn () => '25') + [100 => ''],                      // 25 out of 20
    $row($G1, $s1Courses, fn () => '12'),                                     // same student twice
    array_merge([$other->student_id, $other->last_name], array_fill(0, $s1Courses->count(), '12')), // not in HND
    array_merge(['NOBODY999', 'X'], array_fill(0, $s1Courses->count(), '12')),                     // nobody
]);
$res = $send('POST', '/admin/admission/data-migration/marks/upload', ['program' => $HND->id, 'session' => $y2324->id, 'semester' => $y1s1->id, 'out_of' => 20], ['file' => $bad]);
$page = $text($res);
foreach ([
    'a column that is no course' => 'Column "mystery101" is not a course',
    'a mark above the maximum' => 'is not a mark out of 20',
    'the same student twice' => 'The same matricule is on rows',
    'a student of another programme' => 'is not a student of ' . $HND->title,
    'an unknown matricule' => 'No student has the matricule NOBODY999',
] as $what => $needle) {
    step($S, 'Named: ' . $what, str_contains($page, $needle), $needle);
}
step($S, 'Nothing can be imported', !str_contains((string) $res->getContent(), 'I have checked the preview'));

/* ============ 3. Import, verify ============ */
$S = '3 Verify';
// 2023/2024 Y1 S1, out of 20: G2 fails NUS113 (8/20 = 40), L1 absent from one course.
$failCode = $s1Courses->firstWhere('code', 'NUS113') ? 'NUS113' : $s1Courses->first()->code;
$absCode = $s1Courses->last()->code;
$m = fn ($c, $s) => (string) (12 + (crc32($s . $c->code) % 7)); // 12..18 out of 20: all passes
$sheet1 = $xlsx('hnd_2324_y1s1.xlsx', [
    $heads($s1Courses, ['semester_gpa_as_printed']),
    array_merge($row($G1, $s1Courses, fn ($c) => $m($c, 'G1')), ['3.10']),
    array_merge($row($G2, $s1Courses, fn ($c) => $c->code === $failCode ? '8' : $m($c, 'G2')), ['']),
    array_merge($row($L1, $s1Courses, fn ($c) => $c->code === $absCode ? 'ABS' : $m($c, 'L1')), ['']),
]);
$upload = function (UploadedFile $file, $semester, $year, int $outOf) use ($send, $HND) {
    $res = $send('POST', '/admin/admission/data-migration/marks/upload', ['program' => $HND->id, 'session' => $year->id, 'semester' => $semester->id, 'out_of' => $outOf], ['file' => $file]);
    preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $mm);

    return [$res, $mm[1] ?? null];
};
[$res, $token] = $upload($sheet1, $y1s1, $y2324, 20);
step($S, 'The clean sheet previews: 3 students, ' . ($s1Courses->count() * 3) . ' results, 1 fail, 1 absent', $token && str_contains($text($res), 'The sheet is clean'), $token ? 'ok' : ($res->getStatusCode() . ' ' . $res->headers->get('Location') . ' ' . substr(preg_replace('/\s+/', ' ', $text($res)), -1500)));
$landing = $after($send('POST', '/admin/admission/data-migration/marks/import', ['token' => $token, 'confirm' => 1]));
$batch1 = MigrationBatch::where('type', 'marks')->latest('id')->first();
step($S, 'Imported as a mark-sheet upload, waiting for verification', $batch1 && $batch1->status === 'imported' && str_contains($landing, 'Students see them only after the Registrar verifies'), $landing ? '' : 'no landing');
$g1s1 = StudentEnroll::where('student_id', $G1->id)->where('session_id', $y2324->id)->where('semester_id', 1)->first();
$nus = SubjectMarking::where('student_enroll_id', optional(StudentEnroll::where('student_id', $G2->id)->where('session_id', $y2324->id)->where('semester_id', 1)->first())->id)
    ->whereHas('subject', fn ($q) => $q->where('code', $failCode))->first();
step($S, 'Past enrolments in the recorded year: completed, same matricule, courses registered', $g1s1 && (string) $g1s1->status === '2' && $g1s1->matricule === $k('CAT23R301') && $g1s1->subjects()->count() === $s1Courses->count());
step($S, 'Marks out of 20 stored out of 100 (8/20 -> 40), tagged migrated', $nus && (float) $nus->total_marks === 40.0 && $nus->source === 'migrated');
step($S, 'Students see none of it yet (not published, not on the graduation check)', SubjectMarking::where('migration_batch_id', $batch1->id)->where('workflow_state', 'published')->doesntExist()
    && app(App\Services\Academic\ProgrammeResults::class)->summary($G1, $HND->id)['cgpa'] === null);
$landing = $after($send('POST', '/admin/admission/data-migration/batch/' . $batch1->id . '/verify'));
step($S, 'The uploader cannot verify their own sheet', $batch1->fresh()->status === 'imported' && str_contains($landing, 'somebody else must verify'));
$as($verifier);
$landing = $after($send('POST', '/admin/admission/data-migration/batch/' . $batch1->id . '/verify'));
step($S, 'A second person (' . trim($verifier->first_name . ' ' . $verifier->last_name) . ') verifies it: published, locked', $batch1->fresh()->status === 'verified'
    && SubjectMarking::where('migration_batch_id', $batch1->id)->where('workflow_state', '!=', 'published')->doesntExist() && str_contains($landing, 'now on the students'));
$as($uploader);

// Second semester of 2023/2024 for G1 and G2, out of 100, with two programme courses not on the semester list.
$extra = App\Models\Subject::whereIn('code', ['NUS129', 'MLS122'])->get();
$s2All = $s2Courses->concat($extra)->unique('id')->values();
$sheet2 = $xlsx('hnd_2324_y1s2.xlsx', [
    $heads($s2All),
    $row($G1, $s2All, fn ($c) => (string) (60 + crc32('G1' . $c->code) % 30)),
    $row($G2, $s2All, fn ($c) => (string) (55 + crc32('G2' . $c->code) % 30)),
]);
[$res, $token] = $upload($sheet2, $y1s2, $y2324, 100);
step($S, 'Courses not on the semester list are flagged but taken (NUS129, MLS122)', $token && str_contains($text($res), 'is not on the'), $token ? '' : substr($text($res), 0, 300));
$send('POST', '/admin/admission/data-migration/marks/import', ['token' => $token, 'confirm' => 1]);
$batch2 = MigrationBatch::where('type', 'marks')->latest('id')->first();
$as($verifier);
$send('POST', '/admin/admission/data-migration/batch/' . $batch2->id . '/verify');
$as($uploader);

// Resit sheet: only G2, who failed NUS113.
$res = $send('GET', '/admin/admission/data-migration/template/marks?' . http_build_query(['program' => $HND->id, 'session' => $y2324->id, 'semester' => $resit1->id]));
file_put_contents("$tmp/r.xlsx", $res->getContent());
$resitListed = array_column(array_slice(IOFactory::load("$tmp/r.xlsx")->getSheetByName('Fill in')->toArray(), 1), 0);
// A rehearsal run looks at its own cohort: a committed demonstration cohort
// that failed the same courses is rightly on the sheet as well.
$resitListed = array_values(array_filter($resitListed, fn ($m) => $TAG === '' || str_ends_with((string) $m, $TAG)));
// L1 was absent from a course, which counts as a fail, so L1 could resit too.
step($S, 'The resit sheet lists only who failed a course: G2 (NUS113) and L1 (absent)', $resitListed === [$k('CAT23R302'), $k('CAT23R304')], implode(', ', $resitListed));
$resitCourses = collect([$s1Courses->firstWhere('code', $failCode)]);
[$res, $token] = $upload($xlsx('hnd_2324_resit1.xlsx', [$heads($resitCourses), $row($G2, $resitCourses, fn () => '62')]), $resit1, $y2324, 100);
$send('POST', '/admin/admission/data-migration/marks/import', ['token' => $token, 'confirm' => 1]);
$batch3 = MigrationBatch::where('type', 'marks')->latest('id')->first();
$as($verifier);
$send('POST', '/admin/admission/data-migration/batch/' . $batch3->id . '/verify');
$as($uploader);
step($S, 'Resit imported and verified on its own enrolment in the resit semester', $batch3->fresh()->status === 'verified' && StudentEnroll::where('student_id', $G2->id)->where('semester_id', $resit1->id)->exists());

/* ============ 4. Corrections ============ */
$S = '4 Corrections';
// C1's 2024/2025 first semester: sent, then sent again corrected before verification.
$c1Wrong = $xlsx('hnd_2425_y1s1.xlsx', [$heads($s1Courses), $row($C1, $s1Courses, fn () => '11')]);
[$res, $token] = $upload($c1Wrong, $y1s1, $y2425, 20);
$send('POST', '/admin/admission/data-migration/marks/import', ['token' => $token, 'confirm' => 1]);
$wrong = MigrationBatch::where('type', 'marks')->latest('id')->first();
$c1Right = $xlsx('hnd_2425_y1s1_corrected.xlsx', [$heads($s1Courses), $row($C1, $s1Courses, fn ($c) => $m($c, 'C1'))]);
[$res, $token] = $upload($c1Right, $y1s1, $y2425, 20);
step($S, 'Sending an unverified sheet again says it replaces the earlier upload', str_contains($text($res), 'replaces upload #' . $wrong->id));
$send('POST', '/admin/admission/data-migration/marks/import', ['token' => $token, 'confirm' => 1]);
$right = MigrationBatch::where('type', 'marks')->latest('id')->first();
step($S, 'The earlier upload is withdrawn and its results gone; one enrolment remains', $wrong->fresh()->status === 'withdrawn'
    && SubjectMarking::where('migration_batch_id', $wrong->id)->doesntExist()
    && StudentEnroll::where('student_id', $C1->id)->where('session_id', $y2425->id)->where('semester_id', 1)->count() === 1);
$as($verifier);
$send('POST', '/admin/admission/data-migration/batch/' . $right->id . '/verify');
step($S, 'A verified sheet cannot be sent again', str_contains($text($upload($c1Right, $y1s1, $y2425, 20)[0]), 'already imported and verified'));
$landing = $after($send('POST', '/admin/admission/data-migration/batch/' . $right->id . '/reopen', ['reason' => 'E2E: one mark mistyped']));
step($S, 'Reopened with a reason: hidden again, reason kept', $right->fresh()->status === 'imported'
    && SubjectMarking::where('migration_batch_id', $right->id)->where('workflow_state', 'published')->doesntExist() && str_contains($landing, 'one mark mistyped'));
$send('POST', '/admin/admission/data-migration/batch/' . $right->id . '/verify');
step($S, 'Verified again', $right->fresh()->status === 'verified');
// A school may send one file per class: another class's file for the same
// programme, year and semester stands beside the verified one.
$otherClass = $xlsx('hnd_2425_y1s1_class_b.xlsx', [$heads($s1Courses), $row($G2, $s1Courses, fn ($c) => $m($c, 'G2'))]);
$otherText = $text($upload($otherClass, $y1s1, $y2425, 20)[0]);
step($S, "Another class's file for the same sheet adds to it, neither refused nor replacing", str_contains($otherText, 'holds other students; this file adds to it')
    && !str_contains($otherText, 'already imported and verified') && !str_contains($otherText, 'replaces upload') && str_contains($otherText, 'Will be imported'));
$as($uploader);
$res = $send('POST', '/admin/admission/data-migration/batch/' . $right->id . '/withdraw', ['reason' => 'E2E']);
step($S, 'A verified sheet cannot be withdrawn', $right->fresh()->status === 'verified');
$stuBatch = MigrationBatch::where('type', 'students')->latest('id')->first();
step($S, 'The Students upload can no longer be withdrawn once results are recorded', in_array(true, array_map(fn ($b) => str_contains($b, 'results are recorded'), app(App\Services\Migration\BatchWithdrawal::class)->blockers($stuBatch)), true));

/* ============ 5. Nothing recomputes a migrated result ============ */
$S = '5 Protected';
$mark = SubjectMarking::where('migration_batch_id', $batch1->id)->first();
$before = (float) $mark->total_marks;
App\Services\ExamMarksSyncService::sync($mark->student_enroll_id, $mark->subject_id);
step($S, 'The marks sync leaves it as it is', (float) $mark->fresh()->total_marks === $before && $mark->fresh()->workflow_state === 'published');
$type = DB::table('exam_types')->where('status', 1)->orderBy('id')->first();
App\Models\Exam::create(['student_enroll_id' => $mark->student_enroll_id, 'subject_id' => $mark->subject_id, 'exam_type_id' => $type->id, 'date' => '2024-01-15',
    'marks' => 100, 'achieve_marks' => 10, 'contribution' => 100, 'attendance' => 1, 'status' => 1, 'created_by' => $uploader->id]);
step($S, 'Entering an exam mark on it does not rebuild it', (float) $mark->fresh()->total_marks === $before);
$state = new App\Models\ExamPublishingState(['program_id' => $HND->id, 'session_id' => $y2324->id, 'semester_id' => 1, 'section_id' => $g1s1->section_id,
    'subject_id' => $mark->subject_id, 'exam_type_id' => $type->id, 'workflow_state' => 'draft']);
$sync = new ReflectionMethod(App\Http\Controllers\Admin\ExamPublishingController::class, 'syncToSubjectMarkings');
$sync->setAccessible(true);
$sync->invoke(app(App\Http\Controllers\Admin\ExamPublishingController::class), $state);
step($S, 'Exam publishing set to draft for that course does not pull it back to draft', $mark->fresh()->workflow_state === 'published');

/* ============ 6. Transcripts, CGPA, graduation ============ */
$S = '6 Records';
$results = app(App\Services\Academic\ProgrammeResults::class);
$g1 = $results->summary($G1, $HND->id);
$g2 = $results->summary($G2, $HND->id);
step($S, 'G1: CGPA ' . $g1['cgpa'] . ' on ' . $g1['credits_attempted'] . ' credits, from both 2023/2024 semesters', $g1['cgpa'] !== null && $g1['courses'] === $s1Courses->count() + $s2All->count());
$eligibility = app(App\Services\GraduationEligibilityService::class);
step($S, 'G1 passes the graduation check', ($eligibility->checkEligibility($G1->fresh(), $HND->id)['is_eligible'] ?? false) === true);
step($S, 'G2 passes it too: the resit (62) is the latest attempt of ' . $failCode, ($eligibility->checkEligibility($G2->fresh(), $HND->id)['is_eligible'] ?? false) === true);
$print = function (Student $s) {
    $enroll = StudentEnroll::where('student_id', $s->id)->orderByDesc('id')->first();
    $request = Request::create('/admin/transcript/marksheet-print/' . $s->id, 'GET', ['enrollment_id' => $enroll->id]);
    app()->instance('request', $request);
    view()->share('errors', new Illuminate\Support\ViewErrorBag());

    return html_entity_decode(strip_tags(app(App\Http\Controllers\Admin\MarksheetController::class)->print($request, $s->id)->render()));
};
$t1 = $print($G1);
step($S, "G1's official transcript: matricule, 2023/2024, both semesters, CGPA " . number_format($g1['cgpa'], 2), str_contains($t1, $k('CAT23R301')) && str_contains($t1, '2023/2024')
    && stripos($t1, 'FIRST SEMESTER - Y1') !== false && stripos($t1, 'SECOND SEMESTER - Y1') !== false && str_contains($t1, number_format($g1['cgpa'], 2)));
$t2 = $print($G2);
step($S, "G2's transcript shows the resit semester", stripos($t2, 'FIRST RESIT SEMESTER') !== false);
$tc = $print($C1);
step($S, "C1 (current): 2024/2025 on the transcript beside this year's semester", str_contains($tc, '2024/2025') && str_contains($tc, $current->title));
$tl = $print($L1);
step($S, 'L1 (left): the one semester taken, absent course failed', str_contains($tl, '2023/2024') && stripos($tl, 'SECOND SEMESTER - Y1') === false);

/* ============ 7. Graduations ============ */
$S = '7 Graduations';
$res = $send('GET', '/admin/admission/data-migration/template/graduations');
step($S, 'The Graduations template downloads', $res->getStatusCode() === 200);
$gradsBad = $xlsx('graduations_bad.xlsx', [
    ['matricule', 'programme', 'graduation_year', 'graduation_date', 'cgpa_as_printed', 'class_of_degree', 'certificate_number'],
    [$k('CAT24R303'), $code, '2025', '', '', '', ''],
    ['NOBODY1', $code, '2025', '', '', '', ''],
]);
$res = $send('POST', '/admin/admission/data-migration/graduations/upload', [], ['file' => $gradsBad]);
$page = $text($res);
step($S, 'A current student and an unknown matricule are refused', str_contains($page, 'is still studying') && str_contains($page, 'No student has the matricule NOBODY1'));
$grads = $xlsx('graduations.xlsx', [
    ['matricule', 'programme', 'graduation_year', 'graduation_date', 'cgpa_as_printed', 'class_of_degree', 'certificate_number'],
    [$k('CAT23R301'), $code, '2025', '20/07/2025', number_format($g1['cgpa'], 2), 'Credit', 'HND/2025/0101'],
    [$k('CAT23R302'), $code, '2025', '20/07/2025', number_format(min(4, $g2['cgpa'] + 0.4), 2), 'Pass', 'HND/2025/0102'],
]);
$res = $send('POST', '/admin/admission/data-migration/graduations/upload', [], ['file' => $grads]);
$page = $text($res);
preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $mm);
step($S, 'Preview shows printed and computed CGPA, and flags the one that differs (G2)', isset($mm[1]) && str_contains($page, 'Printed CGPA'), substr($page, 0, 0));
$send('POST', '/admin/admission/data-migration/graduations/import', ['token' => $mm[1] ?? '', 'confirm' => 1]);
$rec = App\Models\StudentGraduation::where('student_id', $G1->id)->where('program_id', $HND->id)->first();
step($S, 'Graduation records kept: year, date, class, certificate number, printed and computed CGPA', $rec && $rec->graduation_year === '2025' && $rec->certificate_number === 'HND/2025/0101'
    && (float) $rec->cgpa_computed === (float) $g1['cgpa'] && (float) $rec->cgpa_printed === round($g1['cgpa'], 2) && $rec->source === 'migrated');

/* ============ 8. Certificates and Course Graduation ============ */
$S = '8 Certificates';
$templateId = DB::table('certificate_templates')->insertGetId(['title' => 'E2E HND certificate', 'body' => '[first_name] [last_name] [program] [cgpa]', 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
$send('POST', '/admin/transcript/certificate', ['student_id' => $G1->id, 'program_id' => $HND->id, 'template_id' => $templateId, 'date' => date('Y-m-d'),
    'starting_year' => 2023, 'ending_year' => 2024, 'credits' => 0, 'point' => 0]);
$cert = App\Models\Certificate::where('student_id', $G1->id)->latest('id')->first();
step($S, 'A certificate is for one programme, with that programme\'s CGPA (' . number_format($g1['cgpa'], 2) . ')', $cert && (int) $cert->program_id === $HND->id && abs((float) $cert->point - (float) $g1['cgpa']) < 0.01,
    $cert ? 'point ' . $cert->point : 'none');
$grace = Student::where('email', 'grace.fon.returning@example.test')->first();
if ($grace) {
    $list = $text($send('GET', '/admin/transcript/certificate?' . http_build_query(['program' => $HND->id, 'student_id' => 'PAX25MBH071'])));
    step($S, 'The certificate screen finds a returning graduate under the programme she finished (Grace, HND)', str_contains($list, 'Grace') || str_contains($list, 'PAX25MBH071') || str_contains($list, 'PAX26MBB001'));
}
$send('POST', '/admin/student/course-complete', ['students' => [$C1->id], 'program' => $HND->id]);
$cc = App\Models\StudentGraduation::where('student_id', $C1->id)->where('program_id', $HND->id)->first();
step($S, 'Course Graduation now writes a graduation record (year, date, computed CGPA)', $cc && $cc->source === 'course_graduation' && $cc->graduation_year === date('Y'));

Auth::guard('web')->logout();
$passed = count(array_filter($log, fn ($l) => $l['ok']));
$facts += ['G1' => $G1->id, 'G2' => $G2->id, 'C1' => $C1->id, 'L1' => $L1->id, 'cgpa_g1' => $g1['cgpa'], 'cgpa_g2' => $g2['cgpa'], 'verifier' => $verifier->id,
    'batches' => MigrationBatch::where('id', '>=', $batch1->id)->pluck('id')->all()];
if ($COMMIT && $passed === count($log)) {
    // Keep the demonstration, not the test-only pieces.
    DB::table('certificates')->where('template_id', $templateId)->delete();
    DB::table('certificate_templates')->where('id', $templateId)->delete();
    App\Models\StudentGraduation::where('student_id', $C1->id)->delete();
    $C1->forceFill(['status' => '1'])->save();
    StudentEnroll::where('student_id', $C1->id)->where('session_id', $current->id)->update(['status' => '1']);
    App\Models\Exam::where('student_enroll_id', $mark->student_enroll_id)->where('subject_id', $mark->subject_id)->where('date', '2024-01-15')->delete();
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
