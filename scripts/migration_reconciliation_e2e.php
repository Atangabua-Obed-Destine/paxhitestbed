<?php
/**
 * End to end: data migration, phase 4 - reconciliation, the sign-off gate.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (built for CATUC).
 *
 * A reference cohort whose figures are worked out here by hand, not read
 * back from the system:
 *
 *   HND Nursing     G1-G4 graduated (2023 intake), L1-L2 left, C1-C5 studying
 *   HND Accountancy A1-A2 studying
 *
 *   2023/2024 Y1 S1  (G, L)  printed GPAs right, except a typo on G3
 *   2023/2024 Y1 S2  (G)
 *   2024/2025 Y1 S1  (C, A)  every printed GPA 0.40 above the computed one:
 *                            the school graded that year on another scale.
 *                            C2 failed NUS129, a Nursing course on no semester list.
 *   Graduations      G4's printed CGPA 0.25 below the computed one
 *
 *   1. The report counts what came in and names everything still open.
 *   2. GPA: the typo is found and corrected by sending the sheet again; the
 *      2024/2025 differences are recognised as a changed scale (D5).
 *   3. Counts against the school's figures; a difference is explained.
 *   4. A failed off-list course leaves the list once added to the programme.
 *   5. Ten transcripts compared side by side, across both programmes.
 *   6. Sign-off only when nothing is left; any change afterwards shows.
 *   7. The Excel workbook carries the same report.
 *
 * Rolled back unless E2E_COMMIT=1.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Grade;
use App\Models\MigrationBatch;
use App\Models\MigrationCheck;
use App\Models\MigrationSignoff;
use App\Models\Session as AcademicSession;
use App\Models\Student;
use App\Models\Subject;
use App\Services\Migration\Reconciliation;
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
$as = function (App\User $user) {
    Auth::guard('web')->logout();
    Auth::guard('web')->login($user);
};
$base = '/admin/admission/data-migration';
$page = fn () => $text($send('GET', "$base/reconciliation"));
$report = fn () => app(Reconciliation::class)->report();
$flash = fn () => json_encode($session->get('flasher::envelopes') ?? $session->all()['_flash'] ?? []);

$tmp = sys_get_temp_dir() . '/e2e_migration_reconciliation';
@mkdir($tmp);
$uploader = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$verifier = App\User::permission('data-migration-verify')->where('id', '!=', $uploader->id)->where('status', 1)->orderBy('id')->firstOrFail();
$NUS = App\Models\Program::findOrFail(4);
$ACC = App\Models\Program::findOrFail(6);
$y1s1 = App\Models\Semester::findOrFail(1);
$y1s2 = App\Models\Semester::findOrFail(2);
$importer = app(App\Services\Migration\MarkSheetImporter::class);
$NUS129 = Subject::where('code', 'NUS129')->firstOrFail();

$xlsx = function (string $name, array $rows) use ($tmp) {
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->getActiveSheet()->setTitle('Fill in')->fromArray($rows, null, 'A1', true);
    $path = "$tmp/$name";
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    return new UploadedFile($path, $name, null, null, true);
};

/* The figures by hand: a mark per student and course, and the GPA it gives. */
$grades = Grade::where('status', '1')->get();
$mark = fn (string $who, $course) => 50 + crc32($who . $course->code) % 36; // 50..85, all passes
$point = fn (float $m) => (float) optional($grades->first(fn ($g) => round($m) >= $g->min_mark && round($m) <= $g->max_mark))->point;
$gpaOf = function (array $marks) use ($point) { // [[mark, credits], ...]
    $pts = 0; $cr = 0;
    foreach ($marks as [$m, $c]) {
        $pts += $point($m) * $c;
        $cr += $c;
    }

    return round($pts / $cr, 2);
};

/** Upload and import one mark sheet; it waits for verification. */
$upload = function (string $name, array $rows, $program, $semester, $year) use ($send, $xlsx, $base) {
    $res = $send('POST', "$base/marks/upload", ['program' => $program->id, 'session' => $year->id, 'semester' => $semester->id, 'out_of' => 100], ['file' => $xlsx($name, $rows)]);
    preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $mm);
    if (empty($mm[1])) {
        preg_match_all('/<(?:div|li|td)[^>]*class="[^"]*(?:alert|text-danger|invalid)[^"]*"[^>]*>(.*?)<\/(?:div|li|td)>/s', (string) $res->getContent(), $errs);
        echo "  upload $name refused: " . $res->getStatusCode() . ' ' . substr(preg_replace('/\s+/', ' ', strip_tags(implode(' | ', $errs[1]))), 0, 1500) . "\n";

        return null;
    }
    $send('POST', "$base/marks/import", ['token' => $mm[1], 'confirm' => 1]);

    return MigrationBatch::where('type', 'marks')->latest('id')->first();
};
$verify = function (MigrationBatch $batch) use ($send, $base, $as, $uploader, $verifier) {
    $as($verifier);
    $send('POST', "$base/batch/{$batch->id}/verify");
    $as($uploader);

    return $batch->fresh();
};

DB::beginTransaction();
$as($uploader);
// A school starts with no reconciliation work done: clear what an earlier
// committed demonstration left (rolled back with everything else).
MigrationCheck::query()->delete();
MigrationSignoff::query()->delete();

/* ============ 0. The cohort ============ */
$S = '0 Cohort';
$years = app(App\Services\Migration\RecordedYears::class);
foreach ([['2023/2024', '2023-10-02', '2024-07-31'], ['2024/2025', '2024-10-01', '2025-07-31']] as [$t, $a, $b]) {
    if (!AcademicSession::where('title', $t)->exists()) {
        $years->create($t, $a, $b);
    }
}
$y2324 = AcademicSession::where('title', '2023/2024')->firstOrFail();
$y2425 = AcademicSession::where('title', '2024/2025')->firstOrFail();
$before = $report()['counts']->keyBy('key');
$was = fn (string $key) => (int) optional($before->get($key))['system'];

$people = [
    'G1' => ['CAT23Q501', 'ASONG', 'Mercy', 'graduated', $NUS], 'G2' => ['CAT23Q502', 'BEBE', 'Ivo', 'graduated', $NUS],
    'G3' => ['CAT23Q503', 'CHIA', 'Linda', 'graduated', $NUS], 'G4' => ['CAT23Q504', 'DOH', 'Peter', 'graduated', $NUS],
    'L1' => ['CAT23Q505', 'EKO', 'Ruth', 'left', $NUS], 'L2' => ['CAT23Q506', 'FRU', 'Alain', 'left', $NUS],
    'C1' => ['CAT24Q507', 'GWAN', 'Joy', 'active', $NUS], 'C2' => ['CAT24Q508', 'HAMI', 'Paul', 'active', $NUS],
    'C3' => ['CAT24Q509', 'IJANG', 'Sandra', 'active', $NUS], 'C4' => ['CAT24Q510', 'JUMBO', 'Eric', 'active', $NUS],
    'C5' => ['CAT24Q511', 'KUM', 'Vera', 'active', $NUS],
    'A1' => ['CAT24Q512', 'LUM', 'Brenda', 'active', $ACC], 'A2' => ['CAT24Q513', 'MBAH', 'Collins', 'active', $ACC],
];
$rows = [['matricule', 'surname', 'first_names', 'sex', 'date_of_birth', 'programme', 'intake_year', 'status', 'current_semester', 'left_year', 'left_reason']];
foreach ($people as $who => [$m, $sur, $first, $status, $prog]) {
    $rows[] = [$k($m), $sur, $first, $who[0] === 'G' || $who === 'L1' ? 'F' : 'M', '01/02/2003', $prog->shortcode, $status === 'active' ? '2024' : '2023', $status, $status === 'active' ? 'Y2 S1' : '', $status === 'left' ? '2024' : '', $status === 'left' ? 'withdrew' : ''];
}
$studentsFile = $xlsx('cohort.xlsx', $rows);
app(App\Services\Migration\StudentsImporter::class)->import($studentsFile->getRealPath(), 'cohort.xlsx', 'test', $uploader->id);
$st = collect($people)->map(fn ($p) => Student::where('student_id', $k($p[0]))->firstOrFail());
step($S, '13 students imported: 4 graduates, 2 who left, 7 studying, on two programmes', $st->count() === 13);

$nus1 = $importer->courses($NUS, $y1s1);
$nus2 = $importer->courses($NUS, $y1s2);
$acc1 = $importer->courses($ACC, $y1s1);
$heads = fn ($list, array $extra = []) => array_merge(['matricule', 'name'], $list->map(fn ($c) => $c->code)->all(), $extra);
$expectGpa = []; // [batch label][who] => hand-worked GPA
$sheetRows = function (array $who, $courses, string $label, float $shift = 0.0, array $typo = [], array $extra = []) use ($st, $mark, $gpaOf, &$expectGpa) {
    $rows = [];
    foreach ($who as $w) {
        $marks = $courses->map(fn ($c) => $mark($w, $c))->all();
        $credits = $courses->map(fn ($c) => [$mark($w, $c), (float) $c->credit_hour])->all();
        foreach ($extra[$w] ?? [] as [$m, $cr]) {
            $credits[] = [$m, $cr];
        }
        $gpa = $gpaOf($credits);
        $expectGpa[$label][$w] = $gpa;
        $printed = $gpa + $shift + ($typo[$w] ?? 0);
        $extraCells = isset($extra['__columns']) ? array_map(fn ($code) => isset($extra[$w]) ? (string) $extra[$w][0][0] : '', $extra['__columns']) : [];
        $rows[] = array_merge([$st[$w]->student_id, $st[$w]->last_name], $marks, $extraCells, [number_format($printed, 2)]);
    }

    return $rows;
};

$aRows = $sheetRows(['G1', 'G2', 'G3', 'G4', 'L1', 'L2'], $nus1, 'a', 0.0, ['G3' => 0.30]);
$sheetA = $upload('nus_2324_y1s1.xlsx', array_merge([$heads($nus1, ['semester_gpa_as_printed'])], $aRows), $NUS, $y1s1, $y2324);
$sheetB = $upload('nus_2324_y1s2.xlsx', array_merge([$heads($nus2)], array_map(fn ($w) => array_merge([$st[$w]->student_id, $st[$w]->last_name], $nus2->map(fn ($c) => $mark($w, $c))->all()), ['G1', 'G2', 'G3', 'G4'])), $NUS, $y1s2, $y2324);
$cRows = $sheetRows(['C1', 'C2', 'C3', 'C4', 'C5'], $nus1, 'c', 0.40, [], ['__columns' => ['NUS129'], 'C2' => [[30, (float) $NUS129->credit_hour]]]);
$sheetC = $upload('nus_2425_y1s1.xlsx', array_merge([array_merge(['matricule', 'name'], $nus1->pluck('code')->all(), ['NUS129', 'semester_gpa_as_printed'])], $cRows), $NUS, $y1s1, $y2425);
$dRows = $sheetRows(['A1', 'A2'], $acc1, 'd', 0.40);
$sheetD = $upload('acc_2425_y1s1.xlsx', array_merge([$heads($acc1, ['semester_gpa_as_printed'])], $dRows), $ACC, $y1s1, $y2425);
step($S, 'Four mark sheets imported', $sheetA && $sheetB && $sheetC && $sheetD);
$sheetB = $verify($sheetB);
$sheetC = $verify($sheetC);
$sheetD = $verify($sheetD);
step($S, 'Three verified; the 2023/2024 first semester still waits', $sheetA->status === 'imported' && $sheetB->status === 'verified' && $sheetC->status === 'verified' && $sheetD->status === 'verified');

/* ============ 1. What came in, what is open ============ */
$S = '1 Report';
$res = $send('GET', "$base/reconciliation");
$p = $text($res);
step($S, 'The reconciliation page opens from Data migration', $res->getStatusCode() === 200 && str_contains($text($send('GET', $base)), 'Open the reconciliation'));
$r = $report();
$c = $r['counts']->keyBy('key');
$sys = fn (string $key) => (int) optional($c->get($key))['system'];
step($S, 'Nursing: 5 more current students, 4 graduates, 2 who left', $sys("students:4:1") === $was("students:4:1") + 5 && $sys("students:4:2") === $was("students:4:2") + 4 && $sys("students:4:0") === $was("students:4:0") + 2,
    $sys("students:4:1") . '/' . $sys("students:4:2") . '/' . $sys("students:4:0"));
step($S, 'Accountancy: 2 more current students', $sys("students:6:1") === $was("students:6:1") + 2);
step($S, 'The waiting sheet is listed as such', str_contains($p, 'Waiting for verification'));
$bl = implode(' | ', $r['blockers']);
foreach ([
    'mark sheet is not verified' => 'the unverified sheet',
    "figure from the school's lists" => 'counts with no school figure',
    'semester GPA figures differ' => 'semester GPA differences',
    'CGPA' => 'a CGPA difference (the earlier demonstration\'s)',
    "not on their programme's course list|not on its programme's course list" => 'the off-list course',
    '0 of 10 transcripts' => 'no transcripts compared',
] as $needle => $what) {
    step($S, 'Not ready to sign off: ' . $what, (bool) preg_match('/' . str_replace(["'", '/'], ["'", '\/'], $needle) . '/', $bl), $needle);
}

/* ============ 2. GPA ============ */
$S = '2 GPA';
$mine = fn ($rows) => $rows->filter(fn ($x) => str_ends_with((string) $x['matricule'], $TAG) && in_array($x['student_id'], $st->pluck('id')->all(), true));
$gpa = $mine($r['gpa']);
step($S, '13 printed semester GPAs compared with the hand-worked ones', $gpa->count() === 13 && $gpa->every(function ($x) use ($st, $expectGpa) {
    $who = $st->search(fn ($s) => $s->id === $x['student_id']);
    $label = $who[0] === 'G' || $who[0] === 'L' ? 'a' : ($who[0] === 'C' ? 'c' : 'd');

    return abs($x['computed'] - $expectGpa[$label][$who]) < 0.001;
}), $gpa->map(fn ($x) => $x['matricule'] . ':' . $x['computed'])->implode(' '));
$g3 = $gpa->firstWhere('student_id', $st['G3']->id);
step($S, "G3's typo found: printed 0.30 above", $g3 && $g3['state'] === 'differs' && abs($g3['difference'] + 0.30) < 0.001, json_encode($g3['difference'] ?? null));
step($S, 'Every other 2023/2024 GPA matches', $gpa->where('year', '2023/2024')->where('state', 'match')->count() === 5);
$y = $r['years']->keyBy('year');
step($S, '2024/2025: all 7 differ, by -0.40 on average: flagged as a changed scale', $y['2024/2025']['cluster'] && $y['2024/2025']['differ'] >= 7 && abs($y['2024/2025']['average'] + 0.40) < 0.001, json_encode($y['2024/2025']));
step($S, '2023/2024 is not flagged: its differences are scattered', !$y['2023/2024']['cluster'], json_encode($y['2023/2024']));
step($S, 'The page says ask for that year\'s mark bands', str_contains($page(), "Ask the Registrar for that year's mark bands"));

// Correcting the typo: the sheet is fixed and sent again, which replaces the unverified upload.
$aRows = $sheetRows(['G1', 'G2', 'G3', 'G4', 'L1', 'L2'], $nus1, 'a');
$sheetA2 = $upload('nus_2324_y1s1_fixed.xlsx', array_merge([$heads($nus1, ['semester_gpa_as_printed'])], $aRows), $NUS, $y1s1, $y2324);
step($S, 'The corrected sheet replaces the first upload', $sheetA2 && $sheetA->fresh()->status === 'withdrawn');
$sheetA2 = $verify($sheetA2);
$g3 = $mine($report()['gpa'])->firstWhere('student_id', $st['G3']->id);
step($S, "G3 now matches; the sheet is verified", $g3 && $g3['state'] === 'match' && $sheetA2->status === 'verified');

// The scale: the Registrar confirms; each 2024/2025 GPA is explained.
foreach ($mine($report()['gpa'])->where('year', '2024/2025') as $x) {
    $send('POST', "$base/reconciliation/explain", ['kind' => 'gpa', 'key' => $x['key'], 'note' => '2024/2025 graded on the old scale (Registrar)']);
}
$gpa = $mine($report()['gpa']);
step($S, 'The 7 explained, the note kept', $gpa->where('year', '2024/2025')->where('state', 'explained')->count() === 7 && str_contains((string) $gpa->firstWhere('year', '2024/2025')['note'], 'old scale'));
$one = $gpa->firstWhere('year', '2024/2025');
$send('POST', "$base/reconciliation/explain", ['kind' => 'gpa', 'key' => $one['key'], 'note' => '']);
step($S, 'An empty note withdraws an explanation', $mine($report()['gpa'])->firstWhere('key', $one['key'])['state'] === 'differs');
$send('POST', "$base/reconciliation/explain", ['kind' => 'gpa', 'key' => $one['key'], 'note' => '2024/2025 graded on the old scale (Registrar)']);

/* ============ 2b. Graduations and CGPA ============ */
$S = '2b CGPA';
$cgpaBy = fn ($w) => $gpaOf(array_merge(
    $nus1->map(fn ($c) => [$mark($w, $c), (float) $c->credit_hour])->all(),
    $nus2->map(fn ($c) => [$mark($w, $c), (float) $c->credit_hour])->all()
));
$grads = [['matricule', 'programme', 'graduation_year', 'graduation_date', 'cgpa_as_printed', 'class_of_degree', 'certificate_number']];
foreach (['G1', 'G2', 'G3', 'G4'] as $i => $w) {
    $grads[] = [$st[$w]->student_id, $NUS->shortcode, '2025', '20/07/2025', number_format($cgpaBy($w) - ($w === 'G4' ? 0.25 : 0), 2), 'Credit', 'HND/2025/09' . $i . $TAG];
}
$res = $send('POST', "$base/graduations/upload", [], ['file' => $xlsx('grads.xlsx', $grads)]);
preg_match('/name="token" value="([0-9a-f-]{36})"/', (string) $res->getContent(), $mm);
$send('POST', "$base/graduations/import", ['token' => $mm[1] ?? '', 'confirm' => 1]);
$cg = $mine($report()['cgpa']);
step($S, '4 CGPAs compared, equal to the hand-worked ones', $cg->count() === 4 && $cg->every(fn ($x) => abs($x['computed'] - $cgpaBy($st->search(fn ($s) => $s->id === $x['student_id']))) < 0.001), $cg->pluck('computed')->implode(' '));
$g4 = $cg->firstWhere('student_id', $st['G4']->id);
step($S, "G4's printed CGPA 0.25 below: differs; the other three match", $g4['state'] === 'differs' && abs($g4['difference'] - 0.25) < 0.001 && $cg->where('state', 'match')->count() === 3);
$send('POST', "$base/reconciliation/explain", ['kind' => 'cgpa', 'key' => $g4['key'], 'note' => 'Old transcript left out the second-semester elective; computed figure is right']);
step($S, 'Explained', $mine($report()['cgpa'])->firstWhere('key', $g4['key'])['state'] === 'explained');
step($S, 'Graduates per year: Nursing 2025 has 4 more', $report()['counts']->firstWhere('key', 'graduates:4:2025')['system'] === $was('graduates:4:2025') + 4);

/* ============ 3. Counts against the school's figures ============ */
$S = '3 Counts';
$res = $send('POST', "$base/reconciliation/counts", ['expected' => ['students:4:1' => 'abc']]);
step($S, 'A figure that is not a whole number is refused', MigrationCheck::where('kind', 'count')->where('key', 'students:4:1')->doesntExist());
$expected = $report()['counts']->mapWithKeys(fn ($x) => [$x['key'] => (string) $x['system']])->all();
$expected['students:6:1'] = (string) ($sys('students:6:1') + 1); // the school's list has one more Accountancy student
$send('POST', "$base/reconciliation/counts", ['expected' => $expected]);
$counts = $report()['counts']->keyBy('key');
step($S, "The school's figures saved; all match but Accountancy's current students", $counts->where('state', 'match')->count() === $counts->count() - 1 && $counts['students:6:1']['state'] === 'differs');
step($S, 'The page shows it as differing', str_contains($page(), 'Differs'));
$send('POST', "$base/reconciliation/explain", ['kind' => 'count', 'key' => 'students:6:1', 'note' => 'One student on the list enrolled in September and is entered directly']);
step($S, 'Explained', $report()['counts']->firstWhere('key', 'students:6:1')['state'] === 'explained');

/* ============ 4. A failed course off the programme's list ============ */
$S = '4 Courses';
$open = $mine($report()['courses']);
step($S, "C2's failed NUS129 is listed: not on any Nursing course list", $open->count() === 1 && $open->first()['code'] === 'NUS129' && $open->first()['student_id'] === $st['C2']->id, $open->pluck('code')->implode(','));
// The Registrar adds it to the Nursing first-semester list.
App\Models\EnrollSubject::where('program_id', $NUS->id)->where('semester_id', $y1s1->id)->get()->each(fn ($es) => $es->subjects()->syncWithoutDetaching([$NUS129->id]));
step($S, 'Added to the programme: it leaves the list by itself', $mine($report()['courses'])->isEmpty());

/* ============ 5. Ten transcripts side by side ============ */
$S = '5 Sample';
$send('POST', "$base/reconciliation/sample", ['matricule' => 'NOBODY99']);
$native = Student::whereNull('migration_batch_id')->orderBy('id')->first();
$send('POST', "$base/reconciliation/sample", ['matricule' => $native->student_id]);
step($S, 'An unknown matricule and a student not migrated are refused', MigrationCheck::where('kind', 'sample')->count() === 0);
$ten = ['G1', 'G2', 'G3', 'G4', 'L1', 'C1', 'C2', 'C3', 'A1', 'A2'];
foreach ($ten as $w) {
    $send('POST', "$base/reconciliation/sample", ['matricule' => strtolower($st[$w]->student_id)]);
}
$sample = $report()['sample'];
step($S, 'Ten added (matricule in any case), across both programmes', $sample['rows']->count() === 10 && $sample['programmes'] === 2);
$send('POST', "$base/reconciliation/sample/{$st['G2']->id}", ['outcome' => 'differs', 'note' => '']);
step($S, '"Differs" needs to say what differs', MigrationCheck::where('kind', 'sample')->where('key', (string) $st['G2']->id)->value('outcome') === null);
$send('POST', "$base/reconciliation/sample/{$st['G2']->id}", ['outcome' => 'differs', 'note' => 'NUS113 printed 61, here 64']);
step($S, 'A transcript that differs blocks the sign-off', collect($report()['blockers'])->contains(fn ($b) => str_contains($b, 'differs from the old one')));
foreach ($ten as $w) {
    $send('POST', "$base/reconciliation/sample/{$st[$w]->id}", ['outcome' => 'matches']);
}
$sample = $report()['sample'];
step($S, 'All ten compared and matching', $sample['matches'] === 10 && $sample['differs'] === 0);

/* ============ 6. Sign-off ============ */
$S = '6 Sign-off';
// Settle what an earlier demonstration on this testbed left open, as the Registrar would.
$settled = 0;
foreach (['gpa', 'cgpa', 'course'] as $kind) {
    $rows = $kind === 'course' ? $report()['courses']->where('state', 'open') : $report()[$kind]->where('state', 'differs');
    foreach ($rows as $x) {
        $send('POST', "$base/reconciliation/explain", ['kind' => $kind, 'key' => $x['key'], 'note' => 'Earlier testbed demonstration']);
        $settled++;
    }
}
foreach (MigrationBatch::where('type', 'marks')->where('status', 'imported')->get() as $b) {
    $verify($b);
    $settled++;
}
$r = $report();
step($S, 'Nothing left once everything is accounted for (' . $settled . ' earlier demonstration items settled)', $r['blockers'] === [], implode(' | ', $r['blockers']));
step($S, 'The page says it can be signed off', str_contains($page(), 'It can be signed off'));
$send('POST', "$base/reconciliation/sign-off", ['note' => 'Rehearsal']);
step($S, 'Not without ticking the approval', MigrationSignoff::count() === 0);
$send('POST', "$base/reconciliation/sign-off", ['note' => 'Rehearsal', 'confirm' => 1]);
$so = MigrationSignoff::latest('id')->first();
$p = $page();
step($S, 'Signed off with the figures approved', $so && $so->signed_by === $uploader->id && $so->figures['students'] === $r['figures']['students'] && $so->figures['transcripts_compared'] === 10);
step($S, 'The page shows who signed off and that nothing has changed since', str_contains($p, 'Signed off by') && str_contains($p, 'Nothing has changed since'));
// A change afterwards: a verified sheet is reopened to correct it.
$as($verifier);
$send('POST', "$base/batch/{$sheetB->id}/reopen", ['reason' => 'G2 NUS121 mark to check']);
$as($uploader);
$r = $report();
step($S, 'Reopening a sheet afterwards shows the sign-off is out of date', !$r['signed_off'] && str_contains($page(), 'Something has changed since'));
step($S, 'and the gate is closed again until it is verified', collect($r['blockers'])->contains(fn ($b) => str_contains($b, 'not verified')));
$sheetB = $verify($sheetB->fresh());

/* ============ 7. The workbook ============ */
$S = '7 Excel';
$res = $send('GET', "$base/reconciliation/export");
$file = "$tmp/report.xlsx";
file_put_contents($file, method_exists($res, 'getFile') ? file_get_contents($res->getFile()->getPathname()) : $res->getContent());
$book = IOFactory::load($file);
step($S, 'Downloads with a sheet per section', $book->getSheetNames() === ['Summary', 'Counts', 'Semester GPA', 'CGPA', 'GPA by year', 'Courses to map', 'Transcript sample'], implode(', ', $book->getSheetNames()));
$byYear = json_encode($book->getSheetByName('GPA by year')->toArray());
step($S, 'GPA by year carries the changed-scale flag for 2024/2025', str_contains($byYear, '2024\/2025') && str_contains($byYear, 'grading scale may have changed'));
step($S, "The sample sheet lists the ten with their outcome", count($book->getSheetByName('Transcript sample')->toArray()) === 11);

/* ============ 8. Who may do what ============ */
$S = '8 Access';
$roles = Spatie\Permission\Models\Role::whereHas('permissions', fn ($q) => $q->where('name', 'data-migration-reconcile'))->pluck('name')->all();
step($S, 'Reconciling goes to the roles that import students (' . implode(', ', $roles) . ')', $roles !== []);

echo "\n" . count(array_filter($log, fn ($l) => $l['ok'])) . ' of ' . count($log) . " checks passed\n";
if ($COMMIT) {
    // Leave the testbed's Nursing course list as it was: the demonstration
    // then shows NUS129 waiting under "Failed courses not on the list".
    App\Models\EnrollSubject::where('program_id', $NUS->id)->where('semester_id', $y1s1->id)->get()->each(fn ($es) => $es->subjects()->detach($NUS129->id));
    DB::commit();
    echo "COMMITTED\n";
} else {
    DB::rollBack();
}
