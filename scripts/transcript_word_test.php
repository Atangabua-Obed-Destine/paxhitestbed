<?php
/**
 * "Download Word" on the bulk transcript screen: the run as a .docx with
 * editable tables, built from the same rendered page as the printout, so its
 * figures are the page's own. Skips where the server cannot make one.
 * Rolled back.
 *
 *   php scripts/transcript_word_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarksheetSetting;
use App\Models\StudentEnroll;
use App\Services\TranscriptWord;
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
// The parts of a .docx: the text, and the pictures in it.
$open = function (string $bytes): array {
    $f = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($f, $bytes);
    $zip = new ZipArchive();
    $parts = ['xml' => '', 'media' => 0, 'headers' => ''];
    if ($zip->open($f) === true) {
        $parts['xml'] = (string) $zip->getFromName('word/document.xml');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (str_starts_with($n, 'word/media/')) { $parts['media']++; }
            if (preg_match('#^word/header\d+\.xml$#', $n)) { $parts['headers'] .= $zip->getFromName($n); }
        }
        $zip->close();
    }
    unlink($f);
    return $parts;
};
$plain = fn (string $xml) => html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1);

if (!app(TranscriptWord::class)->available()) { echo "  SKIP  Word export not available on this server\n"; exit(0); }

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    $setting = MarksheetSetting::where('status', '1')->firstOrFail();
    $ids = StudentEnroll::whereIn('status', [1, 2])->whereNotNull('matricule')
        ->whereHas('student', fn ($q) => $q->where('status', '1'))->whereHas('subjects')
        ->orderByDesc('id')->limit(3)->pluck('id');
    $students = $ids->implode(',');

    foreach ([1 => 'sideways', 0 => 'portrait'] as $landscape => $mode) {
        echo "\n=== $mode ===\n";
        $setting->update(['landscape' => $landscape]);
        $page = $get('/admin/transcript/marksheet-bulk', ['students' => $students, 'shrink' => '1'])->getContent();
        if ($landscape) {
            check('the print screen offers Download Word', str_contains($page, 'id="download-word"'));
        }
        $res = $get('/admin/transcript/marksheet-bulk-word', ['students' => $students, 'shrink' => '1']);
        $doc = $open((string) $res->getContent());
        check('it answers with a Word file', $res->getStatusCode() === 200 && $doc['xml'] !== ''
            && str_contains((string) $res->headers->get('Content-Disposition'), '.docx'), $res->getStatusCode());
        $text = $plain($doc['xml']);
        check('one section (new page) per student', substr_count($doc['xml'], '<w:sectPr') === $ids->count(), substr_count($doc['xml'], '<w:sectPr'));
        check(($landscape ? 'sideways' : 'upright') . ' A4', $landscape ? str_contains($doc['xml'], 'w:orient="landscape"') : !str_contains($doc['xml'], 'w:orient="landscape"'));

        // The figures are the page's own: every GPA and every course line.
        preg_match_all('#Cumulative GPA</span>\s*<span[^>]*>([\d.]+)#', $page, $gpa);
        $missing = array_filter($gpa[1], fn ($g) => !str_contains($text, $g));
        check('every cumulative GPA is the printed one', count($gpa[1]) === $ids->count() && !$missing, json_encode($gpa[1]));
        preg_match_all('#<td class="tp-td-code">([^<]+)</td>#', $page, $codes);
        check('every course on the printout is in the Word file', substr_count($doc['xml'], '<w:tr') > count($codes[1])
            && !array_filter(array_unique($codes[1]), fn ($c) => !str_contains($text, trim(html_entity_decode($c)))));
        preg_match_all('#/verify-transcript/(TRN-[A-Z0-9]+)#', $page, $codesV);
        check('the verification references are the printed ones', count(array_unique($codesV[1])) === $ids->count()
            && !array_filter(array_unique($codesV[1]), fn ($c) => !str_contains($text, $c)));
        check('letterhead, watermark and QR codes are pictures in it', $doc['media'] >= 2 + $ids->count(), $doc['media']);
    }

    echo "\n=== without the letterhead ===\n";
    $setting->update(['landscape' => 1]);
    $doc = $open((string) $get('/admin/transcript/marksheet-bulk-word', ['students' => $students, 'no_letterhead' => '1'])->getContent());
    check('no letterhead or watermark: only the QR codes are pictures', $doc['media'] === $ids->count(), $doc['media']);
    $one = $get('/admin/transcript/marksheet-bulk-word', ['students' => (string) $ids[0]]);
    check('one student: named for their matriculation number',
        str_contains((string) $one->headers->get('Content-Disposition'), 'Transcript-' . StudentEnroll::find($ids[0])->matricule . '.docx'));
    check('nothing left behind on the server', !glob(storage_path('app/transcript-pdf/*')));
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
