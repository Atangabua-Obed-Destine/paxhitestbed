<?php
/**
 * What a class leaves behind: the hours the lecturer is paid for, and what
 * the students see while it runs and after it.
 *
 *   - a class that ran for part of its time is paid at half its hours;
 *   - a joint class is paid once, also when the office marks every programme;
 *   - answers, alerts and the clock-in reach the student's open page;
 *   - a joint class shares questions and alerts as it shares the chat;
 *   - after class the topic, the summary and the assignment can be read.
 *
 * Through the real routes, inside one transaction that is rolled back.
 *
 *   php scripts/class_hub_students_and_hours_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceSetting;
use App\Models\ClassRoutine;
use App\Models\ClassSession;
use App\Models\ClassSessionAlert;
use App\Models\ClassSessionQuestion;
use App\Models\StaffHourlyAttendance;
use App\Models\StudentClassAttendance;
use App\Models\StudentEnroll;
use App\Services\PayrollCalculator;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [" . (is_string($detail) ? $detail : json_encode($detail)) . "]" : '') . "\n"; }
}

$today = date('Y-m-d');
$month = Carbon::parse($today)->startOfMonth();
$year = App\Services\Academic\AssignedCourses::currentSession();
$count = fn () => [DB::table('class_sessions')->count(), DB::table('staff_hourly_attendances')->count(), DB::table('class_session_questions')->count()];
$before = $count();

$ask = function (string $method, string $path, array $data, $user, string $guard = 'web', $enrol = null) use ($kernel) {
    app('session.store')->start();
    foreach (['web', 'student'] as $g) { Auth::guard($g)->logout(); }
    Auth::shouldUse($guard);
    Auth::guard($guard)->login($user);
    if ($enrol) { session(['selected_enrollment_id' => $enrol->id]); }
    if ($method !== 'GET') { $data['_token'] = csrf_token(); }
    $request = Illuminate\Http\Request::create($path, $method, $data);
    if ($method !== 'GET') { $request->headers->set('Accept', 'application/json'); }
    $request->setLaravelSession(app('session.store'));
    $response = $kernel->handle($request);
    $json = json_decode((string) $response->getContent(), true);

    return ['code' => $response->getStatusCode(), 'html' => $json === null ? (string) $response->getContent() : ''] + (array) $json;
};
$text = fn (string $html) => preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));

// A course with registered students in two programmes.
$two = DB::table('student_enroll_subject as ses')->join('student_enrolls as e', 'e.id', '=', 'ses.student_enroll_id')
    ->join('students as s', 's.id', '=', 'e.student_id')->join('subjects as c', 'c.id', '=', 'ses.subject_id')
    ->where('e.status', '1')->where('s.status', '1')->where('e.session_id', $year->id)->whereNull('c.course_group_id')
    ->groupBy('ses.subject_id', 'e.program_id', 'e.semester_id', 'e.section_id')
    ->selectRaw('ses.subject_id, e.program_id, e.semester_id, e.section_id, min(e.id) as enrol')->get()
    ->groupBy('subject_id')->first(fn ($g) => $g->unique('program_id')->count() >= 2);
$lecturer = User::where('salary_type', 2)->where('status', '1')->orderBy('id')->first();
$admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->where('status', '1')->first();
if (!$two || !$lecturer || !$admin) { echo "  FAIL  a joint course, an hourly lecturer and an administrator are needed\n"; exit(1); }
$two = $two->unique('program_id')->take(2)->values();

DB::beginTransaction();
try {
    foreach (['minimum_class_duration_percentage' => 70, 'lecturer_attendance_auto_sync' => 1, 'require_logbook_completion' => 1, 'class_hub_requires_fees' => 0] as $k => $v) {
        AttendanceSetting::where('key', $k)->update(['value' => (string) $v]);
    }
    StaffHourlyAttendance::where('user_id', $lecturer->id)->delete();
    ClassRoutine::withAssigned()->where('teacher_id', $lecturer->id)->update(['status' => 0]);
    $day = [6 => 1, 0 => 2, 1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 7][(int) date('w')];
    $routine = fn ($l, $from, $to) => ClassRoutine::create(['teacher_id' => $lecturer->id, 'subject_id' => $l->subject_id, 'program_id' => $l->program_id,
        'semester_id' => $l->semester_id, 'section_id' => $l->section_id, 'session_id' => $year->id, 'day' => $day, 'start_time' => $from, 'end_time' => $to, 'status' => 1]);
    $class = fn ($l, $from, $to, $more = []) => ClassSession::create($more + ['teacher_id' => $lecturer->id, 'subject_id' => $l->subject_id, 'program_id' => $l->program_id,
        'session_id' => $year->id, 'semester_id' => $l->semester_id, 'section_id' => $l->section_id, 'date' => $today, 'scheduled_start_time' => $from, 'scheduled_end_time' => $to,
        'is_scheduled' => true, 'is_extra_class' => false, 'status' => 'in_progress', 'actual_start_time' => "$today $from"]);
    $calc = app(PayrollCalculator::class);
    $hours = fn () => $calc->hoursWorked($lecturer->id, $month)[0];
    $lines = fn () => array_sum(array_column($calc->attendanceLines($lecturer->id, $month)[0], 'quantity'));

    echo "\n== Hours of a class ==\n";
    foreach ([['06:00:00', '08:00:00', 120, 2, 1, 'is recorded.'], ['09:00:00', '11:00:00', 90, 2, 1, 'is recorded.'],
        ['12:00:00', '14:00:00', 60, 1, 5, 'as a half'], ['15:00:00', '17:00:00', 20, 0, 2, 'not taught']] as [$from, $to, $ran, $paid, $mark, $told]) {
        $was = $hours();
        $s = $class($two[0], $from, $to);
        $s->fillLogbook(['topic_covered' => 'Topic']);
        $s->refresh()->end(Carbon::parse("$today $from")->addMinutes($ran));
        $s->refresh();
        check("a 2 hour class that ran $ran minutes is paid $paid h", abs($hours() - $was - $paid) < 0.001, $hours() - $was);
        check('  the lecturer is told so, and the register says it', str_contains($s->hourNote(), $told)
            && StaffHourlyAttendance::where('user_id', $lecturer->id)->where('start_time', $from)->value('attendance') == $mark, $s->hourNote());
    }
    check('the payroll lines say the same 5 h', abs($lines() - 5) < 0.001, $lines());
    $note = $calc->attendanceLines($lecturer->id, $month)[0][0]['note'];
    check('and name the half class', str_contains($note, '1 half class'), $note);
    $r = $ask('GET', "/admin/staff/payroll-generate/{$lecturer->id}/{$month->format('m')}/{$month->format('Y')}", [], $admin);
    check('the payroll page opens with it', $r['code'] === 200 && str_contains($r['html'], '2.5</span>'), $r['code']);

    echo "\n== A joint class ==\n";
    StaffHourlyAttendance::where('user_id', $lecturer->id)->delete();
    foreach ($two as $l) { $routine($l, '18:00:00', '20:00:00'); $s = $class($l, '18:00:00', '20:00:00'); }
    $s->fillLogbook(['topic_covered' => 'Joint']);
    $s->refresh()->end(Carbon::parse("$today 20:00:00"));
    check('from the kiosk: 2 h', abs($hours() - 2) < 0.001, $hours());
    $register = fn () => $ask('GET', '/admin/staff/attendance/staff-hourly-attendance', ['staff' => $lecturer->id, 'date' => $today], $admin);
    $r = $register();
    if ($r['code'] === 404) { $r = $ask('GET', route('admin.staff-hourly-attendance.index', [], false), ['staff' => $lecturer->id, 'date' => $today], $admin); }
    $ticked = fn ($html, $value) => preg_match_all('/<input[^>]*value="' . $value . '"[^>]*\schecked[^>]*>/s', substr($html, (int) strpos($html, '<tbody>')));
    check('the register shows both programmes present', $r['code'] === 200 && $ticked($r['html'], 1) === 2, [$r['code'], $ticked($r['html'], 1)]);
    $save = function (array $marks) use ($ask, $admin, $two, $lecturer, $today, $year) {
        $p = ['attendances' => implode(',', $marks)];
        foreach ($two as $k => $l) {
            foreach (['unique_ids' => $k, 'users' => $lecturer->id, 'date' => $today, 'subjects' => $l->subject_id, 'programs' => $l->program_id, 'sessions' => $year->id,
                'semesters' => $l->semester_id, 'sections' => $l->section_id, 'start_time' => '18:00:00', 'end_time' => '20:00:00', 'notes' => ''] as $field => $v) { $p[$field][$k] = $v; }
        }
        return $ask('POST', route('admin.staff-hourly-attendance.store', [], false), $p, $admin);
    };
    $save([1, 1]);
    check('after the office marks both programmes by hand: still 2 h', StaffHourlyAttendance::where('user_id', $lecturer->id)->count() === 2 && abs($hours() - 2) < 0.001 && abs($lines() - 2) < 0.001, $hours());
    $save([5, 5]);
    check('marked as a half class: 1 h', abs($hours() - 1) < 0.001, $hours());
    $r = $ask('GET', route('admin.staff-hourly-attendance.index', [], false), ['staff' => $lecturer->id, 'date' => $today], $admin);
    check('the register keeps the half ticked', $ticked($r['html'], 5) === 2, $ticked($r['html'], 5));
    foreach (['admin.staff-hourly-attendance.report' => [], 'admin.staff-hourly-attendance.report.details' => [$lecturer->id]] as $name => $args) {
        $r = $ask('GET', route($name, $args, false), ['month' => $month->format('m'), 'year' => $month->format('Y')], $admin);
        check("its report opens ($name), counting one half class", $r['code'] === 200 && str_contains($r['html'], '&frac12;') && str_contains($r['html'], '<td>0.5</td>') && str_contains($r['html'], '50 %'), $r['code']);
    }
    $save([2, 2]);
    check('marked absent: nothing', abs($hours()) < 0.001, $hours());
    $other = $two[0]->subject_id;
    foreach ([['07:00:00', '08:00:00'], ['08:00:00', '09:00:00']] as [$from, $to]) {
        StaffHourlyAttendance::create(['user_id' => $lecturer->id, 'subject_id' => $other, 'program_id' => $two[0]->program_id, 'session_id' => $year->id, 'semester_id' => $two[0]->semester_id,
            'section_id' => $two[0]->section_id ?? 1, 'date' => $today, 'start_time' => $from, 'end_time' => $to, 'attendance' => 1]);
    }
    check('two classes of one course on one day are two classes', abs($hours() - 2) < 0.001, $hours());

    echo "\n== The student's open page ==\n";
    [$me, $friend] = [StudentEnroll::with('student')->find($two[0]->enrol), StudentEnroll::with('student')->find($two[1]->enrol)];
    $rooms = $two->map(fn ($l) => $class($l, '00:05:00', '23:55:00', ['actual_start_time' => now()]));
    $seat = StudentClassAttendance::create(['class_session_id' => $rooms[0]->id, 'student_enroll_id' => $me->id, 'matricule' => $me->matricule, 'status' => StudentClassAttendance::STATUS_ABSENT]);
    $as = fn ($enrol, $method, $path, $data = []) => $ask($method, "/student/class-hub/$path", $data, $enrol->student, 'student', $enrol);
    $r = $as($me, 'GET', "live-room/{$rooms[0]->id}");
    preg_match('/let boardStamp = "([0-9a-f]{32})"/', $r['html'], $m);
    $stamp = $m[1] ?? '';
    check('the room opens', $r['code'] === 200 && $stamp !== '', $r['code']);
    $news = function () use ($as, $me, $rooms, &$stamp) {
        $r = $as($me, 'GET', "session/{$rooms[0]->id}/messages", ['last_id' => 0, 'board' => $stamp]);
        $stamp = $r['board']['stamp'] ?? $stamp;
        return $r;
    };
    $r = $news();
    check('with nothing new, nothing is sent', $r['code'] === 200 && !isset($r['board']), $r);
    $seat->clockIn('t', '1');
    $r = $news();
    check('once scanned in, the page is told', ($r['board']['clocked_in'] ?? false) && str_contains($r['board']['status'], "Clocked In!") && $r['present'] === 1, $r);
    $as($friend, 'POST', "session/{$rooms[1]->id}/question", ['session_id' => $rooms[1]->id, 'question' => '<img src=x onerror=1> why?', 'is_anonymous' => 1]);
    $r = $news();
    check('a question from the other programme appears, anonymous and harmless', str_contains($r['board']['questions'] ?? '', '&lt;img') && !str_contains($r['board']['questions'], '<img')
        && str_contains($r['board']['questions'], 'Anonymous') && !str_contains($r['board']['questions'], e($friend->student->last_name)), $r);
    ClassSessionQuestion::where('class_session_id', $rooms[1]->id)->first()->markAnswered('Because of this', $lecturer->id);
    $r = $news();
    check('so does the answer', str_contains($r['board']['questions'] ?? '', 'Because of this') && ($r['board']['answered'] ?? 0) === 1, $r);
    $r = $as($friend, 'POST', "session/{$rooms[1]->id}/alert", ['session_id' => $rooms[1]->id, 'title' => 'Test on Friday', 'alert_type' => 'exam', 'due_date' => $today]);
    $alert = ClassSessionAlert::where('class_session_id', $rooms[1]->id)->first();
    $r = $news();
    check('and an alert', str_contains($r['board']['alerts'] ?? '', 'Test on Friday') && !str_contains($r['board']['alerts'], 'upvoted'), $r);
    check('which can be upvoted from the other programme', $as($me, 'POST', "alert/{$alert->id}/upvote")['code'] === 200);
    check('and shows it', str_contains($news()['board']['alerts'] ?? '', 'upvoted'));
    check('then all is quiet again', !isset($news()['board']));
    $out = StudentEnroll::with('student')->where('status', '1')->where('session_id', $year->id)->whereNotIn('program_id', $two->pluck('program_id'))->whereHas('student')->first();
    if ($out) {
        check('a student of neither programme gets none of it', $as($out, 'GET', "session/{$rooms[0]->id}/messages", ['board' => 'x'])['code'] === 403 && $as($out, 'POST', "alert/{$alert->id}/upvote")['code'] === 403);
    }

    echo "\n== After class ==\n";
    $r = $as($me, 'GET', "session/{$rooms[0]->id}");
    check('without a logbook, it says so', $r['code'] === 200 && str_contains($r['html'], 'not filled in the logbook'), $r['code']);
    $rooms[0]->fresh()->fillLogbook(['topic_covered' => 'Soil types', 'content_summary' => "Sand\nClay", 'assignments_given' => 'Exercise 3', 'remarks' => 'PRIVATE REMARK']);
    $rooms[0]->fresh()->end(now());
    foreach ([[$me, $rooms[0]], [$friend, $rooms[1]]] as [$who, $room]) {
        $t = $text($as($who, 'GET', "session/{$room->id}")['html']);
        check('the topic, the summary and the assignment can be read', str_contains($t, 'Soil types') && str_contains($t, 'Sand Clay') && str_contains($t, 'Exercise 3'));
        check('with the answer and the alert; not the remarks', str_contains($t, 'Because of this') && str_contains($t, 'Test on Friday') && !str_contains($t, 'PRIVATE REMARK'));
    }
    check('its timetabled hours are shown', str_contains($t, '00:05 - 23:55'), substr($t, 0, 300));
    check('the history names the assignment', str_contains($text($as($me, 'GET', 'history')['html']), 'Assignment: Exercise 3'));
    check('the room still opens after the class', $as($me, 'GET', "live-room/{$rooms[0]->id}")['code'] === 200);
} finally {
    while (DB::transactionLevel() > 0) { DB::rollBack(); }
}
check('nothing is left behind', $count() === $before, $count());

echo "\npassed $pass, failed $fail\n";
exit($fail ? 1 : 0);
