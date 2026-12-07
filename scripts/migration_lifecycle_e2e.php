<?php
/**
 * End to end: a migrated student's studies carry on.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (built for CATUC).
 *
 * Phases 1-3 brought students, past results and logins in. This asks the
 * question that matters after go-live: does the system treat a migrated
 * history exactly like one it recorded itself?
 *
 *   M1  2024 intake, studying, now in Year 2 First Semester (2026/2027).
 *       2024/2025 Y1 S1  fails NUS111 (42) and NUS113 (35), GECC101 49.6
 *       2024/2025 resit  passes NUS111 (58), fails NUS113 again (30)
 *       2024/2025 Y1 S2  fails NUS121 (40)
 *   G1  2023 intake, graduated (all passed), signs in to see the transcript.
 *
 *   1. Courses validated vs still owed: NUS113 and NUS121 owed; NUS111
 *      (passed at resit) and GECC101 (rounds to 50) validated.
 *   2. Course registration this semester offers the First Semester carry-over
 *      (NUS113) and nothing already validated; the student registers it.
 *   3. Staff see the same carry-overs; the graduation check holds them back.
 *   4. A carry-over passed this year is validated and leaves every list.
 *   5. A migrated graduate or leaver can still open the portal to read
 *      results, without a platform fee for years the school did not run here.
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
use App\Models\Subject;
use App\Models\SubjectMarking;
use App\Services\Academic\OutstandingCourses;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;

$COMMIT = getenv('E2E_COMMIT') === '1';
$TAG = $COMMIT ? '' : 'T' . date('His');
$k = fn (string $matricule) => $matricule . $TAG;
$log = [];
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
$text = fn ($res) => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $res->getContent())));
$where = fn ($res) => (string) parse_url((string) $res->headers->get('Location'), PHP_URL_PATH);
$asStaff = function (App\User $user) {
    Auth::guard('student')->logout();
    Auth::guard('web')->login($user);
};
$asStudent = function (Student $student) use ($session) {
    Auth::guard('web')->logout();
    $session->forget('selected_enrollment_id');
    Auth::guard('student')->login($student);
};

$tmp = sys_get_temp_dir() . '/e2e_migration_lifecycle';
@mkdir($tmp);
$uploader = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$verifier = App\User::permission('data-migration-verify')->where('id', '!=', $uploader->id)->where('status', 1)->orderBy('id')->firstOrFail();
$HND = App\Models\Program::findOrFail(4);
$current = AcademicSession::where('current', 1)->firstOrFail();
$y1s1 = App\Models\Semester::findOrFail(1);
$y1s2 = App\Models\Semester::findOrFail(2);
$resit1 = App\Models\Semester::findOrFail(3);
$y2s1 = App\Models\Semester::findOrFail(17);
$importer = app(App\Services\Migration\MarkSheetImporter::class);
$s1Courses = $importer->courses($HND, $y1s1);
$s2Courses = $importer->courses($HND, $y1s2);
$code = fn (string $c) => Subject::where('code', $c)->firstOrFail();

$xlsx = function (string $name, array $rows) use ($tmp) {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->getActiveSheet()->setTitle('Fill in')->fromArray($rows, null, 'A1', true);
    $path = "$tmp/$name";
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    return new UploadedFile($path, $name, null, null, true);
};
$heads = fn ($list) => array_merge(['matricule', 'name'], $list->map(fn ($c) => $c->code)->all());
$row = fn (Student $s, $list, callable $mark) => array_merge([$s->student_id, $s->last_name], $list->map(fn ($c) => $mark($c))->all());
/** Upload, import and have a second person verify one mark sheet. */
$sheet = function (string $name, array $rows, $semester, $year) use ($send, $xlsx, $HND, $asStaff, $uploader, $verifier) {
    $asStaff($uploader);
    $res = $send('POST', '/admin/admission/data-migration/marks/upload', ['program' => $HND->id, 'session' => $year->id, 'semester' => $semester->id, 'out_of' => 100], ['file' => $xlsx($name, $rows)]);
    preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $mm);
    if (empty($mm[1])) {
        return null;
    }
    $send('POST', '/admin/admission/data-migration/marks/import', ['token' => $mm[1], 'confirm' => 1]);
    $batch = MigrationBatch::where('type', 'marks')->latest('id')->first();
    $asStaff($verifier);
    $send('POST', '/admin/admission/data-migration/batch/' . $batch->id . '/verify');

    return $batch->fresh();
};

DB::beginTransaction();
$asStaff($uploader);

/* ============ 0. Migrated history ============ */
$S = '0 History';
$years = app(App\Services\Migration\RecordedYears::class);
foreach ([['2023/2024', '2023-10-02', '2024-07-31'], ['2024/2025', '2024-10-01', '2025-07-31']] as [$t, $a, $b]) {
    if (!AcademicSession::where('title', $t)->exists()) {
        $years->create($t, $a, $b);
    }
}
$y2324 = AcademicSession::where('title', '2023/2024')->firstOrFail();
$y2425 = AcademicSession::where('title', '2024/2025')->firstOrFail();
$studentsFile = $xlsx('lifecycle.xlsx', [
    ['matricule', 'surname', 'first_names', 'sex', 'date_of_birth', 'programme', 'intake_year', 'status', 'current_semester', 'left_year', 'left_reason'],
    [$k('CAT24L401'), 'FON', 'Divine', 'F', '14/05/2004', $HND->shortcode, '2024', 'active', 'Y2 S1', '', ''],
    [$k('CAT23L402'), 'TABI', 'Emmanuel', 'M', '09/09/2002', $HND->shortcode, '2023', 'graduated', '', '', ''],
    [$k('CAT23L403'), 'NGWA', 'Rita', 'F', '21/12/2003', $HND->shortcode, '2023', 'left', '', '2024', 'transferred'],
]);
app(App\Services\Migration\StudentsImporter::class)->import($studentsFile->getRealPath(), 'lifecycle.xlsx', 'test', $uploader->id);
$M1 = Student::where('student_id', $k('CAT24L401'))->firstOrFail();
$G1 = Student::where('student_id', $k('CAT23L402'))->firstOrFail();
$L1 = Student::where('student_id', $k('CAT23L403'))->firstOrFail();
$now = StudentEnroll::where('student_id', $M1->id)->where('status', '1')->firstOrFail();
step($S, 'M1 is studying in ' . $y2s1->title . ' of ' . $current->title, (int) $now->semester_id === $y2s1->id && (int) $now->session_id === $current->id);

$fails1 = ['NUS111' => '42', 'NUS113' => '35', 'GECC101' => '49.6'];
$b1 = $sheet('m1_y1s1.xlsx', [$heads($s1Courses), $row($M1, $s1Courses, fn ($c) => $fails1[$c->code] ?? '66')], $y1s1, $y2425);
$resitList = collect([$code('NUS111'), $code('NUS113')]);
$b2 = $sheet('m1_resit.xlsx', [$heads($resitList), $row($M1, $resitList, fn ($c) => $c->code === 'NUS111' ? '58' : '30')], $resit1, $y2425);
$b3 = $sheet('m1_y1s2.xlsx', [$heads($s2Courses), $row($M1, $s2Courses, fn ($c) => $c->code === 'NUS121' ? '40' : '71')], $y1s2, $y2425);
$gs1 = $sheet('g1_y1s1.xlsx', [$heads($s1Courses), $row($G1, $s1Courses, fn () => '68'), $row($L1, $s1Courses, fn () => '61')], $y1s1, $y2324);
$gs2 = $sheet('g1_y1s2.xlsx', [$heads($s2Courses), $row($G1, $s2Courses, fn () => '70')], $y1s2, $y2324);
step($S, 'Three mark sheets for M1 (Y1 S1, its resit, Y1 S2) and two for G1/L1, all verified',
    collect([$b1, $b2, $b3, $gs1, $gs2])->every(fn ($b) => $b && $b->status === 'verified'),
    collect([$b1, $b2, $b3, $gs1, $gs2])->map(fn ($b) => $b ? $b->status : 'refused')->implode(','));

/* ============ 1. Validated or owed ============ */
$S = '1 Owed';
$owed = app(OutstandingCourses::class)->forEnrollment($now);
$owedCodes = $owed->pluck('subject_code')->sort()->values()->all();
step($S, 'Still owed: NUS113 and NUS121, nothing else', $owedCodes === ['NUS113', 'NUS121'], implode(', ', $owedCodes));
step($S, 'NUS113 owed after two attempts, best mark 35', optional($owed->firstWhere('subject_code', 'NUS113'))['attempts'] === 2 && optional($owed->firstWhere('subject_code', 'NUS113'))['best_marks'] == 35);
step($S, 'NUS111 validated by the migrated resit (58)', !$owed->contains('subject_code', 'NUS111'));
step($S, 'GECC101 at 49.6 rounds to 50: validated', !$owed->contains('subject_code', 'GECC101'));
step($S, 'Owed from 2024/2025, the migrated year', optional($owed->firstWhere('subject_code', 'NUS113'))['from_session'] === '2024/2025');

/* ============ 2. Course registration ============ */
$S = '2 Registration';
// The platform fee for this year is the school's ordinary rule; it is paid here.
App\Models\PlatformFeeExemption::create(['exemption_type' => 'student', 'student_id' => $M1->id, 'session_id' => $current->id, 'reason' => 'e2e', 'status' => 1, 'created_by' => $uploader->id]);
// Logins are switched on as in phase 3; M1 has chosen their own password.
$M1->forceFill(['login' => 1, 'must_change_password' => 0])->save();
$asStudent($M1->fresh());
$res = $send('GET', '/student/course-registration');
$page = $text($res);
step($S, 'M1 opens course registration', $res->getStatusCode() === 200, $res->getStatusCode() . ' ' . $where($res));
$carry = (function () use ($M1, $now) {
    $c = new App\Http\Controllers\Student\CourseRegistrationController();
    $m = new ReflectionMethod($c, 'prepareCarryOverCourses');
    $m->setAccessible(true);

    return collect($m->invoke($c, $M1->fresh(), $now->fresh(), App\Models\Grade::where('status', '1')->orderBy('min_mark', 'desc')->get()))->map(fn ($r) => $r['subject']->code)->all();
})();
step($S, 'Carry-overs offered this First Semester: NUS113 only (NUS121 is a Second Semester course)', $carry === ['NUS113'], implode(', ', $carry));
step($S, 'The page names NUS113 as a carry-over', str_contains($page, 'NUS113'));
$assignable = app(App\Services\CourseRegistrationStatus::class)->assignableSubjects($M1->fresh(), $now->fresh())->pluck('code')->all();
step($S, 'Can register NUS113', in_array('NUS113', $assignable, true), implode(', ', $assignable));
step($S, 'Not offered again: NUS111 (passed at resit), GECC101 (49.6), NUS112 (passed)', !array_intersect(['NUS111', 'GECC101', 'NUS112'], $assignable), implode(', ', $assignable));
// The testbed's registration window for this year has closed; open it for the run.
App\Models\CourseRegistrationDeadline::updateOrCreate(['session_id' => $current->id, 'semester_type' => 1], ['closes_at' => now()->addWeek(), 'set_by' => $uploader->id]);
$res = $send('POST', '/student/course-registration', ['subjects' => [$code('NUS113')->id]]);
step($S, 'M1 registers NUS113 on this semester\'s enrolment', $now->fresh()->subjects()->where('subjects.id', $code('NUS113')->id)->exists(), $where($res) . ' ' . (optional($session->get('errors'))->first() ?? ''));

/* ============ 3. Staff side ============ */
$S = '3 Staff';
$asStaff($uploader);
$res = $send('GET', '/admin/admission/student/' . $M1->id);
$adminPage = $text($res);
step($S, 'The student page opens', $res->getStatusCode() === 200, (string) $res->getStatusCode());
step($S, 'It shows the 2024/2025 results', str_contains($adminPage, '2024/2025') && str_contains($adminPage, 'NUS113'));
$grad = app(App\Services\GraduationEligibilityService::class)->checkEligibility($M1->fresh(), $HND->id);
step($S, 'The graduation check holds M1 back', ($grad['is_eligible'] ?? true) === false, implode(' | ', array_slice($grad['reasons'] ?? [], 0, 3)));
$progress = app(App\Services\Student\ProgressionEligibilityService::class);
$pm = new ReflectionMethod($progress, 'getCarryOverCourses');
$pm->setAccessible(true);
$pc = collect($pm->invoke($progress, $now->fresh()))->pluck('subject_code')->sort()->values()->all();
step($S, 'The progression check carries the same two courses', $pc === ['NUS113', 'NUS121'], implode(', ', $pc));

/* ============ 4. Passing a carry-over this year ============ */
$S = '4 Passed now';
// The lecturer marks NUS113 this semester and results are published as usual.
SubjectMarking::create([
    'student_enroll_id' => $now->id, 'subject_id' => $code('NUS113')->id,
    'exam_marks' => 44, 'attendances' => 5, 'assignments' => 8, 'activities' => 7, 'total_marks' => 64,
    'status' => 1, 'workflow_state' => SubjectMarking::STATE_PUBLISHED,
    'publish_date' => now()->subDay()->toDateString(), 'publish_time' => '08:00:00', 'created_by' => $uploader->id,
]);
$owed = app(OutstandingCourses::class)->forEnrollment($now->fresh())->pluck('subject_code')->all();
step($S, 'NUS113 validated by this year\'s 64; only NUS121 still owed', $owed === ['NUS121'], implode(', ', $owed));
$summary = app(App\Services\Academic\ProgrammeResults::class)->summary($M1->fresh(), $HND->id);
step($S, 'CGPA counts both years (' . $summary['cgpa'] . ' on ' . $summary['credits_attempted'] . ' credits)', $summary['cgpa'] !== null && (float) $summary['credits_attempted'] >= (float) $s1Courses->sum('credit_hour') + (float) $s2Courses->sum('credit_hour'), 'Y1 credits ' . ((float) $s1Courses->sum('credit_hour') + (float) $s2Courses->sum('credit_hour')));
$asStudent($M1->fresh());
$res = $send('GET', '/student/transcript');
$t = $text($res);
step($S, 'M1\'s own transcript shows 2024/2025, the resit and this year', $res->getStatusCode() === 200 && str_contains($t, '2024/2025') && stripos($t, 'RESIT') !== false, $res->getStatusCode() . ' ' . $where($res));

/* ============ 4b. A migrated fail is a carry-over, never a resit ============ */
$S = '4b No resit';
$y1s2Enrol = StudentEnroll::where('student_id', $M1->id)->where('session_id', $y2425->id)->where('semester_id', $y1s2->id)->firstOrFail();
$asStudent($M1->fresh());
$res = $send('GET', '/student/resit?' . http_build_query(['session_id' => $y2425->id, 'semester_id' => $y1s2->id]));
$rp = $text($res);
step($S, 'The resit page for 2024/2025 says its fails are carry-overs, with the way to Course Registration', $res->getStatusCode() === 200 && str_contains($rp, 'Courses from this year are carry-overs') && str_contains((string) $res->getContent(), 'course-registration'), $res->getStatusCode() . ' ' . $where($res));
step($S, 'It offers no resit request for NUS121', !str_contains((string) $res->getContent(), 'name="subject_id" value="' . $code('NUS121')->id . '"'));
$send('POST', '/student/resit/store', ['student_enroll_id' => $y1s2Enrol->id, 'subject_id' => $code('NUS121')->id, 'session_id' => $y2425->id]);
$send('POST', '/student/resit/decline', ['student_enroll_id' => $y1s2Enrol->id, 'subject_id' => $code('NUS121')->id]);
step($S, 'A request or a decline sent anyway is refused: nothing recorded', App\Models\ResitRequest::where('student_enroll_id', $y1s2Enrol->id)->doesntExist());
$backfill = app(App\Services\Resit\ResitEnrolmentBackfill::class);
step($S, "Staff's Resit Enrolments list leaves the migrated year out", $backfill->worklistFor($M1->fresh())->every(fn ($row) => !$row['origin']->session->is_recorded));
$preview = $backfill->preview($y1s2Enrol->fresh());
step($S, 'and refuses to raise one there, saying why', !$preview['ok'] && str_contains(implode(' ', $preview['blockers']), 'carry-overs'), implode(' ', $preview['blockers']));
$owed = app(OutstandingCourses::class)->forEnrollment($now->fresh())->pluck('subject_code')->all();
step($S, 'NUS121 stays owed, waiting for a Second Semester registration', $owed === ['NUS121']);

/* ============ 5. Graduates and leavers sign in ============ */
$S = '5 Access';
foreach (['G1 (graduated)' => $G1, 'L1 (left)' => $L1] as $who => $st) {
    $st->forceFill(['login' => 1, 'must_change_password' => 0])->save();
    $asStudent($st->fresh());
    $res = $send('GET', '/student/transcript');
    $to = $where($res);
    step($S, "$who can read their transcript without a platform fee for a past year", $res->getStatusCode() === 200 && str_contains($text($res), '2023/2024'), $res->getStatusCode() . ' ' . $to);
}

echo "\n" . count(array_filter($log, fn ($l) => $l['ok'])) . ' of ' . count($log) . " checks passed\n";
if ($COMMIT) {
    DB::commit();
    echo "COMMITTED\n";
} else {
    DB::rollBack();
}
