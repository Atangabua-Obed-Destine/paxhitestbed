<?php

/**
 * CA marks, end to end, through the real pages: a lecturer enters and submits
 * CA, the import and the totals screen leave submitted marks alone, the office
 * publishes, the students get the portal notice, the bell and the email, and
 * see their marks; a result unpublished for one student, or withheld, stays
 * hidden. Everything is rolled back.
 *
 * Testbed only:  H=testbed.paxhi.org php scripts/results_e2e_test.php
 * Optional: COURSE="teacher,subject,program,session,semester,section,catype"
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$kernel->bootstrap();

use App\Imports\MarksImport;
use App\Mail\ResultsPublished;
use App\Models\Exam;
use App\Models\ExamPublishingState;
use App\Models\Notice;
use App\Models\ResultAccessBlock;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Services\Academic\ResultsAnnouncer;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

if (str_contains((string) config('app.url'), 'paxhi.org') && !str_contains((string) config('app.url'), 'testbed')) {
    exit("Testbed only.\n");
}

config(['session.driver' => 'array']);
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
foreach ([App\Http\Middleware\CheckPlatformFeePayment::class, App\Http\Middleware\CheckFirstInstallment::class] as $mw) {
    if (class_exists($mw)) {
        $app->bind($mw, fn () => new class { public function handle($r, $n, ...$a) { return $n($r); } });
    }
}
Mail::fake();
$host = 'https://' . (getenv('H') ?: parse_url((string) config('app.url'), PHP_URL_HOST));

$ok = 0; $bad = 0;
$check = function (string $what, bool $pass, string $more = '') use (&$ok, &$bad) {
    $pass ? $ok++ : $bad++;
    echo $pass ? '  ok   ' : '  FAIL ', $what, $more !== '' ? "  ($more)" : '', "\n";
};
$send = function ($who, string $method, string $route, array $data = [], array $files = []) use ($kernel, $host) {
    $guard = $who instanceof Student ? 'student' : 'web';
    auth()->guard($guard)->setUser($who);
    auth()->shouldUse($guard);
    $r = Request::create($host . parse_url($route, PHP_URL_PATH), $method, $data, [], $files);

    return $kernel->handle($r);
};
$flash = function () {
    $out = [];
    $store = app('flasher.storage_manager');
    foreach ($store->all() as $e) {
        $out[] = $e->getType() . ': ' . $e->getMessage();
    }
    $store->clear();

    return $out;
};
$announcer = fn () => app(ResultsAnnouncer::class);

[$teacherId, $subjectId, $programId, $sessionId, $semesterId, $sectionId, $caType] =
    array_map('intval', explode(',', getenv('COURSE') ?: '10,1,1,5,1,1,5'));

DB::beginTransaction();
try {
    $teacher = User::findOrFail($teacherId);
    $boss = User::role('Super Admin')->where('status', '1')->firstOrFail();
    $enrolls = StudentEnroll::where('program_id', $programId)->where('session_id', $sessionId)->where('semester_id', $semesterId)
        ->whereIn('status', [1, 2])->whereHas('subjects', fn ($q) => $q->where('subject_id', $subjectId))->with('student')->get();
    $other = User::role('Lecturer')->where('status', '1')->where('id', '!=', $teacherId)->get()
        ->first(fn ($u) => !$u->can(App\Services\Academic\MarksDeadlines::PERMISSION) && !App\Models\StaffAssignment::where('user_id', $u->id)->exists()
            && !App\Services\Academic\StaffDuties::mayOpenMarkSheet($u, $subjectId, $sessionId));
    echo "Course #$subjectId, programme #$programId, {$enrolls->count()} students, lecturer #{$teacher->id}\n\n";

    echo "Notice numbers\n";
    $max = (int) Notice::query()->max(DB::raw('CAST(notice_no AS UNSIGNED)'));
    $check('the next number is above every number in use', Notice::nextNumber() === $max + 1, 'next ' . Notice::nextNumber());

    echo "Lecturer enters CA\n";
    $sheet = ['program' => $programId, 'session' => $sessionId, 'semester' => $semesterId, 'section' => $sectionId, 'subject' => $subjectId, 'type' => $caType];
    $page = $send($teacher, 'GET', route('admin.exam-marking.index'), $sheet);
    $check('the CA sheet opens', $page->getStatusCode() === 200);
    $exams = Exam::whereIn('student_enroll_id', $enrolls->pluck('id'))->where('subject_id', $subjectId)->where('exam_type_id', $caType)->get();
    $check('every student is on it', $exams->count() === $enrolls->count(), $exams->count() . ' rows');
    $outOf = (float) $exams->first()->outOf();
    $marks = [];
    foreach ($exams->values() as $i => $e) {
        $marks[$e->id] = $i === 0 ? null : round($outOf * (0.35 + 0.08 * $i), 1);   // first student left blank
    }
    $marks = array_map(fn ($m) => $m === null ? null : min($m, $outOf), $marks);
    $send($teacher, 'POST', route('admin.exam-marking.store'), $sheet + ['exam_type' => $caType, 'marks' => $marks]);
    $exams = $exams->map->fresh();
    $typed = $exams->filter(fn ($e) => $marks[$e->id] !== null);
    $check('submitted marks are saved and locked', $typed->every(fn ($e) => (float) $e->achieve_marks === (float) $marks[$e->id] && $e->marks_locked));
    $check('the blank one stays open', $exams->reject(fn ($e) => $marks[$e->id] !== null)->every(fn ($e) => $e->achieve_marks === null && !$e->marks_locked));
    $e1 = $typed->first();
    $sm = SubjectMarking::where('student_enroll_id', $e1->student_enroll_id)->where('subject_id', $subjectId)->first();
    $check('the course total follows the mark', $sm && (float) $sm->total_marks >= (float) $e1->achieve_marks, 'total ' . ($sm->total_marks ?? '-'));

    echo "Excel import\n";
    $rowsFor = fn (array $pairs) => collect(array_map(fn ($p) => collect(['student_id' => $p[0], 'attendance' => $p[2] ?? 'P', 'achieve_marks' => $p[1], 'note' => null]), $pairs));
    $blankOne = $exams->first(fn ($e) => $marks[$e->id] === null);
    $lockedOne = $typed->first();
    $mat = fn ($e) => $enrolls->firstWhere('id', $e->student_enroll_id)->student->student_id;
    $data = ['session' => $sessionId, 'subject' => $subjectId, 'type' => $caType, 'date' => now()->toDateString()];

    auth()->guard('web')->setUser($other);
    $imp = new MarksImport($data);
    $imp->collection($rowsFor([[$mat($blankOne), 1]]));
    $check('a lecturer cannot import into a course that is not theirs', $imp->notYours && $blankOne->fresh()->achieve_marks === null);

    auth()->guard('web')->setUser($teacher);
    $imp = new MarksImport($data);
    $imp->collection($rowsFor([[$mat($blankOne), $outOf / 2, ''], ['NOT-A-STUDENT', $outOf + 5, ''], [$mat($blankOne), $outOf + 5, '']]));   // CA: attendance column left blank
    $check('a mark above the maximum stops the whole file', count($imp->refused) === 1 && $blankOne->fresh()->achieve_marks === null, $imp->refused[0] ?? '');

    $imp = new MarksImport($data);
    $imp->collection($rowsFor([[$mat($blankOne), $outOf / 2, 'A'], [$mat($lockedOne), 1], ['NOT-A-STUDENT', 2]]));   // an "A" on a CA row
    $check('a submitted mark is left as it is', (float) $lockedOne->fresh()->achieve_marks === (float) $marks[$lockedOne->id] && $imp->locked === 1);
    $check('the open one is saved and locked', (float) $blankOne->fresh()->achieve_marks === $outOf / 2 && $blankOne->fresh()->marks_locked && $imp->saved === 1);
    $check('an unknown matricule is counted, not saved', $imp->unknown === 1);
    $check('a CA does not depend on attendance: an "A" still counts as present', (int) $blankOne->fresh()->attendance === 1, 'attendance ' . $blankOne->fresh()->attendance);
    $smb = SubjectMarking::where('student_enroll_id', $blankOne->student_enroll_id)->where('subject_id', $subjectId)->first();
    $check('its course total follows', $smb && (float) $smb->total_marks >= $outOf / 2, 'total ' . ($smb->total_marks ?? '-'));

    // the page itself, with a real file
    $sheetFile = tempnam(sys_get_temp_dir(), 'mk') . '.xlsx';
    $x = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $x->getActiveSheet()->fromArray([['student_id', 'attendance', 'achieve_marks', 'note'], [$mat($lockedOne), 'P', 2, '']]);
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($x))->save($sheetFile);
    $flash();
    $send($teacher, 'POST', route('admin.exam-attendance.import.store') , $data, ['import' => new Illuminate\Http\UploadedFile($sheetFile, 'marks.xlsx', null, null, true)]);
    $said = implode(' | ', $flash());
    $check('the import page says what it left alone', str_contains($said, 'left as'), $said);
    @unlink($sheetFile);

    echo "Totals screen (Subject Marking)\n";
    $r = $send($boss, 'POST', route('admin.subject-marking.autosave'), ['student_id' => $lockedOne->student_enroll_id, 'subject_id' => $subjectId, 'exam_marks' => 99]);
    $check('totals of submitted marks cannot be typed over', $r->getStatusCode() === 422 && (float) SubjectMarking::where('student_enroll_id', $lockedOne->student_enroll_id)->where('subject_id', $subjectId)->value('exam_marks') !== 99.0, $r->getStatusCode() . ' ' . substr($r->getContent(), 0, 120));

    echo "Office publishes the CA\n";
    $send($boss, 'GET', route('admin.exam-publishing.index'), ['program_id' => $programId, 'session_id' => $sessionId, 'semester_id' => $semesterId, 'section_id' => $sectionId, 'exam_type_id' => $caType, 'program' => $programId, 'session' => $sessionId, 'semester' => $semesterId, 'section' => $sectionId, 'type' => $caType]);
    $state = ExamPublishingState::where(['program_id' => $programId, 'session_id' => $sessionId, 'semester_id' => $semesterId, 'section_id' => $sectionId, 'subject_id' => $subjectId, 'exam_type_id' => $caType])->first();
    $check('the course is on the publishing screen', $state !== null);
    $notices = Notice::count();
    $bells = DB::table('notifications')->where('data', 'like', '%exam_results%')->count();
    foreach (['submitted', 'checked', 'approved', 'published'] as $step) {
        $send($boss, 'POST', route('admin.exam-publishing.transition', $state->id), ['state' => $step]);
    }
    $check('it is published', $state->fresh()->workflow_state === 'published', $state->fresh()->workflow_state);
    $check('one student would be told per mark, before the page ends', count($announcer()->pending()) === $typed->count() + 1, count($announcer()->pending()) . ' waiting');
    $announcer()->send();
    $told = $enrolls->whereIn('id', $exams->pluck('student_enroll_id'))->pluck('student');
    $check('one notice on the portal', Notice::count() === $notices + 1);
    $notice = Notice::latest('id')->first();
    $check('attached to each student with a mark', $notice->students()->count() === $typed->count() + 1, $notice->students()->count() . ' students');
    $check('each of them has the bell', DB::table('notifications')->where('data', 'like', '%exam_results%')->count() === $bells + $typed->count() + 1);
    $emails = collect(Mail::sent(ResultsPublished::class));
    $bcc = $emails->flatMap(fn ($m) => collect($m->bcc)->pluck('address'));
    $withMail = $told->filter(fn ($s) => filter_var($s->email, FILTER_VALIDATE_EMAIL))->pluck('email')->unique();
    $check('and an email', $withMail->diff($bcc)->isEmpty() && $emails->isNotEmpty(), $emails->count() . ' email(s), ' . $bcc->count() . ' in blind copy');
    $mail = $emails->first();
    $html = $mail ? $mail->render() : '';
    $check('the email names the course and has no mark in it', $mail && str_contains($html, App\Models\Subject::find($subjectId)->code) && !str_contains($html, (string) $marks[$lockedOne->id]));

    echo "The student\n";
    $stu = $enrolls->firstWhere('id', $lockedOne->student_enroll_id)->student;
    session(['selected_enrollment_id' => $lockedOne->student_enroll_id]);
    $page = $send($stu, 'GET', route('student.exam-results.index'), ['session' => $sessionId, 'semester' => $semesterId, 'exam_type' => $caType]);
    $body = $page->getContent();
    $check('Exam Results opens', $page->getStatusCode() === 200, (string) $page->getStatusCode());
    $check('and shows the course', str_contains($body, App\Models\Subject::find($subjectId)->code));
    $check('opening it clears the bell', $stu->fresh()->unreadNotifications()->where('data->type', 'exam_results')->count() === 0);
    $check('the notice opens', $send($stu, 'GET', route('student.notice.show', $notice->id))->getStatusCode() === 200);
    $check('the dashboard opens', $send($stu, 'GET', route('student.dashboard.index'))->getStatusCode() === 200);

    echo "Unpublished for one student, and withheld\n";
    SubjectMarking::where('student_enroll_id', $lockedOne->student_enroll_id)->where('subject_id', $subjectId)->update(['is_published_override' => false]);
    $body = $send($stu, 'GET', route('student.exam-results.index'), ['session' => $sessionId, 'semester' => $semesterId, 'exam_type' => $caType])->getContent();
    $check('an unpublished result is not on Exam Results', !str_contains($body, App\Models\Subject::find($subjectId)->code));
    SubjectMarking::where('student_enroll_id', $lockedOne->student_enroll_id)->where('subject_id', $subjectId)->update(['is_published_override' => null]);
    $enr = $enrolls->firstWhere('id', $lockedOne->student_enroll_id);
    ResultAccessBlock::create(['student_id' => $stu->id, 'program_id' => $enr->program_id, 'session_id' => $enr->session_id, 'semester_id' => $enr->semester_id, 'is_active' => true, 'reason' => 'test', 'blocked_by' => $boss->id, 'blocked_at' => now()]);
    $dash = $send($stu, 'GET', route('student.dashboard.index'));
    $check('withheld results are not in the dashboard\'s latest results', !preg_match('/Latest results.{0,4000}' . preg_quote(App\Models\Subject::find($subjectId)->code, '/') . '/s', $dash->getContent()));
    $announcer()->add($lockedOne->student_enroll_id, $subjectId, $caType);
    $sent = count($announcer()->sent);
    $announcer()->send();
    $check('a withheld student is not told', count($announcer()->sent) === $sent);

    echo "Published for later\n";
    $blankOther = $exams->first(fn ($e) => $e->id !== $lockedOne->id);
    DB::table('subject_marking_exam_states as s')->join('subject_markings as m', 'm.id', '=', 's.subject_marking_id')
        ->where('m.student_enroll_id', $blankOther->student_enroll_id)->where('m.subject_id', $subjectId)->where('s.exam_type_id', $caType)
        ->update(['s.publish_date' => now()->addDays(2)->toDateString(), 's.publish_time' => '09:00:00']);
    Mail::fake();
    $announcer()->add($blankOther->student_enroll_id, $subjectId, $caType);
    $announcer()->send();
    $later = collect(Mail::sent(ResultsPublished::class))->first();
    $check('the email says from when', $later && $later->when !== null && str_contains($later->render(), now()->addDays(2)->format('d M Y')), $later->when ?? '-');
    $other = $enrolls->firstWhere('id', $blankOther->student_enroll_id)->student;
    session(['selected_enrollment_id' => $blankOther->student_enroll_id]);
    $body = $send($other, 'GET', route('student.exam-results.index'), ['session' => $sessionId, 'semester' => $semesterId, 'exam_type' => $caType])->getContent();
    $check('and the result is not shown before then', !str_contains($body, App\Models\Subject::find($subjectId)->code));

    echo "Many courses at once (Exam Publishing, bulk)\n";
    $enterCa = function (int $tid, int $sid, int $pid) use ($send, $sessionId, $semesterId, $sectionId, $caType) {
        $sheet = ['program' => $pid, 'session' => $sessionId, 'semester' => $semesterId, 'section' => $sectionId, 'subject' => $sid, 'type' => $caType];
        $send(User::find($tid), 'GET', route('admin.exam-marking.index'), $sheet);
        $en = StudentEnroll::where('program_id', $pid)->where('session_id', $sessionId)->where('semester_id', $semesterId)->whereIn('status', [1, 2])->pluck('id');
        $ex = Exam::whereIn('student_enroll_id', $en)->where('subject_id', $sid)->where('exam_type_id', $caType)->get();
        $send(User::find($tid), 'POST', route('admin.exam-marking.store'), $sheet + ['exam_type' => $caType, 'marks' => $ex->mapWithKeys(fn ($e) => [$e->id => round($e->outOf() * 0.6, 1)])->all()]);

        return $ex->map->fresh();
    };
    [$t2, $s2] = [9, 4];
    $ex2 = $enterCa($t2, $s2, $programId);
    $check('a second course is entered', $ex2->isNotEmpty() && $ex2->every(fn ($e) => $e->marks_locked), $ex2->count() . ' marks');
    $send($boss, 'GET', route('admin.exam-publishing.index'), ['program' => $programId, 'session' => $sessionId, 'semester' => $semesterId, 'section' => $sectionId, 'type' => $caType]);
    Mail::fake();
    $notices = Notice::count();
    foreach (['submitted', 'checked', 'approved', 'published'] as $step) {
        $send($boss, 'POST', route('admin.exam-publishing.bulk-transition'), ['state' => $step, 'subject_ids' => [$s2], 'program_id' => $programId,
            'session_id' => $sessionId, 'semester_id' => $semesterId, 'section_id' => $sectionId, 'exam_type_id' => $caType]);
        if (getenv('SAY')) { echo '       ', $step, ': ', implode(' | ', $flash()), "\n"; } else { $flash(); }
    }
    $st2 = ExamPublishingState::where(['program_id' => $programId, 'session_id' => $sessionId, 'semester_id' => $semesterId, 'section_id' => $sectionId, 'subject_id' => $s2, 'exam_type_id' => $caType])->first();
    $check('it is published', optional($st2)->workflow_state === 'published', optional($st2)->workflow_state ?? 'no state');
    $announcer()->send();
    $check('a notice, and the email to its students', Notice::count() === $notices + 1 && count(Mail::sent(ResultsPublished::class)) > 0,
        (Notice::count() - $notices) . ' notice, ' . count(Mail::sent(ResultsPublished::class)) . ' email(s)');

    echo "One student on the Subject Marking screen\n";
    $p2 = (int) StudentEnroll::where('session_id', $sessionId)->where('semester_id', $semesterId)->where('program_id', '!=', $programId)
        ->whereHas('subjects', fn ($q) => $q->where('subject_id', $s2))->value('program_id');
    $ex3 = $enterCa($t2, $s2, $p2);
    $one = $ex3->first();
    $sm3 = SubjectMarking::where('student_enroll_id', $one->student_enroll_id)->where('subject_id', $s2)->first();
    Mail::fake();
    $notices = Notice::count();
    foreach (['submitted', 'checked', 'approved', 'published'] as $step) {
        $send($boss, 'POST', route('admin.subject-marking.transition', $sm3->id), ['state' => $step, 'exam_type_id' => $caType]);
    }
    $check('the student\'s CA is published', $sm3->examStates()->where('exam_type_id', $caType)->value('workflow_state') === 'published');
    $announcer()->send();
    $mailed = collect(Mail::sent(ResultsPublished::class))->flatMap(fn ($m) => collect($m->bcc)->pluck('address'));
    $check('that student, and only they, are told', Notice::count() === $notices + 1 && $mailed->count() === 1
        && $mailed->first() === StudentEnroll::find($one->student_enroll_id)->student->email, $mailed->implode(', '));
} catch (Throwable $e) {
    $bad++;
    echo '  FAIL ', get_class($e), ': ', $e->getMessage(), ' @ ', basename($e->getFile()), ':', $e->getLine(), "\n";
} finally {
    DB::rollBack();
}

echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
