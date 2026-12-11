<?php
/**
 * End to end: duties on other lecturers' courses (Staff Assignment > Duties).
 *
 *   A. With no duty nothing changes: another lecturer cannot reach the course.
 *   B. A marks duty: the delegate finds the course (my courses, the course
 *      list) and saves its marks; their other screens get nothing new.
 *   C. "Only the records office types": the lecturer reads, cannot change
 *      (submit, draft, import); the delegate still can.
 *   D. After the marks date the records office has its extra days.
 *   E. Exam codes: once someone has that duty, only they fill codes.
 *   F. Exam and class attendance duties add the course on those screens only.
 *   G. A duty opens the page permission it needs; removing it takes it back.
 *   H. The Staff Assignment page lists the duties and warns about codes + marks.
 *
 * Runs on last year's First Semester CA of a real course. Everything is rolled back.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Exam;
use App\Models\ExamMarkDraft;
use App\Models\ExamScriptCode;
use App\Models\ExamType;
use App\Models\MarksDeadline;
use App\Models\StaffDuty;
use App\Services\Academic\AssignedCourses;
use App\Services\Academic\MarksDeadlines;
use App\Services\Academic\MarksProgress;
use App\Services\Academic\StaffDuties;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

config(['mail.default' => 'array']);
Mail::fake();

$log = [];
function step(string $section, string $label, $ok, string $detail = ''): void
{
    global $log;
    $log[] = (bool) $ok;
    echo ($ok ? '  ok    ' : '  FAIL  ') . "[$section] $label" . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
$send = function (string $method, string $uri, array $params = [], bool $json = false) use ($kernel, $session) {
    // a request of its own, as in production: nothing remembered between requests
    app()->forgetInstance(MarksDeadlines::class);
    StaffDuties::flush();
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params);
    if ($json) {
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$body = fn ($res) => json_decode((string) $res->getContent(), true) ?: [];
$as = function (User $who) {
    Auth::guard('web')->logout();
    Auth::guard('web')->login(User::find($who->id));
    StaffDuties::flush();
};
$page = fn ($res) => html_entity_decode((string) $res->getContent(), ENT_QUOTES);

$before = [];
foreach (['exams', 'exam_mark_drafts', 'exam_script_codes', 'marks_deadlines', 'staff_duties', 'subject_markings', 'student_attendances'] as $t) {
    $before[$t] = DB::table($t)->count();
}
$sumBefore = DB::table('exams')->sum('achieve_marks');

DB::beginTransaction();
try {
    $ca = ExamType::where('is_final', 0)->where('status', 1)->first();
    $final = ExamType::where('is_final', 1)->where('status', 1)->first();
    $progress = app(MarksProgress::class);
    $sessionId = 2;
    $plain = fn ($id) => ($u = User::find($id)) && !$u->hasRole('Super Admin') && !$u->can(MarksDeadlines::PERMISSION)
        && DB::table('staff_assignments')->where('user_id', $id)->doesntExist();

    // a lecturer's own course, and another lecturer to be the records office
    $all = $progress->courses($sessionId, 1, $ca);
    $alone = $all->groupBy('key')->filter(fn ($r) => $r->count() === 1)->flatten(1);
    $mine = $alone->where('teacher_id', '>', 0)->groupBy('teacher_id')->first(fn ($rows, $id) => $plain($id) && User::find($id)->can('exam-marking') && User::find($id)->can('exam-import'));
    $lecturer = User::find($mine->first()['teacher_id']);
    $path = fn (array $c) => ['url' => preg_replace('~^.*?(?=/admin/)~', '', $c['url'])] + $c;
    $one = $path($mine[0]);
    $officerId = $all->where('teacher_id', '>', 0)->where('teacher_id', '!=', $lecturer->id)->pluck('teacher_id')->unique()
        ->first(fn ($id) => $plain($id) && User::find($id)->can('exam-marking')
            && !DB::table('class_routines')->where('subject_id', $one['subject_id'])->where('teacher_id', $id)->exists());
    $officer = User::find($officerId);
    $admin = User::role('Super Admin')->first();
    $office = User::role('Academic Affairs')->where('status', 1)->first() ?? $admin;
    step('setup', 'a lecturer, their course, and another lecturer', $lecturer && $officer, $one['codes'] . ' / ' . optional($officer)->name);

    DB::table('sessions')->update(['current' => 0]);
    DB::table('sessions')->where('id', $sessionId)->update(['current' => 1]);
    DB::table('marks_deadlines')->where('session_id', $sessionId)->delete();
    StaffDuty::query()->delete();

    $examsOf = fn (array $course, ExamType $type) => Exam::where('subject_id', $course['subject_id'])->where('exam_type_id', $type->id)
        ->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $sessionId)->whereIn('status', [1, 2])
            ->whereHas('semester', fn ($s) => $s->where('semester_type', 1)->where('is_resit', 0)))->orderBy('id')->get();
    $rows = $examsOf($one, $ca);
    Exam::whereIn('id', $rows->pluck('id'))->update(['achieve_marks' => null, 'marks_locked' => 0, 'note' => null]);
    $form = fn (array $marks) => ['subject' => $one['subject_id'], 'type' => $ca->id, 'session' => $sessionId, 'marks' => $marks];
    $mark = fn ($exam) => Exam::find($exam->id)->achieve_marks;
    $courseList = function (User $who, ?string $duty) use ($send, $one, $sessionId, $body) {
        return collect($body($send('POST', '/filter-techer-subject', ['program' => $one['program_id'] ?? null, 'session' => $sessionId] + ($duty ? ['duty' => $duty] : []), true)))->pluck('id')->map(fn ($i) => (int) $i)->all();
    };
    $one['program_id'] = (int) DB::table('student_enrolls')->where('id', $rows[0]->student_enroll_id)->value('program_id');
    $myCourses = fn (User $who, ?string $duty) => AssignedCourses::forUser($who->id, $duty)->flatMap(fn ($p) => collect($p['subjects'])->pluck('subject_id'))->map(fn ($i) => (int) $i)->all();

    // ---- A. no duty ------------------------------------------------------
    $as($officer);
    step('A', 'another lecturer does not get the course in the list', !in_array($one['subject_id'], $courseList($officer, StaffDuties::MARKS), true));
    step('A', 'nor in their courses', !in_array($one['subject_id'], $myCourses($officer, StaffDuties::MARKS), true));
    step('A', 'and cannot open the sheet', !str_contains($page($send('GET', $one['url'])), 'name="marks[' . $rows[0]->id . ']"'));
    $as($lecturer);
    $html = $page($send('GET', $one['url']));
    step('A', 'the lecturer works on it as before', preg_match('/name="marks\[' . $rows[0]->id . '\]"(?![^>]*disabled)[^>]*>/', $html) && !str_contains($html, 'typed by the records office'));
    $codesPage = $page($send('GET', '/admin/exam/student-exam-config'));
    step('A', 'exam codes are open as before', !str_contains($codesPage, 'Exam codes are filled by the staff given that duty'));

    // ---- B. a marks duty --------------------------------------------------
    $as($admin);
    $r = $send('POST', '/admin/staff-duty', ['user_id' => $officer->id, 'duties' => [StaffDuties::MARKS], 'faculty_id' => DB::table('programs')->where('id', $one['program_id'])->value('faculty_id'),
        'program_ids' => [$one['program_id']], 'course_ids' => [$one['subject_id']], 'lecturer_keeps_entry' => 1]);
    $duty = StaffDuty::where('user_id', $officer->id)->first();
    step('B', 'the duty is given for one course', $r->getStatusCode() === 302 && $duty && $duty->scope_type === 'subject' && (int) $duty->scope_id === (int) $one['subject_id'] && $duty->lecturer_keeps_entry);

    $as($officer);
    step('B', 'the delegate gets the course in the marks course list', in_array($one['subject_id'], $courseList($officer, StaffDuties::MARKS), true));
    step('B', 'and in their courses on the marks screen', in_array($one['subject_id'], $myCourses($officer, StaffDuties::MARKS), true));
    step('B', 'but not on the class attendance screens', !in_array($one['subject_id'], $courseList($officer, StaffDuties::CLASS_ATTENDANCE), true)
        && !in_array($one['subject_id'], $myCourses($officer, StaffDuties::CLASS_ATTENDANCE), true));
    $html = $page($send('GET', $one['url']));
    step('B', 'the sheet opens for them', preg_match('/name="marks\[' . $rows[0]->id . '\]"(?![^>]*disabled)[^>]*>/', $html));
    $send('POST', '/admin/exam/exam-marking', $form([$rows[0]->id => '12']));
    step('B', 'and their marks are saved', (float) $mark($rows[0]) === 12.0);
    $as($lecturer);
    $send('POST', '/admin/exam/exam-marking', $form([$rows[1]->id => '13']));
    step('B', 'the lecturer still types too (keeps entry)', (float) $mark($rows[1]) === 13.0);

    // ---- C. only the records office types -------------------------------
    $as($admin);
    $send('POST', '/admin/staff-duty', ['user_id' => $officer->id, 'duties' => [StaffDuties::MARKS], 'faculty_id' => 1, 'program_ids' => [$one['program_id']], 'course_ids' => [$one['subject_id']], 'lecturer_keeps_entry' => 0]);
    step('C', 'the same duty is switched to records office only (no second row)', StaffDuty::where('user_id', $officer->id)->count() === 1 && !StaffDuty::where('user_id', $officer->id)->value('lecturer_keeps_entry'));

    $as($lecturer);
    $html = $page($send('GET', $one['url']));
    step('C', 'the lecturer is told who types', str_contains($html, 'typed by the records office') && str_contains($html, $officer->first_name));
    step('C', 'and the boxes are read only', preg_match('/name="marks\[' . $rows[2]->id . '\]"[^>]*disabled/s', $html));
    $send('POST', '/admin/exam/exam-marking', $form([$rows[2]->id => '14']));
    step('C', 'submitting is refused', $mark($rows[2]) === null);
    $r = $send('POST', '/admin/exam/exam-marking/draft', $form([$rows[2]->id => '14']), true);
    step('C', 'a draft is refused, with the reason', $r->getStatusCode() === 422 && str_contains($body($r)['message'] ?? '', 'records office') && !ExamMarkDraft::where('exam_id', $rows[2]->id)->exists(), $body($r)['message'] ?? $r->getStatusCode());
    step('C', 'the rule refuses the lecturer, lets the delegate and a Super Admin', !StaffDuties::mayTypeMarks($lecturer, $one['subject_id'], $one['program_id'])
        && StaffDuties::mayTypeMarks($officer, $one['subject_id'], $one['program_id']) && StaffDuties::mayTypeMarks($admin, $one['subject_id'], $one['program_id']));
    $as($officer);
    $send('POST', '/admin/exam/exam-marking', $form([$rows[2]->id => '15']));
    step('C', 'the delegate still types', (float) $mark($rows[2]) === 15.0);

    // ---- D. the marks date ----------------------------------------------
    $as($office);
    $set = ['session_id' => $sessionId, 'semester_type' => 1, 'exam_type_id' => $ca->id];
    $send('POST', '/admin/exam/marks-deadline', $set + ['closes_at' => now()->addDays(3)->format('Y-m-d H:i'), 'office_extra_days' => 7]);
    $deadline = MarksDeadline::where('session_id', $sessionId)->first();
    step('D', 'the office sets a date with 7 extra days for the records office', $deadline && (int) $deadline->office_extra_days === 7);
    MarksDeadline::where('id', $deadline->id)->update(['closes_at' => now()->subHour()]);
    $as($officer);
    $html = $page($send('GET', $one['url']));
    step('D', 'past the date the records office is told it has until …', str_contains($html, 'As the records office you can still enter them until'));
    $send('POST', '/admin/exam/exam-marking', $form([$rows[3]->id => '16']));
    step('D', 'and its marks are still saved', (float) $mark($rows[3]) === 16.0);
    MarksDeadline::where('id', $deadline->id)->update(['office_extra_days' => 0]);
    $send('POST', '/admin/exam/exam-marking', $form([$rows[4]->id => '17']));
    step('D', 'with no extra days it is closed for them too', $mark($rows[4]) === null);
    MarksDeadline::where('id', $deadline->id)->delete();

    // ---- E. exam codes --------------------------------------------------
    $finals = $examsOf($one, $final)->filter(fn ($e) => $e->studentEnroll && (int) $e->studentEnroll->program_id === $one['program_id'])->values();
    $codesForm = fn (array $codes) => ['student_exam_ids' => $codes, 'faculty' => 1, 'program' => $one['program_id'], 'session' => $sessionId, 'subject' => $one['subject_id'], 'type' => $final->id];
    $as($admin);
    $send('POST', '/admin/staff-duty', ['user_id' => $officer->id, 'duties' => [StaffDuties::EXAM_CODES], 'faculty_id' => 1, 'program_ids' => [$one['program_id']], 'course_ids' => [$one['subject_id']]]);
    step('E', 'the exam codes duty is given', StaffDuty::where('user_id', $officer->id)->where('duty', StaffDuties::EXAM_CODES)->exists());
    $as($lecturer);
    step('E', 'the lecturer is told who fills codes', str_contains($page($send('GET', '/admin/exam/student-exam-config')), 'Exam codes are filled by the staff given that duty'));
    step('E', 'and no longer gets the course in the codes list', !in_array($one['subject_id'], $courseList($lecturer, StaffDuties::EXAM_CODES), true)
        && in_array($one['subject_id'], $courseList($lecturer, StaffDuties::MARKS), true));
    if ($finals->isNotEmpty()) {
        ExamScriptCode::where('exam_id', $finals[0]->id)->delete();
        $send('POST', '/admin/exam/student-exam-config', $codesForm([$finals[0]->id => 'ZZ-T1']));
        step('E', 'a code the lecturer types is not saved', !ExamScriptCode::where('exam_id', $finals[0]->id)->exists());
        $as($officer);
        step('E', 'the delegate gets the course in the codes list', in_array($one['subject_id'], $courseList($officer, StaffDuties::EXAM_CODES), true));
        $send('POST', '/admin/exam/student-exam-config', $codesForm([$finals[0]->id => 'ZZ-T1']));
        step('E', 'and their code is saved', ExamScriptCode::where('exam_id', $finals[0]->id)->value('anonymous_code') === 'ZZ-T1');
    } else {
        step('E', 'no final exam rows to fill codes on (skipped)', true);
    }
    $as($admin);
    $html = $page($send('GET', '/admin/staff-assignment'));
    step('H', 'the page lists the duties, warns about codes + marks and says codes are restricted', str_contains($html, 'Duties on other lecturers') && str_contains($html, 'Enter CA and Final marks')
        && str_contains($html, 'Fill student exam codes') && str_contains($html, 'they can tell whose final script is whose') && str_contains($html, 'exam codes are now filled only by'));
    StaffDuty::where('duty', StaffDuties::EXAM_CODES)->delete();
    $as($lecturer);
    step('E', 'with no one given the duty, codes are open again', in_array($one['subject_id'], $courseList($lecturer, StaffDuties::EXAM_CODES), true));

    // ---- F. attendance duties ---------------------------------------------
    $as($admin);
    $send('POST', '/admin/staff-duty', ['user_id' => $officer->id, 'duties' => [StaffDuties::CLASS_ATTENDANCE, StaffDuties::EXAM_ATTENDANCE], 'faculty_id' => 1, 'program_ids' => [$one['program_id']]]);
    step('F', 'attendance duties given for the whole programme', StaffDuty::where('user_id', $officer->id)->where('scope_type', 'program')->count() === 2);
    $as($officer);
    step('F', 'class attendance gets the course', in_array($one['subject_id'], $courseList($officer, StaffDuties::CLASS_ATTENDANCE), true)
        && in_array($one['subject_id'], $myCourses($officer, StaffDuties::CLASS_ATTENDANCE), true));
    $fac = DB::table('programs')->where('id', $one['program_id'])->value('faculty_id');
    $html = $page($send('GET', '/admin/exam/exam-attendance?faculty=' . $fac . '&program=' . $one['program_id'] . '&session=' . $sessionId));
    step('F', 'exam attendance lists the course', preg_match('/<option value="' . $one['subject_id'] . '"/', $html));

    // ---- G. permissions -----------------------------------------------------
    $outsider = User::where('status', 1)->get()->first(fn ($u) => !$u->can('exam-attendance') && !$u->hasRole('Super Admin') && !$u->hasRole('Student'));
    if ($outsider) {
        StaffDuties::flush();
        $had = $outsider->can('exam-attendance');
        StaffDuty::create(['user_id' => $outsider->id, 'duty' => StaffDuties::EXAM_ATTENDANCE, 'scope_type' => 'program', 'scope_id' => $one['program_id']]);
        StaffDuties::flush();
        $got = User::find($outsider->id)->can('exam-attendance');
        $markingToo = User::find($outsider->id)->can('exam-marking');
        StaffDuty::where('user_id', $outsider->id)->delete();
        StaffDuties::flush();
        step('G', 'a duty opens its page permission, and only that one', !$had && $got && ($markingToo === $outsider->can('exam-marking')) && !User::find($outsider->id)->can('exam-attendance'), $outsider->name);
    } else {
        step('G', 'everyone already has exam attendance (skipped)', true);
    }

    // removing a duty
    $as($admin);
    $marksDuty = StaffDuty::where('user_id', $officer->id)->where('duty', StaffDuties::MARKS)->first();
    $send('DELETE', '/admin/staff-duty/' . $marksDuty->id);
    $as($officer);
    step('G', 'removing the marks duty takes the course away again', !StaffDuty::find($marksDuty->id) && !in_array($one['subject_id'], $courseList($officer, StaffDuties::MARKS), true));
    $as($lecturer);
    $html = $page($send('GET', $one['url']));
    step('G', 'and gives the lecturer their sheet back', !str_contains($html, 'typed by the records office') && preg_match('/name="marks\[\d+\]"(?![^>]*disabled)[^>]*>/', $html));
} catch (Throwable $e) {
    step('run', get_class($e) . ': ' . $e->getMessage(), false, basename($e->getFile()) . ':' . $e->getLine());
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

$after = collect($before)->map(fn ($v, $t) => DB::table($t)->count())->all();
step('end', 'everything was rolled back', $after === $before && (string) DB::table('exams')->sum('achieve_marks') === (string) $sumBefore);

$good = count(array_filter($log));
echo "\n$good of " . count($log) . " checks passed\n";
exit($good === count($log) ? 0 : 1);
