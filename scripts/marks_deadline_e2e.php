<?php
/**
 * End to end: marks deadlines and marks kept as a draft.
 *
 *   A. Drafts: kept, shown again, never in the results; replaced; refused when
 *      over the maximum; gone once submitted.
 *   B. Submitting: marks lock, blanks stay open, the course counts as in only
 *      when every student has a mark.
 *   C. The office sets the date (who may, the registration warning, removal).
 *   D. After the date: submit, draft, absences and the spreadsheet import are
 *      refused on the server; resits and other semesters are not; the office can.
 *   E. Extra time for one lecturer: one course only, then all; taken back.
 *   F. Who has submitted, reminders, shared courses, the bubble.
 *
 * Runs on last year's First Semester CA of two real courses, emptied first.
 * Everything is rolled back.
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\CourseRegistrationDeadline;
use App\Models\Exam;
use App\Models\ExamMarkDraft;
use App\Models\ExamType;
use App\Models\MarksDeadline;
use App\Models\MarksDeadlineExtension;
use App\Models\StudentAttendance;
use App\Models\SubjectMarking;
use App\Services\Academic\MarksDeadlines;
use App\Services\Academic\MarksProgress;
use App\Services\Activity\StaffActivity;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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
$send = function (string $method, string $uri, array $params = [], bool $json = false, array $files = []) use ($kernel, $session) {
    // a request of its own, as in production: the rules are not remembered
    app()->forgetInstance(MarksDeadlines::class);
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($uri, $method, $params, [], $files);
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
};
$page = fn ($res) => html_entity_decode((string) $res->getContent(), ENT_QUOTES);

$before = [];
foreach (['exams', 'exam_mark_drafts', 'marks_deadlines', 'marks_deadline_extensions', 'marks_reminders', 'subject_markings', 'student_attendances', 'mailbox_threads', 'class_routines'] as $t) {
    $before[$t] = DB::table($t)->count();
}
$sumBefore = DB::table('exams')->sum('achieve_marks');

DB::beginTransaction();
try {
    $ca = ExamType::where('is_final', 0)->where('status', 1)->first();
    $final = ExamType::where('is_final', 1)->where('status', 1)->first();
    $progress = app(MarksProgress::class);
    $sessionId = 2;

    // a lecturer with no office role and at least two courses of their own
    $all = $progress->courses($sessionId, 1, $ca);
    $alone = $all->groupBy('key')->filter(fn ($r) => $r->count() === 1)->flatten(1);
    $mine = $alone->where('teacher_id', '>', 0)->groupBy('teacher_id')->first(function ($rows, $id) {
        $u = User::find($id);

        return $rows->count() >= 2 && $u && !$u->can(MarksDeadlines::PERMISSION) && $u->can('exam-marking') && $u->can('exam-import')
            && DB::table('staff_assignments')->where('user_id', $id)->doesntExist();
    });
    $lecturer = User::find($mine->first()['teacher_id']);
    // route() adds the folder the testbed is served from; the kernel is asked without it
    $path = fn (array $c) => ['url' => preg_replace('~^.*?(?=/admin/)~', '', $c['url'])] + $c;
    [$one, $two] = [$path($mine[0]), $path($mine[1])];
    $office = User::role('Academic Affairs')->where('status', 1)->first() ?? User::role('Super Admin')->first();
    step('setup', 'a lecturer with two courses and someone of the office', $lecturer && $office->can(MarksDeadlines::PERMISSION), $one['codes'] . ', ' . $two['codes']);

    DB::table('sessions')->update(['current' => 0]);
    DB::table('sessions')->where('id', $sessionId)->update(['current' => 1]);
    DB::table('course_registration_deadlines')->where('session_id', $sessionId)->delete();

    $examsOf = fn (array $course, ExamType $type) => Exam::where('subject_id', $course['subject_id'])->where('exam_type_id', $type->id)
        ->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $sessionId)->whereIn('status', [1, 2])
            ->whereHas('semester', fn ($s) => $s->where('semester_type', 1)->where('is_resit', 0)))->orderBy('id')->get();
    foreach ([$one, $two] as $c) {
        Exam::whereIn('id', $examsOf($c, $ca)->pluck('id'))->update(['achieve_marks' => null, 'marks_locked' => 0, 'note' => null]);
        foreach ($examsOf($c, $ca) as $e) {
            App\Services\ExamMarksSyncService::sync($e->student_enroll_id, $e->subject_id);
        }
    }
    $rows = $examsOf($one, $ca);
    $n = $rows->count();
    $form = fn (array $course, array $marks, array $more = []) => ['subject' => $course['subject_id'], 'type' => $ca->id, 'session' => $sessionId, 'marks' => $marks] + $more;
    $course = fn (array $c) => app(MarksProgress::class)->courses($sessionId, 1, $ca)->first(fn ($r) => $r['key'] === $c['key']);
    $total = fn ($exam) => (float) SubjectMarking::where('student_enroll_id', $exam->student_enroll_id)->where('subject_id', $exam->subject_id)->value('total_marks');

    // ---- A. drafts ------------------------------------------------------
    $as($lecturer);
    $sheet = $send('GET', $one['url']);
    step('A', 'the sheet opens with both buttons', $sheet->getStatusCode() === 200 && str_contains($page($sheet), 'Save draft') && str_contains($page($sheet), 'Submit marks'));

    $totalWas = $total($rows[0]);
    $r = $send('POST', '/admin/exam/exam-marking/draft', $form($one, [$rows[0]->id => '21.5', $rows[1]->id => '12'], [
        'notes' => [$rows[0]->id => 'late script'],
        'absences' => [$rows[0]->student_enroll_id => 2], 'start_date' => '2026-01-05', 'end_date' => '2026-01-30', 'total_classes' => 8,
    ]), true);
    step('A', 'two marks are kept as a draft', $r->getStatusCode() === 200 && ($body($r)['saved'] ?? 0) === 2, $body($r)['message'] ?? $r->getStatusCode());
    step('A', 'a draft is not a mark', Exam::find($rows[0]->id)->achieve_marks === null && !Exam::find($rows[0]->id)->marks_locked);
    step('A', 'and changes no result or attendance', $total($rows[0]) === $totalWas
        && StudentAttendance::where('student_enroll_id', $rows[0]->student_enroll_id)->where('subject_id', $one['subject_id'])->whereBetween('date', ['2026-01-05', '2026-01-30'])->count()
            === DB::table('student_attendances')->where('student_enroll_id', $rows[0]->student_enroll_id)->where('subject_id', $one['subject_id'])->whereBetween('date', ['2026-01-05', '2026-01-30'])->count());

    $html = $page($send('GET', $one['url']));
    step('A', 'the sheet opens again where it stopped', preg_match('/name="marks\[' . $rows[0]->id . '\]"\s+value="21\.5"/', $html) && str_contains($html, 'value="late script"'));
    step('A', 'with the attendance (2 absences of 8 = 6 classes attended) and its dates', preg_match('/name="presents\[' . $rows[0]->student_enroll_id . '\]"[^>]*value="6"/s', $html) && str_contains($html, 'value="2026-01-05"') && str_contains($html, 'value="8"'));
    step('A', 'and says what is a draft', str_contains($html, 'Draft for 2 students') && str_contains($html, $lecturer->name));

    $r = $send('POST', '/admin/exam/exam-marking/draft', $form($one, [$rows[0]->id => '99', $rows[1]->id => '13']), true);
    step('A', 'a mark over the maximum is not kept, the rest is', count($body($r)['refused'] ?? []) === 1
        && (float) ExamMarkDraft::where('exam_id', $rows[1]->id)->value('mark') === 13.0 && (float) ExamMarkDraft::where('exam_id', $rows[0]->id)->value('mark') === 21.5);
    $send('POST', '/admin/exam/exam-marking/draft', $form($one, [$rows[1]->id => '']), true);
    step('A', 'emptying a box removes its draft', !ExamMarkDraft::where('exam_id', $rows[1]->id)->exists());
    $p = $course($one);
    step('A', 'a draft is not counted as submitted', $p['in'] === 0 && $p['draft'] === 1 && $p['state'] === 'draft', json_encode([$p['in'], $p['draft'], $p['total']]));

    // ---- B. submitting --------------------------------------------------
    $marks = $rows->pluck('id')->mapWithKeys(fn ($id, $i) => [$id => $i === 0 ? '' : 10 + $i % 10])->all();
    $r = $send('POST', '/admin/exam/exam-marking', $form($one, $marks));
    step('B', 'submitted marks are saved and locked', $r->getStatusCode() === 302 && Exam::whereIn('id', $rows->pluck('id'))->where('marks_locked', 1)->whereNotNull('achieve_marks')->count() === $n - 1);
    $blank = Exam::find($rows[0]->id);
    step('B', 'the student left blank stays open', $blank->achieve_marks === null && !$blank->marks_locked);
    step('B', 'no draft is left', !ExamMarkDraft::whereIn('exam_id', $rows->pluck('id'))->exists());
    step('B', 'the result moved with the submitted mark', $total($rows[1]) > 0);
    $p = $course($one);
    step('B', 'the course is only partly in', $p['state'] === 'part' && $p['left'] >= 1, $p['in'] . ' of ' . $p['total']);
    step('B', 'the page says who is still open', ($session->get('marks_saved')['open'] ?? null) === 1 && $session->get('marks_saved')['count'] === $n - 1);
    $send('POST', '/admin/exam/exam-marking', $form($one, [$rows[0]->id => '15']));
    $p = $course($one);
    $outside = $p['total'] - $n; // a registered student with no exam row yet
    step('B', 'and fully in once the last one has a mark', $p['left'] === $outside && Exam::find($rows[0]->id)->marks_locked, $p['in'] . ' of ' . $p['total']);
    $send('POST', '/admin/exam/exam-marking/draft', $form($one, [$rows[0]->id => '3']), true);
    step('B', 'a submitted mark takes no draft', !ExamMarkDraft::where('exam_id', $rows[0]->id)->exists());

    // ---- C. setting the date --------------------------------------------
    $set = fn (array $more) => ['session_id' => $sessionId, 'semester_type' => 1, 'exam_type_id' => $ca->id] + $more;
    step('C', 'a lecturer cannot open the deadlines', $send('GET', '/admin/exam/marks-deadline')->getStatusCode() === 403);
    $r = $send('POST', '/admin/exam/marks-deadline', $set(['closes_at' => now()->addMonth()->format('Y-m-d H:i')]));
    step('C', 'nor set one', $r->getStatusCode() === 403 && !MarksDeadline::where('session_id', $sessionId)->exists());

    $as($office);
    CourseRegistrationDeadline::create(['session_id' => $sessionId, 'semester_type' => 1, 'closes_at' => now()->addDays(20), 'set_by' => $office->id]);
    $send('POST', '/admin/exam/marks-deadline', $set(['closes_at' => now()->addDays(5)->format('Y-m-d H:i'), 'note' => 'See the Dean for extra time.']));
    $deadline = MarksDeadline::where('session_id', $sessionId)->first();
    step('C', 'the office sets it', $deadline && $deadline->urgency() === 'soon' && (int) $deadline->set_by === (int) $office->id, optional($deadline)->title() ?? '');
    $screen = $send('GET', '/admin/exam/marks-deadline');
    step('C', 'the screen opens on it', $screen->getStatusCode() === 200 && str_contains($page($screen), $lecturer->name) && str_contains($page($screen), $two['codes']) && str_contains($page($screen), 'Remind everyone not finished'));
    $sessions = $send('GET', '/admin/academic/session');
    step('C', 'and it shows on the Academic Session screen', $sessions->getStatusCode() === 200 && str_contains($page($sessions), $deadline->closesAtLabel()) && str_contains($page($sessions), 'Marks deadlines'));
    $send('POST', '/admin/exam/marks-deadline', $set(['closes_at' => '']));
    step('C', 'an empty date changes nothing', MarksDeadline::find($deadline->id)->closes_at->equalTo($deadline->closes_at));

    $as($lecturer);
    $html = $page($send('GET', $two['url']));
    step('C', 'the lecturer sees the date on the sheet', str_contains($html, 'marks are due by') && str_contains($html, 'See the Dean for extra time.'));
    $bubble = collect((new StaffActivity())->items(User::find($lecturer->id)))->first(fn ($i) => str_starts_with($i['key'], 'marks_due_'));
    $owing = $progress->courses($sessionId, 1, $ca, $lecturer->id)->where('state', '!=', 'done')->count();
    step('C', 'and in the bubble, with how many are left', $bubble && $bubble['n'] === $owing && $bubble['group'] === 'now', $bubble['title'] ?? 'none');

    // ---- D. after the date ----------------------------------------------
    $close = fn () => MarksDeadline::where('id', $deadline->id)->update(['closes_at' => now()->subHour()]);
    $rows2 = $examsOf($two, $ca);
    $r = $send('POST', '/admin/exam/exam-marking/draft', $form($two, [$rows2[0]->id => '14']), true);
    step('D', 'before it, the same draft is taken', $r->getStatusCode() === 200 && ExamMarkDraft::where('exam_id', $rows2[0]->id)->exists());
    $close();
    $send('POST', '/admin/exam/exam-marking', $form($two, [$rows2[0]->id => '14', $rows2[1]->id => '15']));
    step('D', 'after it, submitting is refused', Exam::whereIn('id', $rows2->pluck('id'))->whereNotNull('achieve_marks')->doesntExist());
    step('D', 'the draft from before is kept', (float) ExamMarkDraft::where('exam_id', $rows2[0]->id)->value('mark') === 14.0);
    $r = $send('POST', '/admin/exam/exam-marking/draft', $form($two, [$rows2[1]->id => '15']), true);
    step('D', 'a new draft is refused, with the reason', $r->getStatusCode() === 422 && str_contains($body($r)['message'] ?? '', 'closed on') && !ExamMarkDraft::where('exam_id', $rows2[1]->id)->exists(), $body($r)['message'] ?? '');

    $att = fn () => DB::table('student_attendances')->where('subject_id', $two['subject_id'])->whereIn('student_enroll_id', $rows2->pluck('student_enroll_id'))->count();
    $had = $att();
    $migrate = ['absences' => [$rows2[0]->student_enroll_id => 1], 'start_date' => '2026-01-05', 'end_date' => '2026-01-30', 'total_classes' => 3];
    $send('POST', '/admin/exam/exam-marking', $form($two, [], $migrate));
    $send('POST', '/admin/exam/exam-marking/attendance-migration', ['subject' => $two['subject_id'], 'exam_type' => $ca->id, 'session' => $sessionId] + $migrate);
    step('D', 'absences typed on the CA sheet close with it', $att() === $had);

    $html = $page($send('GET', $two['url']));
    step('D', 'the sheet can be read, not changed', str_contains($html, 'You can read this sheet but not change it') && !str_contains($html, 'id="btnSaveDraft"') && !str_contains($html, 'id="btnShowConfirmModal"')
        && preg_match('/name="marks\[' . $rows2[1]->id . '\]"[^>]*disabled/s', $html));

    $xlsx = function (array $data) {
        $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getActiveSheet()->fromArray(array_merge([['student_id', 'attendance', 'achieve_marks', 'note']], $data));
        $path = tempnam(sys_get_temp_dir(), 'marks') . '.xlsx';
        (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        return new UploadedFile($path, 'marks.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    };
    $matricule = $rows2[2]->studentEnroll->student->student_id;
    $import = fn () => $send('POST', '/admin/exam/exam-attendance-import-store', ['session' => $sessionId, 'subject' => $two['subject_id'], 'type' => $ca->id, 'date' => '2026-01-30'], false,
        ['import' => $xlsx([[$matricule, 'P', 18, 'x']])]);
    $import();
    step('D', 'the spreadsheet import is refused too', Exam::find($rows2[2]->id)->achieve_marks === null);
    MarksDeadline::where('id', $deadline->id)->update(['closes_at' => now()->addHour()]);
    $import();
    step('D', 'though it works before the date', (float) Exam::find($rows2[2]->id)->achieve_marks === 18.0);
    $close();

    // not concerned: the final exam, a resit
    $rules = fn () => new MarksDeadlines();
    $finals = $examsOf($two, $final);
    step('D', 'the Final Exam is not closed by the CA date', $finals->isNotEmpty() && $rules()->closedExams($finals->pluck('id'), $lecturer) === []);
    $resit = DB::table('exams as x')->join('student_enrolls as e', 'e.id', '=', 'x.student_enroll_id')->join('semesters as m', 'm.id', '=', 'e.semester_id')
        ->where('e.session_id', $sessionId)->where('m.is_resit', 1)->where('m.semester_type', 1)->where('x.exam_type_id', $ca->id)->pluck('x.id');
    step('D', 'nor are resits', $resit->isNotEmpty() && $rules()->closedExams($resit, $lecturer) === [], $resit->count() . ' resit rows');

    $as($office);
    $sheet = $send('GET', $two['url']);
    $html = $page($sheet);
    step('D', 'the office opens the sheet of a course it does not teach', $sheet->getStatusCode() === 200, $office->getRoleNames()->implode(', '));
    step('D', 'and reads that it is closed for lecturers only', str_contains($html, 'closed for lecturers on') && str_contains($html, 'id="btnShowConfirmModal"'));
    $send('POST', '/admin/exam/exam-marking', $form($two, [$rows2[3]->id => '11']));
    step('D', 'the office can still enter a mark', (float) Exam::find($rows2[3]->id)->achieve_marks === 11.0);

    // ---- E. extra time --------------------------------------------------
    $ext = "/admin/exam/marks-deadline/{$deadline->id}/extension";
    $send('POST', $ext, ['user_id' => $lecturer->id, 'subject_id' => $two['subject_id'], 'closes_at' => now()->subDay()->format('Y-m-d H:i'), 'reason' => 'ill']);
    step('E', 'extra time in the past is refused', !MarksDeadlineExtension::exists());
    $send('POST', $ext, ['user_id' => $lecturer->id, 'subject_id' => $two['subject_id'], 'closes_at' => now()->addDays(2)->format('Y-m-d H:i'), 'reason' => '']);
    step('E', 'so is one with no reason', !MarksDeadlineExtension::exists());
    $send('POST', $ext, ['user_id' => $lecturer->id, 'subject_id' => $two['subject_id'], 'closes_at' => now()->addDays(2)->format('Y-m-d H:i'), 'reason' => 'ill']);
    step('E', 'the office gives two days for one course', MarksDeadlineExtension::where('user_id', $lecturer->id)->count() === 1);

    $as($lecturer);
    $html = $page($send('GET', $two['url']));
    step('E', 'the lecturer sees their own date and their draft', str_contains($html, 'your own extended date') && str_contains($html, 'Draft for'));
    $send('POST', '/admin/exam/exam-marking', $form($two, [$rows2[0]->id => '14']));
    step('E', 'and can submit that course', (float) Exam::find($rows2[0]->id)->achieve_marks === 14.0);
    Exam::where('id', $rows[0]->id)->update(['marks_locked' => 0]);
    $send('POST', '/admin/exam/exam-marking', $form($one, [$rows[0]->id => '20']));
    step('E', 'but not their other course', (float) Exam::find($rows[0]->id)->achieve_marks === 15.0);
    $other = User::find($all->where('teacher_id', '>', 0)->first(fn ($c) => $c['teacher_id'] !== $lecturer->id && !User::find($c['teacher_id'])->can(MarksDeadlines::PERMISSION))['teacher_id']);
    step('E', 'nobody else gets the extra time', count($rules()->closedExams([$rows2[1]->id], $other)) === 1);

    $as($office);
    $send('POST', $ext, ['user_id' => $lecturer->id, 'closes_at' => now()->addDays(3)->format('Y-m-d H:i'), 'reason' => 'all']);
    step('E', 'extra time for all their courses', $rules()->closedExams([$rows[0]->id, $rows2[1]->id], $lecturer) === []);
    $html = $page($send('GET', '/admin/exam/marks-deadline'));
    step('E', 'is listed with its reason', str_contains($html, 'extra time until') && str_contains($html, 'ill'));
    foreach (MarksDeadlineExtension::pluck('id') as $id) {
        $send('DELETE', '/admin/exam/marks-deadline/extension/' . $id);
    }
    step('E', 'and can be taken back', count($rules()->closedExams([$rows[0]->id, $rows2[1]->id], $lecturer)) === 2);

    // ---- F. who has submitted, reminders --------------------------------
    $threads = DB::table('mailbox_threads')->count();
    $finished = $progress->courses($sessionId, 1, $ca)->groupBy('teacher_id')->first(fn ($r, $id) => $id > 0 && $r->every(fn ($c) => $c['state'] === 'done'));
    $send('POST', "/admin/exam/marks-deadline/{$deadline->id}/remind", ['users' => [$lecturer->id, $finished->first()['teacher_id']], 'message' => 'Please submit.']);
    $thread = DB::table('mailbox_threads')->orderByDesc('id')->first();
    $text = DB::table('mailbox_messages')->where('thread_id', $thread->id)->value('body');
    step('F', 'only the lecturer who owes marks is reminded', DB::table('mailbox_threads')->count() === $threads + 1
        && DB::table('mailbox_participants')->where('thread_id', $thread->id)->where('member_id', $lecturer->id)->exists(), $thread->subject);
    step('F', 'with their unfinished course listed', str_contains($text, 'Please submit.') && str_contains($text, $two['codes']) && !str_contains($text, $one['codes'] . ' '));
    step('F', 'and the screen remembers it', str_contains($page($send('GET', '/admin/exam/marks-deadline')), 'reminded '));

    $shared = $all->groupBy('key')->filter(fn ($r) => $r->count() > 1);
    $sums = $shared->map(fn ($r) => [$r->sum('total'), $r->max('total')]);
    step('F', 'lecturers who share a course each owe their own classes', $shared->isNotEmpty() && $sums->contains(fn ($s) => $s[0] > $s[1]), $shared->map(fn ($r) => $r->first()['codes'] . ' ' . $r->pluck('total')->implode('+'))->implode('; '));

    $items = collect((new StaffActivity())->items(User::find($office->id)));
    step('F', 'the office sees how many courses are in', $items->contains(fn ($i) => str_starts_with($i['key'], 'marks_deadline_')), $items->first(fn ($i) => str_starts_with($i['key'], 'marks_deadline_'))['title'] ?? 'none');
    $items = collect((new StaffActivity())->items(User::find($lecturer->id)));
    step('F', 'the lecturer is told it closed', $items->contains(fn ($i) => str_starts_with($i['key'], 'marks_closed_')), $items->first(fn ($i) => str_starts_with($i['key'], 'marks_closed_'))['title'] ?? 'none');

    // ---- G. a course with no lecturer ------------------------------------
    $gone = DB::table('class_routines')->where('session_id', $sessionId)->whereIn('subject_id', $two['subject_ids']);
    $slot = (clone $gone)->first();
    $gone->delete();
    MarksDeadline::where('id', $deadline->id)->update(['closes_at' => now()->addDays(20)]);
    $row = $course($two);
    step('G', 'with its classes taken off the timetable it has no lecturer', $row['teacher_id'] === 0 && $row['classes'] !== [] && array_sum(array_column($row['classes'], 'students')) === $row['total']);
    $html = $page($send('GET', '/admin/exam/marks-deadline'));
    step('G', 'the screen says so above the lecturers', str_contains($html, '1 course has no lecturer') && strpos($html, 'id="no-lecturer"') < strpos($html, 'class="mdl-who" data-left=') && str_contains($html, '1 with no lecturer'));
    $items = collect((new StaffActivity())->items(User::find($office->id)));
    step('G', 'and the bubble, though the date is weeks away', $items->contains(fn ($i) => $i['key'] === 'marks_no_lecturer'));
    $saved = DB::table('marks_deadlines')->where('session_id', $sessionId)->get();
    DB::table('marks_deadlines')->where('session_id', $sessionId)->delete();
    $items = collect((new StaffActivity())->items(User::find($office->id)));
    $line = $items->first(fn ($i) => $i['key'] === 'marks_no_lecturer_' . $deadline->semester_type);
    step('G', 'and with no date set at all', $line && str_contains($line['url'], 'semester_type=' . $deadline->semester_type) && str_ends_with($line['url'], '#no-lecturer'), ($line['title'] ?? 'none') . ' · ' . ($line['sub'] ?? ''));
    step('G', 'with the same count as the screen', $line && (int) $line['title'] === $progress->summary($progress->courses($sessionId, (int) $deadline->semester_type, $deadline->examType))['unassigned']);
    $lecturerItems = collect((new StaffActivity())->items(User::find($lecturer->id)));
    step('G', 'a lecturer is not told', !$lecturerItems->contains(fn ($i) => str_starts_with($i['key'], 'marks_no_lecturer')));
    foreach ($saved as $d) { DB::table('marks_deadlines')->insert((array) $d); }
    preg_match('~href="[^"]*?(/admin/routine/class-routine-joint\?[^"]+)"~', $html, $link);
    $session->forget('_old_input');
    $res = $send('GET', $link[1] ?? '/none');
    $html = $page($res);
    $class = $row['classes'][0];
    step('G', 'its link opens the timetable form with the course and classes filled in', $res->getStatusCode() === 200
        && preg_match('~value="' . $row['subject_id'] . '" selected~', $html) && preg_match('~value="' . $class['semester_id'] . '" selected~', $html)
        && str_contains($html, '"selectedSemester":"' . $class['semester_id'] . '"') && !str_contains($html, '"selectedYear":""')
        && str_contains($html, 'var oldPrograms = ' . json_encode(array_map('strval', $class['programs']))));
    foreach ($row['classes'] as $class) {
        $send('POST', '/admin/routine/class-routine-joint', ['subject' => $row['subject_id'], 'session' => $sessionId, 'semester' => $class['semester_id'], 'section' => $class['section_id'],
            'programs' => $class['programs'], 'teacher' => $lecturer->id, 'room' => $slot->room_id, 'day' => 2, 'start_time' => '05:00', 'end_time' => '06:00']);
    }
    step('G', 'once a lecturer is added the course is theirs', $course($two)['teacher_id'] === (int) $lecturer->id && !str_contains($page($send('GET', '/admin/exam/marks-deadline')), 'id="no-lecturer"'));
    $as($lecturer);
    step('G', 'and they can open its sheet', $send('GET', $path($course($two))['url'])->getStatusCode() === 200);
    $as($office);

    // ---- H. a lecturer without a class hour ------------------------------
    $R = App\Models\ClassRoutine::class;
    // a course several programmes take, under different codes where there is such a group
    $many = $progress->courses($sessionId, 1, $ca)->filter(fn ($c) => $c['teacher_id'] !== (int) $lecturer->id && $c['configured'])
        ->sortByDesc(fn ($c) => count($c['subject_ids']) * 1000 + $c['total'])->first();
    $R::where('session_id', $sessionId)->whereIn('subject_id', $many['subject_ids'])->delete();
    $row = $course($many);
    $seats = collect($row['classes'])->flatMap(fn ($c) => $c['seats']);
    step('H', 'a course of several classes, none with a lecturer', $row['teacher_id'] === 0 && $seats->count() > 1, $row['codes'] . ', ' . $seats->count() . ' classes');
    $as($lecturer);
    step('H', 'its sheet is closed to the lecturer', $send('GET', '/admin/exam/exam-marking?' . http_build_query(['faculty' => 1, 'program' => $seats[0]['program_id'], 'session' => $sessionId, 'semester' => 0, 'section' => 0, 'subject' => $seats[0]['subject_ids'][0], 'type' => $ca->id]))->getStatusCode() === 404);
    step('H', 'and a lecturer cannot assign anybody', $send('POST', '/admin/exam/marks-deadline/lecturer', [])->getStatusCode() === 403);

    $as($office);
    $assign = fn (array $c, array $who, array $more = []) => $send('POST', '/admin/exam/marks-deadline/lecturer', $more + ['session_id' => $sessionId, 'semester_type' => 1, 'exam_type_id' => $ca->id, 'subject_id' => $c['subject_id'], 'lecturers' => $who]);
    $free = fn () => $R::withAssigned()->whereNull('day');
    $timetable = $R::count();

    // only a course marked as taught without a class hour can be given a lecturer here
    App\Models\Subject::whereIn('id', $many['subject_ids'])->update(['no_class_hour' => 0]);
    $html = $page($send('GET', '/admin/exam/marks-deadline'));
    $box = substr($html, (int) strpos($html, 'id="no-lecturer"'), 20000);
    step('H', 'a course taught in class hours is sent to the timetable, with no Assign button', str_contains($box, $row['codes']) && !str_contains($box, 'data-assign="' . $row['key'] . '"') && str_contains($box, 'Add to timetable'));
    $assign($row, $seats->mapWithKeys(fn ($x) => [$x['key'] => $lecturer->id])->all());
    step('H', 'and assigning it anyway is refused', $free()->count() === 0 && $course($many)['teacher_id'] === 0);
    $subject = App\Models\Subject::find($row['subject_id']);
    step('H', 'the course form offers the mark', str_contains($page($send('GET', '/admin/academic/subject/' . $subject->id . '/edit')), 'name="no_class_hour"'));
    $send('PUT', '/admin/academic/subject/' . $subject->id, ['title' => $subject->title, 'code' => $subject->code, 'credit_hour' => $subject->credit_hour, 'subject_type' => $subject->subject_type,
        'class_type' => $subject->class_type, 'total_marks' => $subject->total_marks, 'passing_marks' => $subject->passing_marks, 'description' => $subject->description, 'status' => $subject->status,
        'programs' => $subject->programs()->pluck('programs.id')->all(), 'no_class_hour' => 1]);
    step('H', 'marked on the course, it can be', $subject->fresh()->no_class_hour === true && $course($many)['no_hour'] === true
        && str_contains($page($send('GET', '/admin/exam/marks-deadline')), 'data-assign="' . $row['key'] . '"'));
    $assign($row, [$seats[0]['key'] => $lecturer->id]);
    step('H', 'a class left without a lecturer is refused', $free()->count() === 0);
    $student = User::whereDoesntHave('roles', fn ($q) => $q->where('slug', 'teacher'))->where('status', 1)->first();
    $assign($row, $seats->mapWithKeys(fn ($x) => [$x['key'] => $student->id])->all());
    step('H', 'so is somebody who is not a lecturer', $free()->count() === 0, $student->getRoleNames()->implode(', '));
    $assign($row, $seats->mapWithKeys(fn ($x) => [$x['key'] => $lecturer->id])->all());
    $own = $free()->get()->every(fn ($r) => DB::table('student_enroll_subject as a')->join('student_enrolls as e', 'e.id', '=', 'a.student_enroll_id')->where('e.session_id', $sessionId)
        ->where('e.program_id', $r->program_id)->where('e.semester_id', $r->semester_id)->where('a.subject_id', $r->subject_id)->exists());
    $now = $course($many);
    step('H', 'the office assigns one lecturer to them all, each programme under its own code', $now['teacher_id'] === (int) $lecturer->id && $now['assigned'] && $now['total'] === $row['total'] && $own, $free()->count() . ' entries');

    $html = $page($send('GET', '/admin/exam/marks-deadline'));
    step('H', 'it leaves the list and can be changed', !str_contains($html, 'id="no-lecturer"') && str_contains($html, 'No class hour') && str_contains($html, 'Change lecturer'));
    step('H', 'the timetable does not show it', $R::count() === $timetable && $lecturer->classes()->whereNull('day')->count() === 0
        && App\Models\Program::find($seats[0]['program_id'])->classes()->whereNull('day')->count() === 0);

    $as($lecturer);
    $sheet = $send('GET', $path($now)['url']);
    $html = $page($sheet);
    step('H', 'the lecturer opens the sheet', $sheet->getStatusCode() === 200 && str_contains($html, 'id="btnSaveDraft"'));
    $exam = Exam::whereIn('subject_id', $now['subject_ids'])->where('exam_type_id', $ca->id)->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $sessionId)->whereIn('status', [1, 2])->whereHas('semester', fn ($m) => $m->where('semester_type', 1)->where('is_resit', 0)))->first();
    Exam::where('id', $exam->id)->update(['achieve_marks' => null, 'marks_locked' => 0]);
    $send('POST', '/admin/exam/exam-marking', ['subject' => $exam->subject_id, 'type' => $ca->id, 'session' => $sessionId, 'marks' => [$exam->id => '13']]);
    step('H', 'and submits a mark', (float) Exam::find($exam->id)->achieve_marks === 13.0);
    $mineNow = App\Services\Academic\AssignedCourses::forUser($lecturer->id)->flatMap(fn ($p) => $p['subjects'])->pluck('subject_id');
    step('H', 'it is among their courses on the marks page', $mineNow->contains($now['subject_id']));
    step('H', 'and their class groups in the mailbox', (new App\Services\Mailbox\Directory())->coursesTaughtBy($lecturer->id)->pluck('id')->contains($now['subject_id']));
    $seat = ['faculty' => DB::table('programs')->where('id', $seats[0]['program_id'])->value('faculty_id'), 'program' => $seats[0]['program_id'], 'session' => $sessionId,
        'semester' => $row['classes'][0]['semester_id'], 'section' => $row['classes'][0]['section_id'], 'subject' => $seats[0]['subject_ids'][0]];
    $codes = collect(['/admin/dashboard', '/admin/routine/class-routine-teacher', '/admin/exam/exam-marking',
        '/admin/student-attendance?' . http_build_query($seat + ['date' => '2026-01-12']), '/admin/course-class-list?' . http_build_query(['session' => $sessionId, 'subject' => $seat['subject']]),
        '/admin/exam/exam-attendance?' . http_build_query($seat + ['type' => $final->id, 'date' => '2026-01-12'])])->mapWithKeys(fn ($u) => [strtok($u, '?') => $send('GET', $u)->getStatusCode()]);
    step('H', 'so are its attendance, class list and exam attendance; the other pages still open', $codes->every(fn ($c) => $c === 200), $codes->map(fn ($c, $u) => basename($u) . ' ' . $c)->implode(', '));

    $as($office);
    $two_ = $progress->courses($sessionId, 1, $ca)->where('teacher_id', '>', 0)->pluck('teacher_id')->unique()->map(fn ($id) => User::find($id))
        ->first(fn ($u) => $u && $u->id !== $lecturer->id && $u->status == 1 && $u->roles->contains('slug', 'teacher'));
    $assign($now, $seats->values()->mapWithKeys(fn ($x, $i) => [$x['key'] => $i === 0 ? $two_->id : $lecturer->id])->all());
    $shared = $progress->courses($sessionId, 1, $ca)->where('key', $many['key']);
    step('H', 'changed to two lecturers, each owes their own classes', $shared->count() === 2 && $shared->sum('total') === $row['total'], $shared->pluck('total')->implode(' + '));
    $first = $now['classes'][0];
    $send('POST', '/admin/routine/class-routine-joint', ['subject' => $now['subject_id'], 'session' => $sessionId, 'semester' => $first['semester_id'], 'section' => $first['section_id'],
        'programs' => $first['programs'], 'teacher' => $two_->id, 'room' => $slot->room_id, 'day' => 2, 'start_time' => '06:00', 'end_time' => '07:00']);
    step('H', 'put on the timetable, the timetable takes over', $free()->count() === 0 && $course($many)['teacher_id'] === (int) $two_->id && !$course($many)['assigned']);
    $assign($now, $seats->mapWithKeys(fn ($x) => [$x['key'] => $lecturer->id])->all());
    step('H', 'and the office is sent there to change it', $free()->count() === 0);
    $R::where('session_id', $sessionId)->whereIn('subject_id', $many['subject_ids'])->delete();
    $assign($now, $seats->mapWithKeys(fn ($x) => [$x['key'] => $lecturer->id])->all());
    $had = $free()->count();
    $assign($now, [], ['remove' => 1]);
    step('H', 'a lecturer can be taken away again, marks stay', $had > 0 && $free()->count() === 0 && $course($many)['teacher_id'] === 0 && (float) Exam::find($exam->id)->achieve_marks === 13.0);

    // an internship as the school has it: one course, a code for each programme
    $pair = $progress->courses($sessionId, 1, $ca)->where('teacher_id', '>', 0)->where('configured', true)->filter(fn ($c) => count($c['subject_ids']) === 1)
        ->unique('key')->values();
    $programsOf = fn ($c) => DB::table('program_subject')->where('subject_id', $c['subject_id'])->pluck('program_id');
    [$a1, $a2] = $pair->crossJoin($pair)->first(fn ($x) => $x[0]['key'] < $x[1]['key'] && $programsOf($x[0])->intersect($programsOf($x[1]))->isEmpty());
    $group = App\Models\CourseGroup::create(['title' => 'Internship test']);
    App\Services\Academic\CourseGroups::setMembers($group, [$a1['subject_id'], $a2['subject_id']]);
    $R::where('session_id', $sessionId)->whereIn('subject_id', [$a1['subject_id'], $a2['subject_id']])->delete();
    App\Models\Subject::where('id', $a1['subject_id'])->update(['no_class_hour' => 1]); // one code marked is enough for the course
    $joint = $course(['key' => 'g' . $group->id]);
    $assign($joint, collect($joint['classes'])->flatMap(fn ($c) => $c['seats'])->mapWithKeys(fn ($x) => [$x['key'] => $lecturer->id])->all());
    $done = $course(['key' => 'g' . $group->id]);
    $as($lecturer);
    $html = $page($send('GET', $path($done)['url']));
    step('H', 'a course with a code for each programme is assigned once, under both codes, on one sheet', $free()->distinct()->pluck('subject_id')->sort()->values()->all() === collect([$a1['subject_id'], $a2['subject_id']])->sort()->values()->all()
        && $done['teacher_id'] === (int) $lecturer->id && $done['total'] === $joint['total'] && substr_count($html, 'name="marks[') >= $done['total'], $done['codes'] . ', ' . $done['total'] . ' students');
    $as($office);

    $send('POST', '/admin/exam/marks-deadline', $set(['remove' => 1]));
    step('F', 'removing the date opens the marks again', !MarksDeadline::where('session_id', $sessionId)->exists() && $rules()->closedExams($rows2->pluck('id'), $lecturer) === []);
    step('F', 'the office screen works with no date set', $send('GET', '/admin/exam/marks-deadline')->getStatusCode() === 200);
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
