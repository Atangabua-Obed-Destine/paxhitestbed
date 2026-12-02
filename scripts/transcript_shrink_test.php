<?php
/**
 * "Shrink to one page" for sideways transcripts: offered only when
 * transcripts print in landscape, and the fitting script is only on the
 * page when it was asked for. The fit itself happens in the browser; it was
 * checked by printing to PDF (12 students: 17 sheets without, 12 with).
 * Rolled back.
 *
 *   php scripts/transcript_shrink_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\MarksheetSetting;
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
    return $kernel->handle($r)->getContent();
};
$fits = fn (string $html) => str_contains($html, 'window.tpShrinkReady = new Promise');

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    $setting = MarksheetSetting::where('status', '1')->first();
    if (!$setting) { echo "  SKIP  no marksheet setting\n"; DB::rollBack(); exit(0); }
    $enroll = StudentEnroll::whereIn('status', [1, 2])->whereNotNull('matricule')
        ->whereHas('student', fn ($q) => $q->where('status', '1'))->orderByDesc('id')->firstOrFail();
    $bulk = ['students' => (string) $enroll->id];
    $single = ['enrollment_id' => $enroll->id];
    // The print form only appears once the list has students on it.
    $list = fn () => $get('/admin/transcript/marksheet', ['programs' => [$enroll->program_id]]);

    echo "\n=== portrait ===\n";
    $setting->update(['landscape' => 0]);
    $page = $list();
    check('the list does not offer it', str_contains($page, 'name="no_letterhead"') && !str_contains($page, 'name="shrink"'));
    $html = $get('/admin/transcript/marksheet-bulk', $bulk + ['shrink' => '1']);
    check('the print screen does not offer it', !str_contains($html, 'data-param="shrink"'));
    check('and asking for it anyway does nothing', !$fits($html));

    echo "\n=== landscape ===\n";
    $setting->update(['landscape' => 1]);
    check('the list offers it', str_contains($list(), 'name="shrink"'));
    $off = $get('/admin/transcript/marksheet-bulk', $bulk);
    check('the print screen offers it, unticked', (bool) preg_match('#data-param="shrink"\s*>#', $off));
    check('off unless asked for', !$fits($off));
    $on = $get('/admin/transcript/marksheet-bulk', $bulk + ['shrink' => '1']);
    check('ticked when asked for', (bool) preg_match('#data-param="shrink"\s+checked#', $on));
    check('the fitting script is on the page', $fits($on));
    check('Print waits for the fit', str_contains($on, '(window.tpShrinkReady || Promise.resolve()).then(function () { window.print(); })'));
    check('the marks are the same either way', substr_count($on, 'class="tp-records-table') === substr_count($off, 'class="tp-records-table'));
    check('it works with the letterhead off too', $fits($get('/admin/transcript/marksheet-bulk', $bulk + ['shrink' => '1', 'no_letterhead' => '1'])));
    foreach (['print' => 'marksheet-print', 'download' => 'marksheet-download'] as $name => $path) {
        $page = $get("/admin/transcript/$path/" . $enroll->student_id, $single + ['shrink' => '1']);
        check("the single $name fits before printing", $fits($page) && str_contains($page, 'window.tpShrinkReady || Promise.resolve()'));
    }
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
