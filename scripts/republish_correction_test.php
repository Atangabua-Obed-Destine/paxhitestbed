<?php
/**
 * Unpublish -> correct -> republish, and what the transcript shows.
 *
 * Unpublishing one student's result hides it; it does not unlock its marks.
 * On the Exam Marking screen a saved mark stays locked (greyed out), so a
 * correction tried there comes to nothing and the result was republished
 * unchanged -- which looked like "the transcript did not update" (paxhi.org,
 * FRE1201, 2026-12-03). Republishing now says so when nothing was changed,
 * and the Correction button is the route that changes a locked mark, which
 * the transcript then shows. Rolled back.
 *
 *   php scripts/republish_correction_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Exam;
use App\Models\SubjectMarking;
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
    $flasher = app('flasher.storage_manager');
    $flasher->clear();
    if ($method !== 'GET') {
        $params['_token'] = app('session.store')->token();
    }
    $r = Illuminate\Http\Request::create($uri, $method, $params);
    $r->setLaravelSession(app('session.store'));
    $res = $kernel->handle($r);
    $messages = array_map(fn ($e) => $e->getTitle() . ': ' . $e->getMessage(), $flasher->all());
    return [$res, implode("
", $messages)];
};
$transcriptRow = function (SubjectMarking $m) use ($send) {
    $html = $send('GET', '/admin/transcript/marksheet-bulk', ['students' => (string) $m->student_enroll_id])[0]->getContent();
    $code = $m->subject->code;
    preg_match_all('#<td class="tp-td-code">' . preg_quote(e($code), '#') . '</td>(.*?)</tr>#s', $html, $rows);
    return implode(' / ', array_map(fn ($r) => trim(preg_replace('/\s+/', ' ', strip_tags($r))), $rows[1]));
};

DB::beginTransaction();
try {
    $admin = App\User::where('is_admin', 1)->firstOrFail();
    Auth::guard('web')->login($admin);
    foreach (['subject-marking-direct-edit'] as $perm) {
        if (!$admin->can($perm)) { echo "  SKIP  the admin lacks $perm\n"; DB::rollBack(); exit(0); }
    }

    // A published result with a Final exam entry that is locked.
    $marking = SubjectMarking::with('subject')->where('workflow_state', SubjectMarking::STATE_PUBLISHED)
        ->whereNull('is_published_override')
        ->whereHas('studentEnroll', fn ($q) => $q->whereNotNull('matricule'))
        ->get()->first(fn ($m) => Exam::where('student_enroll_id', $m->student_enroll_id)->where('subject_id', $m->subject_id)
            ->whereHas('type', fn ($q) => $q->where('is_final', 1))->where('marks_locked', 1)->where('achieve_marks', '<', 50)->exists());
    if (!$marking) { echo "  SKIP  no published result with a locked final mark\n"; DB::rollBack(); exit(0); }
    $final = Exam::where('student_enroll_id', $marking->student_enroll_id)->where('subject_id', $marking->subject_id)
        ->whereHas('type', fn ($q) => $q->where('is_final', 1))->first();
    $before = $transcriptRow($marking);
    echo "  result #{$marking->id} ({$marking->subject->code}), total {$marking->total_marks}; transcript: $before\n";

    echo "\n=== unpublished and republished with nothing changed ===\n";
    $send('POST', "/admin/exam/subject-marking/{$marking->id}/unpublish", ['reason' => 'checking a correction path']);
    check('unpublishing hides it', $marking->fresh()->is_published_override === false);
    check('and leaves its marks locked', (int) $final->fresh()->marks_locked === 1);
    $this_ = $marking->fresh();
    $this_->forceFill(['unpublished_at' => now()->subMinute()])->saveQuietly();
    [, $flash] = $send('POST', "/admin/exam/subject-marking/{$marking->id}/republish", []);
    check('republishing says nothing was corrected', str_contains($flash, 'No mark on this result was changed'), substr($flash, 0, 200));
    check('it is published again', $marking->fresh()->is_published_override === null);
    check('the transcript is as it was', $transcriptRow($marking) === $before, $transcriptRow($marking));

    echo "\n=== unpublished, corrected with the Correction button, republished ===\n";
    $send('POST', "/admin/exam/subject-marking/{$marking->id}/unpublish", ['reason' => 'checking a correction path']);
    $m = $marking->fresh();
    $m->forceFill(['unpublished_at' => now()->subMinute()])->saveQuietly();
    $newFinal = min((float) $final->marks, (float) $final->achieve_marks + 5);
    $send('POST', "/admin/exam/subject-marking/{$marking->id}/direct-edit", [
        'reason' => 'correcting the final exam mark',
        'exam_marks' => [$final->id => $newFinal],
    ]);
    check('the correction changes the locked final mark', (float) $final->fresh()->achieve_marks === (float) $newFinal, $final->fresh()->achieve_marks);
    check('and the result total', (float) $marking->fresh()->total_marks !== (float) $marking->total_marks,
        $marking->total_marks . ' -> ' . $marking->fresh()->total_marks);
    [, $flash] = $send('POST', "/admin/exam/subject-marking/{$marking->id}/republish", []);
    check('republishing gives no warning this time', !str_contains($flash, 'No mark on this result was changed'));
    $after = $transcriptRow($marking);
    check('the transcript shows the corrected mark', $after !== $before, "$before  =>  $after");
} catch (\Throwable $e) {
    $fail++;
    echo '  FAIL  exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
