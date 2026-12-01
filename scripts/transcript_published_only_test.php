<?php
/**
 * "Only semesters with published marks" on the transcript.
 *
 * A transcript printed mid-year should be able to leave off the semester still
 * being taught (no published marks yet) instead of listing its courses with a
 * dash in every column. It is an option: without it the transcript is exactly
 * as before. It must not change the GPA, credits or the verification record,
 * which only ever count published marks. Rolled back.
 *
 *   php scripts/transcript_published_only_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Models\TranscriptRecord;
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
$headers = function (string $html): array {
    preg_match_all('#tp-sem-header">\s*<td colspan="9">(.*?)</td>#s', $html, $m);
    return array_map(fn ($h) => trim(html_entity_decode(strip_tags($h))), $m[1]);
};
$figure = function (string $html, string $label): ?string {
    return preg_match('#' . $label . '</span>\s*<span[^>]*>([^<]+)#s', $html, $m) ? trim($m[1]) : null;
};
$published = fn ($enrollIds) => SubjectMarking::whereIn('student_enroll_id', $enrollIds)->get()->filter(fn ($m) => $m->is_visible_to_student);

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());

    // A transcript with at least two semesters that have published marks, so
    // one can be made "still being taught" and the other still shows.
    $pick = null;
    foreach (StudentEnroll::whereHas('subjectMarks')->whereNotNull('session_id')->whereNotNull('semester_id')->whereNotNull('section_id')
                 ->orderByDesc('id')->limit(400)->get() as $e) {
        $line = StudentEnroll::where('student_id', $e->student_id)->where('program_id', $e->program_id)->where('matricule', $e->matricule)
            ->whereNotNull('session_id')->whereNotNull('semester_id')->whereNotNull('section_id')->get();
        $withMarks = $line->filter(fn ($x) => $published([$x->id])->isNotEmpty());
        if ($withMarks->count() >= 2) { $pick = [$e, $line, $withMarks]; break; }
    }
    if (!$pick) { echo "  SKIP  no transcript with two published semesters\n"; DB::rollBack(); exit(0); }
    [$enroll, $line, $withMarks] = $pick;

    // The latest published semester becomes the one being taught: its marks unpublished.
    $taught = $withMarks->sortByDesc('id')->first();
    $taught->load('session', 'semester');
    $taughtHead = $taught->semester->title . ' — ' . $taught->session->title;
    SubjectMarking::where('student_enroll_id', $taught->id)->update(['is_published_override' => 0]);

    echo "\n=== bulk print, option off ===\n";
    $off = $get('/admin/transcript/marksheet-bulk', ['students' => (string) $enroll->id]);
    $offHtml = $off->getContent();
    check('renders', $off->getStatusCode() === 200, $off->getStatusCode());
    $offHeads = $headers($offHtml);
    check('the semester still being taught is listed, as before', (bool) collect($offHeads)->first(fn ($h) => str_starts_with($h, $taughtHead)), json_encode($offHeads));
    $offRecord = TranscriptRecord::where('student_enroll_id', $enroll->id)->first()->only(['cumulative_gpa', 'total_credits', 'credits_earned', 'total_courses', 'standing']);

    echo "\n=== bulk print, option on ===\n";
    $on = $get('/admin/transcript/marksheet-bulk', ['students' => (string) $enroll->id, 'published_only' => '1']);
    $onHtml = $on->getContent();
    check('renders', $on->getStatusCode() === 200, $on->getStatusCode());
    $onHeads = $headers($onHtml);
    check('the semester still being taught is left off', !collect($onHeads)->first(fn ($h) => str_starts_with($h, $taughtHead)), json_encode($onHeads));
    check('every semester with published marks is still there', count($onHeads) >= 1 && collect($onHeads)->every(fn ($h) => in_array($h, $offHeads, true)));
    $onlyEmptyGone = collect($offHeads)->diff($onHeads)->every(function ($h) use ($line, $published) {
        foreach ($line as $x) {
            $x->loadMissing('session', 'semester');
            if (str_starts_with($h, $x->semester->title . ' — ' . $x->session->title) && $published([$x->id])->isNotEmpty()) return false;
        }
        return true;
    });
    check('only semesters with nothing published were dropped', $onlyEmptyGone);
    foreach (['Cumulative GPA', 'Total Credits', 'Credits Earned', 'Courses'] as $l)
        check("$l is the same either way", $figure($offHtml, $l) !== null && $figure($offHtml, $l) === $figure($onHtml, $l), $figure($offHtml, $l) . ' vs ' . $figure($onHtml, $l));
    $onRecord = TranscriptRecord::where('student_enroll_id', $enroll->id)->first()->only(['cumulative_gpa', 'total_credits', 'credits_earned', 'total_courses', 'standing']);
    check('the verification record is the same either way', $offRecord == $onRecord, json_encode([$offRecord, $onRecord]));
    check('the print screen shows the switch, ticked', (bool) preg_match('#id="published-only"[^>]*checked#', $onHtml));
    check('and unticked when off', str_contains($offHtml, 'id="published-only"') && !preg_match('#id="published-only"[^>]*checked#', $offHtml));

    echo "\n=== single print honours it too ===\n";
    $one = $get('/admin/transcript/marksheet-print/' . $enroll->student_id, ['enrollment_id' => $enroll->id, 'published_only' => '1']);
    check('the taught semester is left off a single print', $one->getStatusCode() === 200 && !collect($headers($one->getContent()))->first(fn ($h) => str_starts_with($h, $taughtHead)));

    echo "\n=== the list offers it ===\n";
    $batch = DB::table('batches')->where('id', DB::table('students')->where('id', $enroll->student_id)->value('batch_id'))->value('id');
    $list = $get('/admin/transcript/marksheet', ['batch' => $batch]);
    check('Print Selected carries the option', str_contains($list->getContent(), 'name="published_only"'), $list->getStatusCode());
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
