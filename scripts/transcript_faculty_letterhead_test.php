<?php
/**
 * Transcripts for a partner university's students (e.g. CATUC students on
 * this campus): pick faculties, then programmes within them, and print the
 * transcripts without this school's letterhead and watermark, starting at
 * the top of the page; the QR verification stays. Rolled back.
 *
 *   php scripts/transcript_faculty_letterhead_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Program;
use App\Models\StudentEnroll;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$get = function (string $uri, array $params = []) use ($kernel) {
    $r = Illuminate\Http\Request::create($uri, 'GET', $params);
    $r->setLaravelSession(app('session.store'));
    return $kernel->handle($r);
};
$listed = function (string $html): array {
    preg_match_all('#data_id="(\d+)"#', $html, $m);
    return array_map('intval', $m[1]);
};
$programOf = fn (array $enrolIds) => StudentEnroll::whereIn('id', $enrolIds ?: [0])->pluck('program_id')
    ->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
$gpas = function (string $html): array {
    preg_match_all('#Cumulative GPA</span>\s*<span[^>]*>([\d.]+)#', $html, $m);
    return $m[1];
};

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());

    // Faculties whose programmes actually have students on the list.
    $live = StudentEnroll::whereIn('status', [1, 2])->whereHas('student', fn ($q) => $q->where('status', '1'))
        ->pluck('program_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    $facs = Program::whereIn('id', $live)->whereNotNull('faculty_id')->pluck('faculty_id')->map(fn ($v) => (int) $v)->unique()->values();
    if ($facs->isEmpty()) { echo "  SKIP  no faculty with enrolled students\n"; DB::rollBack(); exit(0); }
    $facA = $facs[0];
    $progsA = Program::where('faculty_id', $facA)->pluck('id')->map(fn ($v) => (int) $v)->all();

    echo "\n=== the filter ===\n";
    $page = $get('/admin/transcript/marksheet', ['faculties' => [$facA]]);
    $html = $page->getContent();
    check('the list opens with a faculty picked', $page->getStatusCode() === 200, $page->getStatusCode());
    check('it offers several faculties and several programmes', str_contains($html, 'name="faculties[]"') && str_contains($html, 'name="programs[]"'));
    check('programmes carry their faculty, so the list can narrow', str_contains($html, 'data-faculty="' . $facA . '"'));
    $ids = $listed($html);
    check('a faculty lists its students', count($ids) > 0);
    check('and only students of its programmes', !array_diff($programOf($ids), $progsA), json_encode($programOf($ids)));

    if ($facs->count() >= 2) {
        $facB = $facs[1];
        $both = $listed($get('/admin/transcript/marksheet', ['faculties' => [$facA, $facB]])->getContent());
        $progsAB = Program::whereIn('faculty_id', [$facA, $facB])->pluck('id')->map(fn ($v) => (int) $v)->all();
        check('two faculties list both', count($both) > count($ids) && !array_diff($programOf($both), $progsAB));
    }

    $one = array_values(array_intersect($progsA, $live))[0];
    $byProg = $listed($get('/admin/transcript/marksheet', ['faculties' => [$facA], 'programs' => [$one]])->getContent());
    check('a programme within the faculty narrows to it', count($byProg) > 0 && $programOf($byProg) === [$one], json_encode($programOf($byProg)));
    $legacy = $listed($get('/admin/transcript/marksheet', ['program' => $one])->getContent());
    check('the old single ?program= link still works', $legacy == $byProg);
    $other = Program::where('faculty_id', '<>', $facA)->whereIn('id', $live)->value('id');
    if ($other) {
        $none = $listed($get('/admin/transcript/marksheet', ['faculties' => [$facA], 'programs' => [$other]])->getContent());
        check('a programme outside the faculties picked lists nobody', $none === []);
    }
    check('Print Selected offers "Without letterhead"', str_contains($html, 'name="no_letterhead"'));

    echo "\n=== printing without the letterhead ===\n";
    $runIds = array_slice($ids, 0, 3);
    $run = implode(',', $runIds);
    $with = $get('/admin/transcript/marksheet-bulk', ['students' => $run])->getContent();
    $without = $get('/admin/transcript/marksheet-bulk', ['students' => $run, 'no_letterhead' => '1'])->getContent();
    $n = substr_count($with, 'class="tp-page');
    check('both print every transcript', $n === count($runIds) && substr_count($without, 'class="tp-page') === $n, "$n");
    check('normally the letterhead shows', substr_count($with, 'class="tp-sheet-head"') === $n);
    check('normally the watermark is there', str_contains($with, 'class="tp-watermark"'));
    check('without: no letterhead and no space for one -- the transcript starts at the top',
        !str_contains($without, 'class="tp-sheet-head"') && !str_contains($without, 'tp-letterhead-blank'));
    check('without: no watermark', !str_contains($without, 'class="tp-watermark"'));
    $institution = trim((string) institution_name());
    $shown = preg_replace('#<div class="tp-letterhead-blank".*?</td>#s', '', $without);
    $shown = preg_replace('#<(script|style|title)\b.*?</\1>#s', '', $shown);
    check('without: the school name is nowhere visible on the page', $institution === '' || !str_contains(strip_tags($shown), $institution), $institution);
    check('without: the QR verification is kept', substr_count($without, 'class="tp-verify-qr"') === $n);
    check('the print screen offers the switch, ticked', (bool) preg_match('#data-param="no_letterhead"\s+checked#', $without));
    check('the marks are the same either way', count($gpas($with)) === $n && $gpas($with) === $gpas($without));

    $sid = StudentEnroll::find($ids[0]);
    $single = $get('/admin/transcript/marksheet-print/' . $sid->student_id, ['enrollment_id' => $sid->id, 'no_letterhead' => '1'])->getContent();
    check('a single print honours it too', !str_contains($single, 'class="tp-sheet-head"') && !str_contains($single, 'class="tp-watermark"'));
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
