<?php
/**
 * Form A3 follows the student's course registration.
 *
 * The form's course list was written only when the student registered from
 * their own page, so a course dropped anywhere else (admin Add/Drop, the
 * student's drop button, a fix to the semester's courses) stayed on it, and a
 * renamed course kept its old title. It now follows the registration whenever
 * it is shown, listed or verified, keeping its verification code. Rolled back.
 *
 *   php scripts/form_a3_sync_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Student\FormA3Controller;
use App\Models\FormA3Record;
use App\Models\Student;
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
$get = function (string $uri) use ($kernel) {
    $r = Illuminate\Http\Request::create($uri, 'GET');
    $r->setLaravelSession(app('session.store'));
    return $kernel->handle($r);
};
$codes = fn (FormA3Record $r) => array_column($r->fresh()->subjects_snapshot ?? [], 'code');

DB::beginTransaction();
try {
    $enroll = StudentEnroll::whereNotNull('matricule')->where('status', 1)->whereHas('student', fn ($q) => $q->where('status', '!=', 0))
        ->whereHas('subjects', null, '>=', 3)->orderByDesc('id')->first();
    if (!$enroll) { echo "  SKIP  no enrolment with three courses\n"; DB::rollBack(); exit(0); }
    $student = Student::find($enroll->student_id);
    $subjects = $enroll->subjects()->get();
    $record = FormA3Controller::generateFormA3($student, $enroll, $subjects);
    $code = $record->fresh()->verification_code;
    $dropped = $subjects[0];
    $renamed = $subjects[1];
    check('the form starts with every registered course', count($codes($record)) === $subjects->count());

    // The registration changes somewhere other than the student's own page.
    $enroll->subjects()->detach($dropped->id);
    DB::table('subjects')->where('id', $renamed->id)->update(['title' => 'Renamed For Test ' . $renamed->id]);
    check('before anyone opens it, the form is stale (the bug)', in_array($dropped->code, $codes($record), true));

    echo "\n=== the admin opens it ===\n";
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    $page = $get('/admin/admission/student-form-a3/' . $record->id . '/preview');
    $html = $page->getContent();
    check('it opens', $page->getStatusCode() === 200, $page->getStatusCode());
    check('the dropped course is gone from the page', !str_contains($html, '>' . e($dropped->title) . '<') && !in_array($dropped->code, $codes($record), true));
    check('the renamed course shows its new title', str_contains($html, 'Renamed For Test ' . $renamed->id));
    $fresh = $record->fresh();
    check('the credits are the registration\'s', (int) $fresh->total_credits === (int) $enroll->subjects()->sum('credit_hour'), $fresh->total_credits);
    check('the verification code is kept', $fresh->verification_code === $code);

    echo "\n=== a form already up to date is left alone ===\n";
    DB::table('form_a3_records')->where('id', $record->id)->update(['updated_at' => '2020-01-01 00:00:00']);
    $get('/admin/admission/student-form-a3/' . $record->id . '/download');
    check('opening it again writes nothing', (string) DB::table('form_a3_records')->where('id', $record->id)->value('updated_at') === '2020-01-01 00:00:00');

    echo "\n=== the student and the public verification see the same ===\n";
    $enroll->subjects()->attach($dropped->id);   // re-registered
    Auth::guard('web')->logout();
    Auth::guard('student')->login($student);
    $mine = $get('/student/form-a3/download/' . $record->id);
    check('the student\'s copy opens', $mine->getStatusCode() === 200, $mine->getStatusCode());
    check('and shows the course registered again', in_array($dropped->code, $codes($record), true));
    $enroll->subjects()->detach($dropped->id);
    Auth::guard('student')->logout();
    $verify = $get('/verify-form-a3/' . $code);
    check('the verification page opens', $verify->getStatusCode() === 200, $verify->getStatusCode());
    check('and lists the registration as it is now', !in_array($dropped->code, $codes($record), true));

    echo "\n=== the admin list ===\n";
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    $enroll->subjects()->attach($dropped->id);
    $list = $get('/admin/admission/student-form-a3?session=' . $enroll->session_id . '&semester=' . $enroll->semester_id);
    check('the list opens', $list->getStatusCode() === 200, $list->getStatusCode());
    check('and brings the listed forms up to date', in_array($dropped->code, $codes($record), true),
        'form ' . json_encode($codes($record)) . ' registered ' . json_encode($enroll->subjects()->pluck('code')) . ' listed ' . (str_contains($list->getContent(), '/' . $record->id . '/preview') ? 'yes' : 'no'));
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
