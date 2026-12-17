<?php
/**
 * The class session kiosk, from start to finish, as a lecturer uses it.
 *
 * Everything goes through the real routes, signed in as somebody who is only a
 * Lecturer: the kiosk used to refuse lecturers their own logbook, because most
 * of its buttons asked for a permission only the office holds. The clock is
 * set by the test (09:00 today and onwards), and everything runs inside one
 * transaction that is rolled back.
 *
 *   php scripts/kiosk_workflow_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceSetting;
use App\Models\ClassRoutine;
use App\Models\ClassSession;
use App\Models\StudentAttendance;
use App\Models\StudentClassAttendance;
use App\Models\StudentEnroll;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [" . (is_string($detail) ? $detail : json_encode($detail)) . "]" : '') . "\n"; }
}

$today = date('Y-m-d');
$at = fn (string $time, ?string $day = null) => Carbon::setTestNow(Carbon::parse(($day ?? $today) . ' ' . $time));
$year = App\Services\Academic\AssignedCourses::currentSession();

$lecturer = User::where('status', '1')->whereHas('roles')->get()
    ->first(fn ($u) => $u->can('class-session-create') && !$u->can('class-session-edit') && !$u->can('class-session-delete'));
if (!$lecturer || !$year) { echo "  FAIL  a lecturer without the office's permissions, and a current year, are needed\n"; exit(1); }

$ask = function (string $method, string $path, array $data, $user, string $guard = 'web') use ($kernel) {
    app('session.store')->start();
    foreach (['web', 'student'] as $g) { Auth::guard($g)->logout(); }
    Auth::shouldUse($guard);
    Auth::guard($guard)->login($user);
    if ($method !== 'GET') { $data['_token'] = csrf_token(); }
    $request = Illuminate\Http\Request::create($path, $method, $data);
    $request->headers->set('Accept', 'application/json');
    $request->setLaravelSession(app('session.store'));
    $response = $kernel->handle($request);
    $json = json_decode((string) $response->getContent(), true);

    return ['code' => $response->getStatusCode(), 'html' => $json === null ? (string) $response->getContent() : ''] + (array) $json;
};
$kiosk = fn (string $path, array $data) => $ask('POST', "/admin/class-session/$path", $data, $lecturer);
$page = fn () => $ask('GET', '/admin/class-session/kiosk', [], $lecturer)['html'];
$mark = fn ($enrol, $subject) => StudentAttendance::where('student_enroll_id', $enrol->id)->where('subject_id', $subject)->where('date', $today)->first();

// A course this year with a class list in two programmes.
$lists = DB::table('student_enroll_subject as ses')->join('student_enrolls as e', 'e.id', '=', 'ses.student_enroll_id')
    ->join('students as s', 's.id', '=', 'e.student_id')->join('subjects as c', 'c.id', '=', 'ses.subject_id')
    ->where('e.status', '1')->where('s.status', '1')->where('e.session_id', $year->id)->whereNull('c.course_group_id')
    ->groupBy('ses.subject_id', 'e.program_id', 'e.semester_id', 'e.section_id')
    ->havingRaw('count(distinct e.id) >= 3')
    ->selectRaw('ses.subject_id, e.program_id, e.semester_id, e.section_id, count(distinct e.id) as n')->get();
$two = $lists->groupBy('subject_id')->first(fn ($g) => $g->unique('program_id')->count() >= 2);
$single = $lists->first(fn ($l) => $two && $l->subject_id !== $two[0]->subject_id && $l->n >= 4);
if (!$two || !$single) { echo "  FAIL  no course with enough registered students\n"; exit(1); }
$two = $two->unique('program_id')->take(2)->values();

DB::beginTransaction();
try {
    // This lecturer, an empty day, and the settings the schools run with.
    ClassSession::where('teacher_id', $lecturer->id)->where('date', '>=', now()->subDays(10)->toDateString())->get()->each(function ($s) {
        $s->studentAttendances()->delete(); $s->logbook()->delete(); $s->delete();
    });
    ClassRoutine::withAssigned()->where('teacher_id', $lecturer->id)->update(['status' => 0]);
    $settings = ['minimum_class_duration_percentage' => 70, 'late_threshold_percentage' => 15, 'scan_cooldown_seconds' => 60,
        'auto_clock_out_enabled' => 1, 'class_end_on_first_clock_out' => 1, 'allow_extra_classes' => 1, 'require_logbook_completion' => 1,
        'lecturer_attendance_auto_sync' => 1, 'student_multi_scan_mode' => 'toggle', 'kiosk_auto_refresh_seconds' => 30,
        'allow_class_rep_selection' => 1, 'show_hod_on_logbook' => 1];
    foreach ($settings as $key => $value) { AttendanceSetting::setValue($key, $value); }

    $day = [6 => 1, 0 => 2, 1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 7][(int) date('w')];
    $timetable = fn ($l, $from, $to, $session = null) => ClassRoutine::create(['teacher_id' => $lecturer->id, 'subject_id' => $l->subject_id,
        'program_id' => $l->program_id, 'semester_id' => $l->semester_id, 'section_id' => $l->section_id, 'session_id' => $session ?? $year->id,
        'day' => $day, 'start_time' => $from, 'end_time' => $to, 'status' => 1]);
    $session = fn ($routine) => ClassSession::where('class_routine_id', $routine->id)->where('date', $today)->first();

    echo "\n== Today's classes ==\n";
    $at('08:50:00');
    $morning = $timetable($single, '09:00:00', '11:00:00');
    $jointA = $timetable($two[0], '11:00:00', '12:00:00');
    $jointB = $timetable($two[1], '11:00:00', '12:30:00');   // same room, the second programme stays longer
    $again = $timetable($single, '14:00:00', '16:00:00');
    $otherYear = App\Models\Session::where('id', '!=', $year->id)->orderByDesc('id')->first();
    $old = $otherYear ? $timetable($single, '08:00:00', '09:00:00', $otherYear->id) : null;

    $html = $page();
    check('the kiosk opens', str_contains($html, 'Class Session Kiosk'), substr(strip_tags($html), 0, 200));
    check("this year's classes are listed", $session($morning) && $session($jointA) && $session($again));
    check("last year's timetable is not", !$old || !$session($old));
    check('two programmes in one room make one card', substr_count($html, 'data-start="') === 3, substr_count($html, 'data-start="'));
    check('the card says how many students are registered', str_contains($html, $single->n . ' ') && str_contains($html, 'session-registered'));
    $class = $session($morning);
    $roster = $class->rosterEnrolments();
    check('and that is the class list', $roster->count() >= 4, $roster->count());
    $class2 = $session($again);

    echo "\n== Started by mistake ==\n";
    $at('08:55:00');
    $r = $kiosk('start', ['session_id' => $class->id]);
    check('a lecturer starts the class', ($r['status'] ?? '') === 'success', $r);
    $r = $kiosk('start', ['session_id' => $class2->id]);
    check('a second class waits until the first is ended', $r['code'] === 409, $r);
    $kiosk('scan', ['session_id' => $class->id, 'student_id' => $roster[0]->matricule]);
    $r = $kiosk('cancel', ['session_id' => $class->id, 'action' => 'not_held']);
    check('with a student in it, it cannot be called not held', $r['code'] === 400, $r);
    $r = $kiosk('cancel', ['session_id' => $class->id, 'action' => 'undo']);
    check('the start can be undone, though a student had scanned in', ($r['status'] ?? '') === 'success' && $class->fresh()->status === 'pending', $r);
    check('and nothing is left of it', $class->studentAttendances()->count() === 0 && !$mark($roster[0], $class->subject_id));
    $r = $kiosk('cancel', ['session_id' => $class->id, 'action' => 'not_held', 'reason' => 'Meeting']);
    check('a class can be put down as not held, nobody absent', ($r['status'] ?? '') === 'success' && $class->fresh()->status === 'cancelled' && !$mark($roster[0], $class->subject_id), $r);
    $r = $kiosk('cancel', ['session_id' => $class->id, 'action' => 'reopen']);
    check('and reopened the same day', $class->fresh()->status === 'pending', $r);

    echo "\n== Scanning in ==\n";
    $at('09:00:00');
    $left = $roster->pop();                       // registers after the class has begun
    DB::table('student_enroll_subject')->where('student_enroll_id', $left->id)->where('subject_id', $class->subject_id)->delete();
    $kiosk('start', ['session_id' => $class->id]);
    check('the register holds the class list', $class->studentAttendances()->count() === $roster->count(), $class->studentAttendances()->count());
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => 'https://paxhi.org/student/verify/' . $roster[0]->matricule, 'how' => 'camera']);
    check('a card puts the student in', ($r['action'] ?? '') === 'clock_in' && !$r['is_late'], $r);
    check('and on the attendance records at once', optional($mark($roster[0], $class->subject_id))->attendance == 1);
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => $roster[0]->matricule]);
    check('the same card twice does nothing', ($r['status'] ?? '') === 'warning', $r);
    $at('09:30:00');
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => ' ' . strtolower($roster[1]->matricule) . ' ', 'how' => 'typed']);
    check('after a quarter of an hour the start is no longer undone', $kiosk('cancel', ['session_id' => $class->id, 'action' => 'undo'])['code'] === 400 && $class->fresh()->status === 'in_progress');
    check('a typed matricule works, small letters too; half an hour late is late', ($r['is_late'] ?? null) === true, $r);
    check('the records tell typed from camera', str_starts_with((string) StudentClassAttendance::where('class_session_id', $class->id)->where('student_enroll_id', $roster[1]->id)->value('clock_in_device'), 'Typed'));
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => $left->matricule]);
    check('somebody not registered is named, and refused', $r['code'] === 404 && str_contains($r['message'], 'is not registered for'), $r);
    DB::table('student_enroll_subject')->insert(['student_enroll_id' => $left->id, 'subject_id' => $class->subject_id]);
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => $left->matricule]);
    check('once registered, the same card is taken without restarting', ($r['action'] ?? '') === 'clock_in', $r);
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => 'NOBODY-99']);
    check('an unknown number is said to be unknown', $r['code'] === 404 && str_contains($r['message'], 'No student'), $r);

    echo "\n== Leaving early ==\n";
    $at('09:45:00');
    $r = $kiosk('scan', ['session_id' => $class->id, 'student_id' => $left->matricule]);
    check('scanning out before the end asks the lecturer', ($r['status'] ?? '') === 'pending_approval', $r);
    $r = $kiosk('approve-early-clockout', ['attendance_id' => $r['attendance_id'] ?? 0, 'approval_type' => 'leave_permission']);
    check('who lets one student go; the class goes on', ($r['status'] ?? '') === 'success' && $class->fresh()->status === 'in_progress', $r);

    echo "\n== The logbook, the class rep, and the room ==\n";
    $r = $kiosk('update-class-rep', ['session_id' => $class->id, 'class_rep_enroll_id' => $roster[0]->id]);
    check('a class rep is chosen from the class', ($r['status'] ?? '') === 'success', $r);
    $stranger = StudentEnroll::where('program_id', '!=', $class->program_id)->value('id');
    check('and not from outside it', $kiosk('update-class-rep', ['session_id' => $class->id, 'class_rep_enroll_id' => $stranger])['code'] === 422);
    foreach (['logbook', 'attendance'] as $what) {
        $r = $kiosk('toggle-delegation', ['session_id' => $class->id, 'type' => $what, 'delegated' => true]);
        check("the $what is handed to them", ($r['status'] ?? '') === 'success', $r);
    }
    $r = $kiosk('send-message', ['session_id' => $class->id, 'message' => 'Open page 12']);
    check('the lecturer writes to the class', ($r['status'] ?? '') === 'success', $r);
    $rep = $roster[0]->student;
    AttendanceSetting::where('key', 'class_hub_requires_fees')->update(['value' => '0']);
    $hub = function ($path, $data) use ($ask, $rep, $roster, $class) {
        app('session.store')->start();
        session(['selected_enrollment_id' => $roster[0]->id]);
        return $ask('POST', "/student/class-hub/session/{$class->id}/$path", $data, $rep, 'student');
    };
    $r = $hub('logbook', ['topic_covered' => 'Soils', 'content_summary' => 'Written by the rep']);
    check("the rep's summary is in the lecturer's logbook", optional($class->logbook()->first())->content_summary === 'Written by the rep', $r);
    if ($roster->count() > 2) {
        $hub('mark-attendance', ['student_id' => $roster[2]->matricule]);
        check("the rep's scan is on the attendance records at once", optional($mark($roster[2], $class->subject_id))->attendance == 1);
    }
    DB::table('class_session_questions')->insert(array_intersect_key(['class_session_id' => $class->id, 'student_id' => $rep->id, 'question' => 'Why?',
        'is_anonymous' => 1, 'created_at' => now(), 'updated_at' => now()], array_flip(Schema::getColumnListing('class_session_questions'))));
    $activity = $ask('GET', "/admin/class-session/{$class->id}/activity", [], $lecturer);
    check("an anonymous question does not carry the student's name", count($activity['questions'] ?? []) === 1
        && !str_contains(json_encode($activity['questions']), (string) $rep->first_name), $activity['questions'] ?? $activity);
    $r = $kiosk('answer-question', ['session_id' => $class->id, 'question_id' => $activity['questions'][0]['id'] ?? 0, 'answer' => 'Because']);
    $activity = $ask('GET', "/admin/class-session/{$class->id}/activity", [], $lecturer);
    check('and, answered, it is no longer waiting', ($activity['questions'][0]['is_answered'] ?? false) === true
        && DB::table('class_session_questions')->where('class_session_id', $class->id)->value('answered_by_user_id') == $lecturer->id, $activity['questions'] ?? $r);
    $r = $kiosk('update-logbook', ['session_id' => $class->id, 'assignments_given' => 'Exercise 3']);
    check('a lecturer saves the logbook; what their form does not show is kept', ($r['status'] ?? '') === 'success'
        && $class->logbook()->first()->content_summary === 'Written by the rep', $r);

    echo "\n== Ending ==\n";
    $excused = $roster->count() > 3 ? $roster[3] : null;
    if ($excused) {
        StudentAttendance::updateOrCreate(['student_enroll_id' => $excused->id, 'subject_id' => $class->subject_id, 'date' => $today], ['attendance' => 4, 'note' => 'Sick, office']);
    }
    $at('10:55:00');
    $r = $kiosk('end', ['session_id' => $class->id, 'topic_covered' => 'Soil types']);
    check('the class ends with its topic', ($r['status'] ?? '') === 'success' && $class->fresh()->status === 'completed', $r);
    check('the lecturer is told the hour is recorded', ($r['session']['hour_note'] ?? '') === 'Your hour is recorded.', $r['session'] ?? $r);
    $hours = fn ($c) => DB::table('staff_hourly_attendances')->where('user_id', $lecturer->id)->where('subject_id', $c->subject_id)->where('program_id', $c->program_id)->where('date', $today)->count();
    check('and it is', $hours($class) === 1, $hours($class));
    check('who came stays present without scanning out', $mark($roster[0], $class->subject_id)->attendance == 1 && $mark($roster[1], $class->subject_id)->attendance == 1);
    $never = $class->studentAttendances()->whereNull('clock_in_time')->where('student_enroll_id', '!=', optional($excused)->id)->first();
    check('who did not is absent', !$never || StudentAttendance::where('student_enroll_id', $never->student_enroll_id)->where('subject_id', $class->subject_id)->where('date', $today)->value('attendance') == 2);
    check('a student the office excused stays excused', !$excused || $mark($excused, $class->subject_id)->attendance == 4);
    $r = $ask('GET', "/admin/class-session/{$class->id}/details", [], $lecturer);
    check('the ended class opens again, with its logbook', ($r['session']['topic_covered'] ?? '') === 'Soil types', $r['session'] ?? $r);

    echo "\n== A joint class, closed by a student scanning out ==\n";
    $a = $session($jointA); $b = $session($jointB);
    $at('11:00:00');
    foreach ([$a, $b] as $c) { $r = $kiosk('start', ['session_id' => $c->id]); check('a programme of the joint class starts', ($r['status'] ?? '') === 'success', $r); }
    $inB = $b->rosterEnrolments()->first();
    $r = $kiosk('scan', ['session_id' => $a->id, 'student_id' => $inB->matricule]);
    check('a student of the other programme is scanned on the same screen', ($r['action'] ?? '') === 'clock_in' && $r['is_joint_class'], $r);
    $at('12:45:00');
    $r = $kiosk('scan', ['session_id' => $a->id, 'student_id' => $inB->matricule]);
    check('scanning out after the end closes the class, and the kiosk is told', ($r['session_ended'] ?? false) === true, $r);
    check('for both programmes', $a->fresh()->status === 'completed' && $b->fresh()->status === 'completed');
    check('no topic yet, so no hour yet', $hours($a) + $hours($b) === 0 && !$a->fresh()->lecturer_attendance_synced);
    $r = $kiosk('update-logbook', ['session_id' => $a->id, 'topic_covered' => 'Joint topic']);
    check('a topic written afterwards records it', ($r['hour_note'] ?? '') !== '' && $b->fresh()->lecturer_attendance_synced && $hours($a) + $hours($b) === 1, $r);
    check('and fills the book of both programmes', $b->logbook()->first()->topic_covered === 'Joint topic');

    echo "\n== The same course again in the afternoon ==\n";
    $at('14:00:00');
    $kiosk('start', ['session_id' => $class2->id]);
    $at('15:50:00');
    $r = $kiosk('end', ['session_id' => $class2->id]);
    check('ending it without a topic says what is missing', str_contains($r['session']['hour_note'] ?? '', 'topic'), $r);
    check('who attended the morning is not turned absent by the afternoon', $mark($roster[0], $class->subject_id)->attendance == 1);

    echo "\n== An extra class ==\n";
    $extra = ['subject_id' => $single->subject_id, 'program_ids' => [$single->program_id], 'session_id' => $year->id, 'semester_id' => $single->semester_id, 'start_time' => '17:00', 'end_time' => '18:00'];
    $r = $kiosk('create-extra', $extra);
    check('a lecturer adds one for their own course', ($r['status'] ?? '') === 'success', $r);
    check('not the same one twice', $kiosk('create-extra', $extra)['code'] === 422);
    $foreign = $lists->first(fn ($l) => !in_array($l->subject_id, [$single->subject_id, $two[0]->subject_id]));
    $r = $kiosk('create-extra', ['subject_id' => $foreign->subject_id, 'program_ids' => [$foreign->program_id], 'semester_id' => $foreign->semester_id] + $extra);
    check("not for somebody else's course", $r['code'] === 403, $r);
    $at('17:00:00');
    $x = ClassSession::where('teacher_id', $lecturer->id)->where('date', $today)->where('is_extra_class', true)->first();
    $kiosk('start', ['session_id' => $x->id]);
    $at('17:05:00');
    $r = $kiosk('end', ['session_id' => $x->id, 'topic_covered' => 'Short']);
    check('a class cut short says how the hour was counted', str_contains($r['session']['hour_note'] ?? '', '%'), $r);

    echo "\n== Left open overnight ==\n";
    $yesterday = now()->subDay()->toDateString();
    $open = fn ($from, $to) => ClassSession::create(['teacher_id' => $lecturer->id, 'subject_id' => $single->subject_id, 'program_id' => $single->program_id,
        'session_id' => $year->id, 'semester_id' => $single->semester_id, 'date' => $yesterday, 'scheduled_start_time' => $from, 'scheduled_end_time' => $to,
        'is_scheduled' => false, 'is_extra_class' => true, 'status' => 'in_progress', 'actual_start_time' => "$yesterday $from"]);
    $late = $open('10:00:00', '12:00:00');
    check('the kiosk shows it as not finished', str_contains($page(), 'data-end-old="' . $late->id . '"'));
    $r = $kiosk('end', ['session_id' => $late->id, 'topic_covered' => 'Yesterday']);
    check('and ends it at its timetabled end, not a day long', ($r['session']['duration_minutes'] ?? 0) == 120, $r);
    $night = $open('13:00:00', '14:00:00');
    Illuminate\Support\Facades\Artisan::call('class-sessions:end-expired');
    check('the nightly job closes one nobody closed', $night->fresh()->status === 'completed' && $night->fresh()->actual_duration_minutes == 60, $night->fresh()->only('status', 'actual_duration_minutes'));
    $r = $kiosk('start', ['session_id' => tap($open('15:00:00', '16:00:00'))->update(['status' => 'pending', 'actual_start_time' => null])->id]);
    check("yesterday's class cannot be started today", $r['code'] === 400, $r);

    echo "\n== Who may see what ==\n";
    $theirs = ClassSession::where('teacher_id', '!=', $lecturer->id)->first();
    if ($theirs) {
        check("a lecturer does not open a colleague's class", $ask('GET', "/admin/class-session/{$theirs->id}", [], $lecturer)['code'] === 403);
        check("nor write in its logbook", $kiosk('update-logbook', ['session_id' => $theirs->id, 'topic_covered' => 'x'])['code'] === 403);
    }

    echo "\n== The Class Hub reports ==\n";
    $r = $ask('GET', '/admin/class-hub-reports', ['session_id' => $year->id, 'semester_id' => $single->semester_id, 'program_id' => $single->program_id], $lecturer);
    check('the report opens, filtered by programme and semester', $r['code'] === 200 && str_contains($r['html'], 'Top Subjects'), $r['code']);
    $r = $ask('GET', "/admin/class-hub-reports/session/{$class->id}", [], $lecturer);
    check('a class opens in it, with its question', $r['code'] === 200 && str_contains($r['html'], 'Why?'), $r['code']);
    check('where an anonymous question stays anonymous', str_contains($r['html'], 'Anonymous'));
    check("a lecturer does not read a colleague's", !$theirs || $ask('GET', "/admin/class-hub-reports/session/{$theirs->id}", [], $lecturer)['code'] === 403);

    echo "\n== The settings page ==\n";
    AttendanceSetting::setValue('student_multi_scan_mode', 'first_in');
    $at('18:30:00');
    $kiosk('create-extra', ['start_time' => '18:30', 'end_time' => '19:30'] + $extra);
    $y = ClassSession::where('teacher_id', $lecturer->id)->where('date', $today)->whereTime('scheduled_start_time', '18:30')->first();
    $kiosk('start', ['session_id' => $y->id]);
    $kiosk('scan', ['session_id' => $y->id, 'student_id' => $roster[0]->matricule]);
    $at('18:40:00');
    $r = $kiosk('scan', ['session_id' => $y->id, 'student_id' => $roster[0]->matricule]);
    check('"first scan only": a second scan changes nothing', ($r['action'] ?? '') === 'already_in', $r);
    $admin = User::where('status', '1')->get()->first(fn ($u) => $u->can('attendance-setting-edit'));
    if ($admin) {
        AttendanceSetting::setValue('late_threshold_percentage', 99);
        $ask('POST', route('admin.attendance-settings.reset', [], false), [], $admin);
        check('reset puts the defaults back', AttendanceSetting::getValue('late_threshold_percentage') === 15 && AttendanceSetting::getValue('student_multi_scan_mode') === 'toggle');
        check('and keeps the settings that are not on the page', AttendanceSetting::where('key', 'class_hub_requires_fees')->value('value') === '0');
    }
} finally {
    while (DB::transactionLevel() > 0) { DB::rollBack(); }
    Carbon::setTestNow();
}

echo "\npassed $pass, failed $fail\n";
exit($fail ? 1 : 0);
