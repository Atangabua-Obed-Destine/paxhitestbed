<?php
/**
 * "Download PDF" on the bulk transcript screen: the server saves the run as
 * one PDF (headless Chrome), matching the printout -- one page per student
 * with shrink to one page, sideways A4. Skips where Chrome is not installed.
 * Rolled back.
 *
 *   php scripts/transcript_pdf_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarksheetSetting;
use App\Models\StudentEnroll;
use App\Services\TranscriptPdf;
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
$pages = fn (string $pdf) => preg_match_all('#/Type\s*/Page[^s]#', $pdf);

if (!app(TranscriptPdf::class)->available()) { echo "  SKIP  no Chrome on this server\n"; exit(0); }

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    MarksheetSetting::where('status', '1')->firstOrFail()->update(['landscape' => 1]);
    $ids = StudentEnroll::whereIn('status', [1, 2])->whereNotNull('matricule')
        ->whereHas('student', fn ($q) => $q->where('status', '1'))->whereHas('subjects')
        ->orderByDesc('id')->limit(4)->pluck('id');
    $students = $ids->implode(',');

    $screen = $get('/admin/transcript/marksheet-bulk', ['students' => $students, 'shrink' => '1'])->getContent();
    check('the print screen offers Download PDF', str_contains($screen, 'id="download-pdf"'));
    check('and it keeps the switches that are on', (bool) preg_match('#data-url="[^"]*marksheet-bulk-pdf\?[^"]*shrink=1#', $screen));

    $res = $get('/admin/transcript/marksheet-bulk-pdf', ['students' => $students, 'shrink' => '1']);
    $pdf = (string) $res->getContent();
    check('it answers with a PDF file', $res->getStatusCode() === 200 && str_starts_with($pdf, '%PDF')
        && str_contains((string) $res->headers->get('Content-Disposition'), 'attachment'), $res->getStatusCode());
    check('one page per student when shrunk to one page', $pages($pdf) === $ids->count(), $pages($pdf) . ' pages for ' . $ids->count());
    check('A4 on its side', (bool) preg_match('#/MediaBox\s*\[0 0 841\.9\d* 59[45]\.9\d*\]#', $pdf));
    check('named for the run', str_contains((string) $res->headers->get('Content-Disposition'), 'Transcripts-' . $ids->count() . '-students-'));

    $one = $get('/admin/transcript/marksheet-bulk-pdf', ['students' => (string) $ids[0], 'shrink' => '1']);
    $matric = StudentEnroll::find($ids[0])->matricule;
    check('one student: named for their matriculation number', str_contains((string) $one->headers->get('Content-Disposition'), 'Transcript-' . $matric));
    check('nothing left behind on the server', !glob(storage_path('app/transcript-pdf/*')));
    check('no students picked: back to the list', $get('/admin/transcript/marksheet-bulk-pdf', ['students' => ''])->getStatusCode() === 302);
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
