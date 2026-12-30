<?php
/**
 * Students without a mark: nobody publishes over them without being told.
 *
 *   A. Who is listed: a blank, a draft, a student not on the sheet; not one recorded absent, nor an old result.
 *   B. One course, several courses, several programmes: nothing moves, the names come back.
 *   C. Going on: a reason is asked, kept in the history; a changed list is shown again.
 *   D. Only the complete courses.
 *   E. A final exam also looks at the CA.
 *   F. Course Totals: the whole sheet and one student.
 *   G. The page, the waiting list, the bubble and Performance say it.
 *
 * Always rolled back.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ExamPublishingState as State;
use App\Models\ExamPublishingWorkflowLog as Log;
use App\Models\ExamType;
use App\Services\Academic\Performance;
use App\Services\Academic\ResultsWaiting;
use App\Services\Academic\UnfilledMarks;
use App\Services\Activity\StaffActivity;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$fail = 0;
$n = 0;
function step(string $label, $ok, string $detail = ''): void
{
    global $fail, $n;
    $n++;
    $fail += $ok ? 0 : 1;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

Illuminate\Support\Facades\Mail::fake();
Illuminate\Support\Facades\Notification::fake();
Illuminate\Support\Facades\Queue::fake();
$session = app('session.store');
$session->start();
$last = null;
$send = function (string $method, string $uri, array $params = []) use ($kernel, $session, &$last, &$asked) {
    $asked = null;
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params);
    $request->setLaravelSession($session);
    $last = $kernel->handle($request);

    return $last;
};
// the answer is the page itself: what it asks
$asked = null;
Illuminate\Support\Facades\View::composer('admin.exam-publishing.unfilled-review', function ($view) use (&$asked) {
    $asked = $view->getData()['review'];
});
$review = function () use (&$asked) {
    return $asked;
};

DB::beginTransaction();
try {
    $admin = User::role('Super Admin')->where('status', '1')->first();
    Auth::guard('web')->login($admin);
    $final = ExamType::where('status', '1')->where('is_final', true)->first();
    $ca = ExamType::where('status', '1')->where('is_final', false)->first();
    $svc = app(UnfilledMarks::class);

    // a class with three complete courses
    $class = null;
    foreach (DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->where('x.exam_type_id', $ca->id)->whereNotNull('x.achieve_marks')->where('e.status', 1)
        ->groupBy('e.program_id', 'e.session_id', 'e.semester_id')->orderByRaw('count(*) desc')->get(['e.program_id', 'e.session_id', 'e.semester_id']) as $c) {
        $scope = fn (array $ids) => array_map(fn ($id) => ['program' => $c->program_id, 'session' => $c->session_id, 'semester' => $c->semester_id, 'subject' => $id], $ids);
        $ids = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('students as s', 's.id', '=', 'e.student_id')->where('s.status', 1)->where('e.program_id', $c->program_id)->where('e.session_id', $c->session_id)
            ->where('e.semester_id', $c->semester_id)->whereNotNull('x.achieve_marks')->groupBy('x.subject_id')->havingRaw('count(distinct x.student_enroll_id) > 5')->pluck('x.subject_id')->all();
        $gaps = $svc->in($scope($ids), $final)->pluck('subject')->unique();
        $listed = app(ResultsWaiting::class)->coursesListed((int) $c->program_id, (int) $c->semester_id)->whereIn('id', array_diff($ids, $gaps->all()))->values();
        if ($listed->count() >= 3) {
            $class = $c;
            break;
        }
    }
    [$one, $two, $three] = [$listed[0], $listed[1], $listed[2]];
    echo 'class ' . json_encode($class) . ' ' . $one->code . ' ' . $two->code . ' ' . $three->code . "\n";
    $enrols = DB::table('student_enrolls as e')->join('student_enroll_subject as r', 'r.student_enroll_id', '=', 'e.id')->join('students as s', 's.id', '=', 'e.student_id')->join('exams as x', fn ($j) => $j->on('x.student_enroll_id', '=', 'e.id')->on('x.subject_id', '=', 'r.subject_id')->where('x.exam_type_id', $final->id)->where('x.attendance', 1))
        ->where('e.program_id', $class->program_id)->where('e.session_id', $class->session_id)->where('e.semester_id', $class->semester_id)->where('r.subject_id', $one->id)->where('s.status', 1)->whereIn('e.status', [1, 2])
        ->orderBy('e.id')->get(['e.id', 's.first_name', 's.last_name'])->values();
    $exam = fn (int $i, $type, $subject = null) => DB::table('exams')->where('student_enroll_id', $enrols[$i]->id)->where('subject_id', ($subject ?? $one)->id)->where('exam_type_id', $type->id);
    $who = fn ($type, $subject = null) => $svc->in($scope([($subject ?? $one)->id]), $type);
    $was = $exam(0, $ca)->value('achieve_marks');
    // every course starts at one step
    $all = function ($type, string $state) use ($class, $listed) {
        foreach ($listed as $s) {
            foreach (DB::table('subject_markings as m')->join('student_enrolls as e', 'e.id', '=', 'm.student_enroll_id')->where('e.program_id', $class->program_id)->where('e.session_id', $class->session_id)->where('e.semester_id', $class->semester_id)->where('m.subject_id', $s->id)->pluck('m.id') as $id) {
                DB::table('subject_marking_exam_states')->updateOrInsert(['subject_marking_id' => $id, 'exam_type_id' => $type->id], ['workflow_state' => $state]);
            }
            State::updateOrCreate(['program_id' => $class->program_id, 'session_id' => $class->session_id, 'semester_id' => $class->semester_id, 'section_id' => null, 'subject_id' => $s->id, 'exam_type_id' => $type->id], ['workflow_state' => $state]);
        }
    };
    $state = fn ($subject, $type) => State::where(['program_id' => $class->program_id, 'session_id' => $class->session_id, 'semester_id' => $class->semester_id, 'section_id' => null, 'subject_id' => $subject->id, 'exam_type_id' => $type->id])->first();
    $all($ca, 'draft');

    echo "A. who is listed\n";
    step('a complete course: nobody', $who($ca)->isEmpty() && $who($final)->isEmpty());
    $exam(0, $ca)->update(['achieve_marks' => null]);
    $r = $who($ca);
    step('a blank is listed by name', $r->count() === 1 && $r[0]->enrol === (int) $enrols[0]->id && $r[0]->missing[0]->why === 'no mark typed', $r->map(fn ($x) => UnfilledMarks::line($x))->implode(' | '));
    DB::table('exam_mark_drafts')->insert(['exam_id' => $exam(0, $ca)->value('id'), 'mark' => 12, 'created_at' => now(), 'updated_at' => now()] + (Schema::hasColumn('exam_mark_drafts', 'user_id') ? ['user_id' => $admin->id] : []));
    step('a draft is not a mark, and is said', $who($ca)[0]->missing[0]->why === 'typed as a draft, not submitted');
    DB::table('exam_mark_drafts')->where('exam_id', $exam(0, $ca)->value('id'))->delete();
    $exam(0, $ca)->update(['attendance' => 2]);
    step('recorded absent: not listed', $who($ca)->isEmpty());
    $exam(0, $ca)->update(['attendance' => 1]);
    $kept = (array) $exam(1, $ca)->first();
    $exam(1, $ca)->delete();
    step('registered but not on the sheet: listed', $who($ca)->firstWhere('enrol', (int) $enrols[1]->id)?->missing[0]->why === 'not on the marks sheet');
    DB::table('exams')->insert($kept);
    DB::table('subject_markings')->where('student_enroll_id', $enrols[0]->id)->where('subject_id', $one->id)->update(['source' => 'migrated']);
    step('a result from the old records: not listed', $who($ca)->isEmpty());
    DB::table('subject_markings')->where('student_enroll_id', $enrols[0]->id)->where('subject_id', $one->id)->update(['source' => null]);
    $sid = DB::table('student_enrolls')->where('id', $enrols[0]->id)->value('student_id');
    DB::table('students')->where('id', $sid)->update(['status' => 0]);
    step('a student who left: not listed', $who($ca)->isEmpty());
    DB::table('students')->where('id', $sid)->update(['status' => 1]);
    step('another section: not listed', $svc->in([['program' => $class->program_id, 'session' => $class->session_id, 'semester' => $class->semester_id, 'section' => 999999, 'subject' => $one->id]], $ca)->isEmpty());

    $twin = (array) $exam(3, $ca)->first();
    DB::table('exams')->insert(['id' => null, 'achieve_marks' => null] + $twin);
    step('an empty second row beside the mark: not listed', $who($ca)->doesntContain('enrol', (int) $enrols[3]->id));

    echo "B. nothing moves\n";
    $url = '/admin/exam/exam-publishing';
    $bulk = ['state' => 'submitted', 'subject_ids' => [$one->id, $two->id], 'program_id' => $class->program_id, 'session_id' => $class->session_id, 'semester_id' => $class->semester_id, 'section_id' => '', 'exam_type_id' => $ca->id, 'notes' => 'my note'];
    $name = trim($enrols[0]->first_name . ' ' . $enrols[0]->last_name);
    $page = "$url?faculty=" . DB::table('programs')->where('id', $class->program_id)->value('faculty_id') . "&program={$class->program_id}&session={$class->session_id}&semester={$class->semester_id}&section=0&type={$ca->id}";
    foreach (['one course' => fn () => $send('POST', "$url/{$state($one, $ca)->id}/transition", ['state' => 'submitted']),
        'several courses' => fn () => $send('POST', "$url/bulk-transition", $bulk),
        'several programmes' => fn () => $send('POST', "$url/bulk-transition-multi", ['state' => 'submitted', 'state_ids' => [$state($one, $ca)->id, $state($two, $ca)->id], 'exam_type_id' => $ca->id])] as $label => $do) {
        $do();
        step("$label: stopped, with the name", $last->getStatusCode() === 200 && ($review()['courses'][0]['students'][0]['name'] ?? '') === $name && $review()['students'] === 1);
        step("$label: nothing changed", $state($one, $ca)->workflow_state === 'draft' && $state($two, $ca)->workflow_state === 'draft');
    }
    $html = (string) $send('POST', "$url/bulk-transition", $bulk + ['unfilled_back' => 'http://localhost' . $page])->getContent();
    step('the answer is a page with the question', str_contains($html, 'id="unfilledReview"') && str_contains($html, 'Stop: 1 student has no mark') && str_contains($html, e($name)) && str_contains($html, 'name="subject_ids[]" value="' . $two->id . '"'));
    step('it knows the way back, and only within this site', $review()['back'] === 'http://localhost' . $page && !str_contains((string) $send('POST', "$url/bulk-transition", $bulk + ['unfilled_back' => 'https://elsewhere.test/x'])->getContent(), 'elsewhere.test'));
    step('and offers the complete course alone', str_contains($html, 'Submit only the complete course'));
    $html = (string) $send('GET', $page)->getContent();
    step('the course line says it too', substr_count($html, 'class="small mt-1 unfilled-gaps"') >= 1 && (bool) preg_match('~<span class="course-title">' . preg_quote(e($one->title), '~') . '</span>\s*<details.*?1 student without a mark.*?' . preg_quote(e($name), '~') . '~s', $html), (string) substr_count($html, 'unfilled-gaps"'));

    echo "C. going on\n";
    $send('POST', "$url/bulk-transition", $bulk);
    $sign = $review()['sign'];
    $send('POST', "$url/bulk-transition", $bulk + ['unfilled_ok' => $sign, 'unfilled_reason' => ' ']);
    step('without a reason: asked again', $state($one, $ca)->workflow_state === 'draft' && $review() !== null);
    $send('POST', "$url/bulk-transition", $bulk + ['unfilled_ok' => 'made up', 'unfilled_reason' => 'because I say so']);
    step('without having seen the list: asked again', $state($one, $ca)->workflow_state === 'draft');
    $exam(2, $ca)->update(['achieve_marks' => null]);
    $send('POST', "$url/bulk-transition", $bulk + ['unfilled_ok' => $sign, 'unfilled_reason' => 'report still awaited']);
    step('one more blank since: asked again, with two names', $state($one, $ca)->workflow_state === 'draft' && $review()['students'] === 2);
    $exam(2, $ca)->update(['achieve_marks' => 5]);
    $send('POST', "$url/bulk-transition", $bulk + ['unfilled_ok' => $sign, 'unfilled_reason' => 'report still awaited', 'unfilled_back' => 'http://localhost' . $page]);
    step('and it returns to the page it came from', $last->isRedirect('http://localhost' . $page), (string) $last->headers->get('Location'));
    step('seen, with a reason: both go on', $state($one, $ca)->workflow_state === 'submitted' && $state($two, $ca)->workflow_state === 'submitted' && $review() === null);
    $note = Log::where('exam_publishing_state_id', $state($one, $ca)->id)->latest('id')->value('notes');
    step('the history keeps the note, the name and the reason', str_contains($note, 'my note') && str_contains($note, $name) && str_contains($note, 'report still awaited'), str_replace("\n", ' / ', $note));
    step('the complete course has a plain note', Log::where('exam_publishing_state_id', $state($two, $ca)->id)->latest('id')->value('notes') === 'my note');
    $send('POST', "$url/{$state($one, $ca)->id}/transition", ['state' => 'checked', 'unfilled_ok' => $sign, 'unfilled_reason' => 'report still awaited']);
    step('the next step asks its own question', $state($one, $ca)->workflow_state === 'submitted' && $review() !== null);

    echo "D. only the complete ones\n";
    $all($ca, 'draft');
    $send('POST', "$url/bulk-transition", $bulk + ['unfilled_skip' => 1]);
    step('several courses: only the complete one moved', $state($one, $ca)->workflow_state === 'draft' && $state($two, $ca)->workflow_state === 'submitted');
    $all($ca, 'draft');
    $send('POST', "$url/bulk-transition-multi", ['state' => 'submitted', 'state_ids' => [$state($one, $ca)->id, $state($two, $ca)->id], 'exam_type_id' => $ca->id, 'unfilled_skip' => 1]);
    step('several programmes: the same', $state($one, $ca)->workflow_state === 'draft' && $state($two, $ca)->workflow_state === 'submitted');
    $send('POST', "$url/bulk-transition", ['subject_ids' => [$one->id], 'unfilled_skip' => 1] + $bulk);
    step('no complete one among them: asked', $state($one, $ca)->workflow_state === 'draft' && $review() !== null);

    echo "E. final exam\n";
    $r = $who($final);
    step('a final with the CA blank: listed, naming the CA', $r->count() === 1 && $r[0]->missing[0]->title === $ca->title);
    $exam(0, $ca)->update(['achieve_marks' => $was]);
    $exam(0, $final)->update(['achieve_marks' => null, 'attendance' => 1]);
    step('the final blank: listed for the final, not for the CA', $who($final)->count() === 1 && $who($ca)->isEmpty());
    $all($ca, 'published');
    $all($final, 'draft');
    $send('POST', "$url/{$state($one, $final)->id}/transition", ['state' => 'submitted']);
    step('submitting that final is stopped', $state($one, $final)->workflow_state === 'draft' && $review()['courses'][0]['students'][0]['missing'][0] === $final->title . ': no mark typed');
    $exam(0, $final)->update(['achieve_marks' => 20]);
    $send('POST', "$url/{$state($one, $final)->id}/transition", ['state' => 'submitted']);
    step('mark typed: it goes straight on', $state($one, $final)->workflow_state === 'submitted' && $review() === null);

    echo "F. Course Totals\n";
    $all($ca, 'draft');
    $exam(0, $ca)->update(['achieve_marks' => null]);
    $sheet = ['state' => 'submitted', 'exam_type_id' => $ca->id, 'subject_id' => $one->id, 'program_id' => $class->program_id, 'session_id' => $class->session_id, 'semester_id' => $class->semester_id, 'section_id' => '0', 'cross_program' => 0];
    $k = DB::table('subject_markings')->where('student_enroll_id', $enrols[0]->id)->where('subject_id', $one->id)->value('id');
    $k2 = DB::table('subject_markings')->where('student_enroll_id', $enrols[1]->id)->where('subject_id', $one->id)->value('id');
    $at = fn ($id) => DB::table('subject_marking_exam_states')->where('subject_marking_id', $id)->where('exam_type_id', $ca->id)->value('workflow_state');
    $send('POST', '/admin/exam/subject-marking-bulk-transition', $sheet);
    step('the whole sheet: stopped', $at($k) === 'draft' && $at($k2) === 'draft' && ($review()['students'] ?? 0) === 1);
    $send('POST', '/admin/exam/subject-marking-bulk-transition', ['cross_program' => 1] + $sheet);
    step('all programmes on one sheet: stopped too', $at($k) === 'draft' && ($review()['students'] ?? 0) >= 1);
    $send('POST', '/admin/exam/subject-marking-bulk-transition', $sheet);
    $send('POST', '/admin/exam/subject-marking-bulk-transition', $sheet + ['unfilled_ok' => $review()['sign'], 'unfilled_reason' => 'report still awaited']);
    step('with a reason it goes on', $at($k) === 'submitted' && $at($k2) === 'submitted');
    step('and that student\'s history keeps it', str_contains((string) DB::table('subject_marking_workflow_logs')->where('subject_marking_id', $k)->orderByDesc('id')->value('notes'), 'report still awaited') && !str_contains((string) DB::table('subject_marking_workflow_logs')->where('subject_marking_id', $k2)->orderByDesc('id')->value('notes'), 'report still awaited'));
    $send('POST', "/admin/exam/subject-marking/$k/transition", ['state' => 'checked', 'exam_type_id' => $ca->id]);
    step('one student without a mark: stopped', $at($k) === 'submitted' && ($review()['students'] ?? 0) === 1);
    $plain = User::role('Lecturer')->where('status', '1')->get()->first(fn ($u) => !$u->can('subject-marking-check'));
    if ($plain) {
        Auth::guard('web')->login($plain);
        $send('POST', '/admin/exam/subject-marking-bulk-transition', ['state' => 'checked'] + $sheet);
        step('someone without that right: refused, and shown no names', $at($k) === 'submitted' && $review() === null && !str_contains((string) $last->getContent(), e($name)));
        Auth::guard('web')->login($admin);
    }
    $send('POST', "/admin/exam/subject-marking/$k2/transition", ['state' => 'checked', 'exam_type_id' => $ca->id]);
    step('one student with a mark: goes on', $at($k2) === 'checked' && $review() === null);

    echo "G. said on the pages\n";
    DB::table('subject_marking_exam_states')->update(['workflow_state' => 'published']);
    $all($ca, 'approved');
    $line = app(ResultsWaiting::class)->forUser($admin)->first();
    step('waiting list: one student without a mark', $line && $line->unfilled->count() === 1);
    step('waiting page shows the name', str_contains((string) $send('GET', $url)->getContent(), e($name) . ' (' . $one->code . ')'));
    $item = collect(app(StaffActivity::class)->items(User::find($admin->id)))->firstWhere('key', 'results_approved');
    step('the bubble says it', str_contains($item['sub'] ?? '', '1 student has no mark'), $item['sub'] ?? '-');
    $all($ca, 'published');
    $all($final, 'published');
    DB::table('subject_markings')->where('id', $k)->update(['workflow_state' => 'published', 'total_marks' => 20]);
    $type = DB::table('semesters')->where('id', $class->semester_id)->value('semester_type');
    $html = (string) $send('GET', "/admin/exam/performance?session={$class->session_id}&period=s$type")->getContent();
    step('Performance: published with a part nobody marked', $last->getStatusCode() === 200 && str_contains($html, 'Published without a mark'), $last->getStatusCode() . ' ' . ($last->exception ?? null)?->getMessage() . ' ' . basename((string) ($last->exception ?? null)?->getFile()) . ':' . ($last->exception ?? null)?->getLine());
} catch (\Throwable $e) {
    step('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
}

echo "\n" . ($n - $fail) . " of $n passed\n";
exit($fail ? 1 : 0);
