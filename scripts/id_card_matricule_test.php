<?php
/**
 * ID card list: a First Semester, Year 1 student's matricule can be corrected
 * there, as their name can (the school handed the 2026/2027 intake matricules
 * by hand before the system issued its own). Nobody else's can. Rolled back.
 *
 *   php scripts/id_card_matricule_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Admin\StudentIdCardController;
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
$send = function (string $method, string $uri, array $params = []) use ($kernel) {
    if ($method !== 'GET') { $params['_token'] = app('session.store')->token(); }
    $r = Illuminate\Http\Request::create($uri, $method, $params);
    $r->setLaravelSession(app('session.store'));
    return $kernel->handle($r);
};
$save = fn (int $enrollId, string $m) => $send('POST', "/admin/admission/id-card-update-matricule/$enrollId", ['matricule' => $m]);

DB::beginTransaction();
try {
    Auth::guard('web')->login(App\User::where('is_admin', 1)->firstOrFail());
    $first = StudentIdCardController::firstSemesterIds();
    $fresh = StudentEnroll::whereIn('semester_id', $first)->whereNotNull('matricule')
        ->whereHas('student', fn ($q) => $q->where('status', '1'))
        ->get()->first(fn ($e) => StudentEnroll::where('student_id', $e->student_id)->whereNotIn('semester_id', $first)->doesntExist());
    $continuing = StudentEnroll::whereNotIn('semester_id', $first)->whereNotNull('matricule')->orderByDesc('id')->first();
    $firstOfContinuing = $continuing ? StudentEnroll::where('student_id', $continuing->student_id)->whereIn('semester_id', $first)->first() : null;
    if (!$fresh || !$continuing) { echo "  SKIP  need a first-semester-only student and a continuing one\n"; DB::rollBack(); exit(0); }

    echo "\n=== who may be corrected ===\n";
    $editable = StudentIdCardController::matriculeEditableIds(collect(array_filter([$fresh, $continuing, $firstOfContinuing])));
    check('a First Semester, Year 1 student who has gone no further', in_array($fresh->id, $editable, true));
    check('not a student in a later semester', !in_array($continuing->id, $editable, true));
    if ($firstOfContinuing) {
        check('nor through a continuing student\'s old first-semester enrolment', !in_array($firstOfContinuing->id, $editable, true));
    }
    $page = $send('GET', '/admin/admission/id-card', ['student_id' => $fresh->matricule])->getContent();
    check('the list shows the pen beside their matricule', str_contains($page, 'openMatriculeModal(event, ' . $fresh->id . ','));

    echo "\n=== refused ===\n";
    $res = $save($continuing->id, 'PAX99ZZZ001');
    check('a continuing student\'s is refused', $res->getStatusCode() === 422 && $continuing->fresh()->matricule !== 'PAX99ZZZ001');
    $res = $save($fresh->id, $continuing->matricule);
    check('a number another student has is refused, and says whose', $res->getStatusCode() === 422
        && str_contains((string) $res->getContent(), 'already belongs to'), (string) $res->getContent());
    $res = $save($fresh->id, 'A');
    check('a malformed one is refused', $res->getStatusCode() === 422);

    echo "\n=== corrected ===\n";
    $old = $fresh->matricule;
    $student = Student::find($fresh->student_id);
    $wasSame = $student->student_id === $old;
    DB::table('student_class_attendances')->insert([
        'class_session_id' => DB::table('class_sessions')->value('id') ?? 1, 'student_enroll_id' => $fresh->id,
        'matricule' => $old, 'status' => 'present', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $issued = DB::table('transcript_records')->where('student_id', $student->id)->pluck('matricule', 'id');
    $new = 'PAX26TST' . random_int(100, 999);
    $res = $save($fresh->id, strtolower(" $new "));
    $json = json_decode((string) $res->getContent(), true);
    check('it saves, tidied to capitals with no spaces', $res->getStatusCode() === 200 && ($json['matricule'] ?? '') === $new, (string) $res->getContent());
    check('the enrolment carries it', $fresh->fresh()->matricule === $new);
    check('so does the student record (it held the same number)', !$wasSame || $student->fresh()->student_id === $new, $student->fresh()->student_id);
    check('and the attendance taken under it', DB::table('student_class_attendances')->where('student_enroll_id', $fresh->id)->where('matricule', $old)->doesntExist()
        && DB::table('student_class_attendances')->where('student_enroll_id', $fresh->id)->where('matricule', $new)->exists());
    check('the change is in the audit log', DB::table('audit_logs')->where('auditable_id', $fresh->id)->where('auditable_type', 'like', '%StudentEnroll')
        ->where('new_values', 'like', '%' . $new . '%')->exists());
    check('transcripts already issued keep the number they were issued with',
        DB::table('transcript_records')->where('student_id', $student->id)->pluck('matricule', 'id')->all() === $issued->all());
    $card = $send('GET', '/admin/admission/id-card-print/' . $fresh->id)->getContent();
    check('the ID card prints the new number', str_contains($card, $new) && !str_contains($card, $old));
    check('the old number is free again', StudentEnroll::where('matricule', $old)->doesntExist());
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
