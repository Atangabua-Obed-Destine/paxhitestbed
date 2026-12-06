<?php
/**
 * Transfer students entering a later semester (App\Services\Academic\TransferCredits,
 * TransferCreditEvaluation, Admin\StudentTransferInController::edit/update).
 *
 * A student comes into Year 2 from another school. The registry credits some of
 * our Year 1 courses from the old transcript (old mark, counted in the GPA) and
 * leaves the rest owed. This checks every place that has to agree on that:
 * registration, carry-overs, graduation, both transcripts, the verification
 * snapshot, and the screen's check-then-confirm.
 *
 * Everything runs in a transaction that is rolled back.
 *
 *   php scripts/transfer_credits_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentTransfer;
use App\Models\TransferCredit;
use App\Services\Academic\TransferCreditEvaluation;
use App\Services\Academic\TransferCredits;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}

$PROGRAM = 1;
// Where staff pages live: on a server with its own staff address, any other
// address redirects there (AppHttpMiddlewarePortalHosts).
$STAFF = config('portals.staff_host') ? 'https://' . config('portals.staff_host') : '';
$entry = Semester::where('year', 2)->where('semester_type', 1)->where('is_resit', 0)->first();
$session = DB::table('sessions')->where('current', 1)->first();
$sectionId = DB::table('enroll_subjects')->where('program_id', $PROGRAM)->where('semester_id', 1)->value('section_id');
$admin = App\User::where('is_admin', 1)->where('status', '1')->get()->first(fn ($u) => $u->can('student-transfer-in-edit'));

if (!$entry || !$session || !$sectionId || !$admin) {
    echo "SKIP: needs a Year 2 First Semester, a current session, programme $PROGRAM's Year 1 courses and an admin\n";
    exit(0);
}

$before = ['transfer_credits' => TransferCredit::count(), 'students' => Student::count()];

DB::beginTransaction();
try {
    // ---- a transfer student entering Year 2 First Semester ----
    $student = new Student();
    $student->forceFill([
        'student_id' => 'TRTEST' . random_int(1000, 9999),
        'first_name' => 'Transfer', 'last_name' => 'Tester',
        'email' => 'transfer.tester.' . random_int(1000, 9999) . '@example.test',
        'password' => bcrypt('x'), 'gender' => 2, 'dob' => '2003-01-01',
        'program_id' => $PROGRAM, 'batch_id' => DB::table('batches')->value('id'),
        'status' => '1', 'is_transfer' => '1', 'phone' => '600000000',
    ])->save();
    $enroll = new StudentEnroll();
    $enroll->forceFill([
        'student_id' => $student->id, 'program_id' => $PROGRAM, 'session_id' => $session->id,
        'semester_id' => $entry->id, 'section_id' => $sectionId, 'matricule' => $student->student_id, 'status' => '1',
    ])->save();
    $transfer = StudentTransfer::create(['student_id' => $student->id, 'university_name' => 'Test Institute of Health',
        'date' => date('Y-m-d'), 'status' => '0', 'created_by' => $admin->id]);

    echo "\n=== the evaluation lists our courses before the entry semester ===\n";
    $evaluation = app(TransferCreditEvaluation::class);
    $context = $evaluation->context($transfer);
    $groups = $context['groups'];
    check('it finds the entry enrolment', optional($context['enrolment'])->id === $enroll->id);
    check('Year 1 First and Second Semester are listed', $groups->pluck('semester.id')->all() === [1, 2], json_encode($groups->pluck('semester.id')));
    check('nothing from the entry semester itself or later', $groups->pluck('semester.year')->max() == 1);
    $s1 = $groups[0]['subjects']; $s2 = $groups[1]['subjects'];
    check('first semester courses are there', $s1->count() > 3 && $s2->count() > 2, $s1->count() . '/' . $s2->count());

    echo "\n=== what cannot be saved ===\n";
    $c = $s1[0]; $label = $c->code;
    $err = fn (array $in) => implode(' | ', $evaluation->check($context, $in)['errors']);
    check('credited without a mark is refused', str_contains($err([$c->id => ['decision' => 'credited', 'source_title' => 'Anatomy I', 'source_scale' => 20]]), 'enter the mark'));
    check('a mark above its scale is refused', str_contains($err([$c->id => ['decision' => 'credited', 'source_title' => 'Anatomy I', 'source_mark' => '25', 'source_scale' => 20]]), 'not a mark out of 20'));
    check('a failed course (8/20 = 40) cannot be credited', str_contains($err([$c->id => ['decision' => 'credited', 'source_title' => 'Anatomy I', 'source_mark' => '8', 'source_scale' => 20]]), 'below the pass mark'));
    check('the matching course must be named', str_contains($err([$c->id => ['decision' => 'credited', 'source_mark' => '14', 'source_scale' => 20]]), 'matching course'));
    check('an unknown scale is refused', str_contains($err([$c->id => ['decision' => 'credited', 'source_title' => 'X', 'source_mark' => '14', 'source_scale' => 30]]), 'out of 20 or out of 100'));
    check('everything owed is valid', $err([]) === '');

    echo "\n=== a real evaluation ===\n";
    $input = [
        $s1[0]->id => ['decision' => 'credited', 'source_code' => 'ANA101', 'source_title' => 'Anatomy I', 'source_mark' => '14', 'source_scale' => 20],   // 70 B+
        $s1[1]->id => ['decision' => 'credited', 'source_code' => 'PHY101', 'source_title' => 'Physiology I', 'source_mark' => '12,5', 'source_scale' => 20], // 62.5 B
        $s1[2]->id => ['decision' => 'credited', 'source_title' => 'Communication', 'source_mark' => '81', 'source_scale' => 100],                           // 81 A
        $s2[0]->id => ['decision' => 'credited', 'source_code' => 'ANA102', 'source_title' => 'Anatomy II', 'source_mark' => '10', 'source_scale' => 20],  // 50 C
    ];
    $checked = $evaluation->check($context, $input);
    check('it passes the check', $checked['errors'] === [], implode(' | ', $checked['errors']));
    $all = $s1->count() + $s2->count();
    check('4 credited, the rest owed', $checked['summary']['credited'] === 4 && $checked['summary']['owed'] === $all - 4, json_encode($checked['summary']));
    check('12,5/20 is read as 62.5/100', collect($checked['rows'])->firstWhere('subject_id', $s1[1]->id)['marks'] == 62.5);
    $cr = [$s1[0], $s1[1], $s1[2], $s2[0]];
    $pts = [3.5, 3.0, 4.0, 2.0];
    $wanted = array_sum(array_map(fn ($s, $p) => $s->credit_hour * $p, $cr, $pts)) / array_sum(array_map(fn ($s) => $s->credit_hour, $cr));
    check('the preview GPA is the credit-weighted grade points', abs($checked['summary']['gpa'] - round($wanted, 2)) < 0.001, $checked['summary']['gpa'] . ' vs ' . round($wanted, 2));
    check('checking writes nothing', TransferCredit::where('student_id', $student->id)->count() === 0);

    $evaluation->save($transfer, $context, $checked['rows'], $admin->id);
    check('saving writes one row per course', TransferCredit::where('student_id', $student->id)->count() === $all);
    check('marks out of 100 are stored', (float) TransferCredit::where('student_id', $student->id)->where('subject_id', $s1[0]->id)->value('marks') === 70.0);
    check('saving again updates rather than duplicates', (function () use ($evaluation, $transfer, $context, $checked, $admin, $student, $all) {
        $evaluation->save($transfer, $context, $checked['rows'], $admin->id);
        return TransferCredit::where('student_id', $student->id)->count() === $all;
    })());

    $tc = app(TransferCredits::class);
    $validated = $tc->validatedSubjectIds($student->id, $PROGRAM);
    sort($validated);
    $credIds = array_map(fn ($s) => (int) $s->id, $cr); sort($credIds);
    check('the four credited courses count as validated', $validated === $credIds, json_encode($validated));

    echo "\n=== course registration and carry-overs ===\n";
    $student->refresh();
    $enroll->refresh();
    $offered = app(App\Services\CourseRegistrationStatus::class)->assignableSubjects($student->fresh(), $enroll->fresh());
    $offeredIds = $offered->pluck('id')->map(fn ($i) => (int) $i)->all();
    check('a credited Year 1 First Semester course is not offered', !in_array((int) $s1[0]->id, $offeredIds, true));
    check('an owed Year 1 First Semester course is offered', in_array((int) $s1[3]->id, $offeredIds, true), json_encode($offeredIds));
    check('a Second Semester course is not offered in First Semester', !in_array((int) $s2[1]->id, $offeredIds, true));
    $out = app(App\Services\Academic\OutstandingCourses::class)->forStudent($student->fresh(), $PROGRAM);
    check('carry-overs do not list credited courses', !$out->has($s1[0]->id));

    echo "\n=== graduation ===\n";
    $breakdown = app(App\Services\GraduationEligibilityService::class)->getCourseBreakdown($student->fresh(), $PROGRAM);
    $rows = collect($breakdown)->flatten(1);
    $row = $rows->firstWhere('code', $s1[0]->code);
    check('a credited course counts as passed', $row && $row['passed'] === true && (float) $row['total_marks'] === 70.0, json_encode($row));
    $owedRow = $rows->firstWhere('code', $s1[3]->code);
    check('an owed course is still missing', $owedRow && $owedRow['has_marks'] === false, json_encode($owedRow));

    echo "\n=== the official transcript ===\n";
    Auth::guard('web')->login($admin);
    $req = Illuminate\Http\Request::create('/admin/transcript/marksheet-print/' . $student->id . '?enrollment_id=' . $enroll->id, 'GET', ['enrollment_id' => $enroll->id]);
    app()->instance('request', $req);
    $html = app(App\Http\Controllers\Admin\MarksheetController::class)->print($req, $student->id)->render();
    check('the transfer semester is headed by the old school', str_contains($html, 'Credits transferred from Test Institute of Health'));
    check('with its credited courses', str_contains($html, e($s1[0]->title)) && str_contains($html, e($s2[0]->title)));
    check('and no empty Section label', !str_contains($html, 'Test Institute of Health (Section'));
    check('an owed course is not on the transcript', !str_contains($html, '>' . e($s1[3]->code) . '<'));
    preg_match('#tp-sem-gpa-val">([0-9.]+)<#', $html, $m);
    check('the first semester printed is the transferred one', isset($m[1]), json_encode($m));
    check('the cumulative GPA counts the credits', str_contains($html, number_format($wanted, 2)), number_format($wanted, 2));
    check('the Academic Year line is not the transfer heading', !preg_match('#Academic Year</div>\s*<div[^>]*>[^<]*Credits transferred#', $html));
    $record = App\Models\TranscriptRecord::where('student_id', $student->id)->latest('id')->first();
    check('the verification snapshot has the credited courses', $record && collect($record->courses_snapshot)->where('session', 'Credits transferred from Test Institute of Health')->count() === 4);
    check('and the same GPA', $record && abs((float) $record->cumulative_gpa - round($wanted, 2)) < 0.001, (string) optional($record)->cumulative_gpa);

    echo "\n=== the student's own transcript and dashboard ===\n";
    Auth::guard('student')->login($student);
    session(['selected_enrollment_id' => $enroll->id]);
    view()->share('errors', new Illuminate\Support\ViewErrorBag()); // normally shared by the web middleware
    $sHtml = app(App\Http\Controllers\Student\TranscriptController::class)->index()->render();
    check('the student sees the transferred semester', str_contains($sHtml, 'Credits transferred from Test Institute of Health'));
    check('with the credited course', str_contains($sHtml, e($s1[0]->title)));

    echo "\n=== the screen: check first, then confirm ===\n";
    TransferCredit::where('student_id', $student->id)->delete();
    TransferCredits::forget();
    $kernel = app(Illuminate\Contracts\Http\Kernel::class);
    app()["env"] = "testing"; // CSRF is checked by the framework's own tests; here the session token cannot ride along
    $post = function (array $extra) use ($kernel, $transfer, $input, $STAFF) {
        $params = array_merge(['_method' => 'PUT', '_token' => app('session.store')->token(), 'university_name' => 'Test Institute of Health',
            'date' => date('Y-m-d'), 'credits' => $input], $extra);
        $r = Illuminate\Http\Request::create($STAFF . '/admin/admission/student-transfer-in/' . $transfer->id, 'POST', $params);
        $r->setLaravelSession(app('session.store'));
        $res = $kernel->handle($r);
        return $res;
    };
    $res = $post([]);
    check('"Check before saving" redirects back', $res->getStatusCode() === 302, (string) $res->getStatusCode());
    check('and saves nothing', TransferCredit::where('student_id', $student->id)->count() === 0);
    check('but shows what would be saved', (app('session.store')->get('transferPreview')['credited'] ?? null) === 4);
    $res = $post(['confirm' => 1]);
    check('"Confirm and save" saves', TransferCredit::where('student_id', $student->id)->where('decision', 'credited')->count() === 4);
    $get = Illuminate\Http\Request::create($STAFF . '/admin/admission/student-transfer-in/' . $transfer->id . '/edit', 'GET');
    $page = $kernel->handle($get);
    $body = (string) $page->getContent();
    check('the evaluation page opens', $page->getStatusCode() === 200, (string) $page->getStatusCode());
    check('listing our courses by semester', str_contains($body, e($s1[3]->title)) && str_contains($body, 'tc-semester'));
    check('with the saved decision and mark filled in', str_contains($body, 'value="14"') && str_contains($body, 'value="ANA101"'));
    $list = $kernel->handle(Illuminate\Http\Request::create($STAFF . '/admin/admission/student-transfer-in', 'GET'));
    check('the transfer list shows the evaluation', str_contains((string) $list->getContent(), '4 credited, ' . ($all - 4) . ' owed'));
    $bad = $post(['confirm' => 1, 'credits' => [$s1[0]->id => ['decision' => 'credited', 'source_title' => 'X', 'source_mark' => '6', 'source_scale' => 20]]]);
    check('a failing mark is refused even with confirm', (float) TransferCredit::where('student_id', $student->id)->where('subject_id', $s1[0]->id)->value('marks') === 70.0);

    echo "\n=== the staff Transfer In form ===\n";
    Illuminate\Support\Facades\Mail::fake();
    $batch = DB::table('batches')->where('status', '1')->orderByDesc('id')->value('id');
    $email = 'transfer.form.' . random_int(1000, 9999) . '@example.test';
    $create = Illuminate\Http\Request::create($STAFF . '/admin/admission/student-transfer-in', 'POST', [
        '_token' => app('session.store')->token(),
        'batch' => $batch, 'program' => $PROGRAM, 'session' => $session->id, 'semester' => $entry->id, 'section' => $sectionId,
        'admission_date' => date('Y-m-d'), 'first_name' => 'Form', 'last_name' => 'Transfer', 'email' => $email,
        'phone' => '677000000', 'gender' => 1, 'dob' => '2002-05-05',
        'university_name' => 'Another Institute', 'date' => date('Y-m-d'),
    ]);
    $res = $kernel->handle($create);
    $made = Student::where('email', $email)->first();
    $ready = Student::matriculeReadiness(DB::table('programs')->where('id', $PROGRAM)->value('faculty_id'), $batch, $PROGRAM)['ready'];
    if (!$ready) {
        echo "  SKIP  matricules cannot be generated for programme $PROGRAM on this database\n";
    } else {
        check('the student is created as a transfer', $made && (string) $made->is_transfer === '1', (string) $res->getStatusCode());
        $madeEnroll = $made ? StudentEnroll::where('student_id', $made->id)->first() : null;
        check('enrolled in the semester chosen (Year 2)', optional($madeEnroll)->semester_id == $entry->id);
        check('with no courses attached: the student registers their own', $madeEnroll && $madeEnroll->subjects()->count() === 0);
        check('and the year\'s fees raised', $madeEnroll && App\Models\Fee::where('student_enroll_id', $madeEnroll->id)->count() > 0);
        $madeTransfer = $made ? StudentTransfer::where('student_id', $made->id)->first() : null;
        check('then it opens the credit evaluation', $madeTransfer && str_ends_with((string) $res->headers->get('Location'), '/admission/student-transfer-in/' . $madeTransfer->id . '/edit'), (string) $res->headers->get('Location'));
    }

    echo "\n=== fees for a Year 2 entrant ===\n";
    $plan = app(App\Services\AnnualFeeAssignment::class)->plan($enroll->fresh(['semester']));
    check('Year 2 is billed (from Year 1\'s set-up when it has none)', $plan->isNotEmpty(), (string) $plan->count());
} finally {
    DB::rollBack();
    TransferCredits::forget();
}

check('nothing was left behind', TransferCredit::count() === $before['transfer_credits'] && Student::count() === $before['students']);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
