<?php
/**
 * Applying online as a transfer student, and being admitted as one.
 *
 * The applicant says, at the first step, that they are transferring: which
 * semester they ask to enter and which school they come from. They are then
 * asked for that school's transcript. Admitting the application places them in
 * that semester, marks them as a transfer, bills the year by the annual rule,
 * and opens the credit evaluation (see transfer_credits_test.php for that).
 *
 * Everything runs in a transaction that is rolled back; mail is faked.
 *
 *   php scripts/transfer_application_test.php
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Applicant;
use App\Models\Application;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentTransfer;
use App\Services\ApplicationCompleteness;
use App\Services\DegreeTypeFormConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

$pass = 0; $fail = 0;
function check($label, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label" . ($detail !== '' ? "   [$detail]" : '') . "\n"; }
}

$STAFF = config('portals.staff_host') ? 'https://' . config('portals.staff_host') : '';
$entry = Semester::where('year', 2)->where('semester_type', 1)->where('is_resit', 0)->where('status', 1)->first();
$first = Semester::where('year', 1)->where('semester_type', 1)->where('is_resit', 0)->first();
$program = App\Models\Program::where('status', '1')->whereNotNull('degree_type_id')
    ->whereHas('semesters', fn ($q) => $q->where('semesters.id', optional($entry)->id))->first()
    ?? App\Models\Program::where('status', '1')->whereNotNull('degree_type_id')->first();
$admin = App\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first();

if (!$entry || !$first || !$program || !$admin) {
    echo "SKIP: needs a Year 2 First Semester, a programme with a degree type and a Super Admin\n";
    exit(0);
}

$before = ['applications' => Application::count(), 'students' => Student::count(), 'transfers' => StudentTransfer::count()];
$session = app('session.store');
$session->start();
Mail::fake();

DB::beginTransaction();
try {
    // An intake that is open, for the length of the test.
    $intake = App\Models\Session::where('status', 1)->orderByDesc('id')->first();
    $intake->forceFill(['applications_open' => 1])->save();

    $applicant = new Applicant();
    $applicant->forceFill(['first_name' => 'Online', 'last_name' => 'Transfer', 'email' => 'online.transfer.' . uniqid() . '@example.test',
        'phone' => '600000001', 'password' => bcrypt('x')])->save();
    Auth::guard('applicant')->login($applicant);

    $postIntake = function (array $extra) use ($kernel, $session, $intake, $program) {
        $r = Request::create('/application', 'POST', array_merge([
            '_token' => $session->token(), 'degree_type_id' => $program->degree_type_id,
            'session_id' => $intake->id, 'program' => $program->id,
        ], $extra));
        $r->setLaravelSession($session);
        return $kernel->handle($r);
    };

    echo "\n=== the intake question ===\n";
    $page = $kernel->handle(tap(Request::create('/application/create', 'GET'), fn ($r) => $r->setLaravelSession($session)));
    $html = (string) $page->getContent();
    check('the intake page asks whether they are transferring', str_contains($html, 'Are you transferring from another school?'), (string) $page->getStatusCode());
    check('offering later semesters to enter', str_contains($html, e($entry->title)));
    check('but not the very first semester', !preg_match('#<option value="' . $first->id . '"[^>]*>' . preg_quote(e($first->title), '#') . '#', $html));

    $count = Application::where('applicant_id', $applicant->id)->count();
    $postIntake(['is_transfer' => 1, 'previous_school' => 'Saint Luke Institute']);
    check('a transfer without a semester is refused', Application::where('applicant_id', $applicant->id)->count() === $count);
    $postIntake(['is_transfer' => 1, 'entry_semester_id' => $entry->id]);
    check('a transfer without the previous school is refused', Application::where('applicant_id', $applicant->id)->count() === $count);
    $postIntake(['is_transfer' => 1, 'entry_semester_id' => $first->id, 'previous_school' => 'Saint Luke Institute']);
    check('asking to enter the first semester as a transfer is refused', Application::where('applicant_id', $applicant->id)->count() === $count);

    $res = $postIntake(['is_transfer' => 1, 'entry_semester_id' => $entry->id, 'previous_school' => '  Saint Luke Institute ']);
    $application = Application::where('applicant_id', $applicant->id)->latest('id')->first();
    check('a complete transfer intake creates the application', $application !== null, (string) $res->getStatusCode());
    check('marked as a transfer', $application && $application->is_transfer === true);
    check('with the semester asked for', $application && (int) $application->entry_semester_id === (int) $entry->id);
    check('and the school, trimmed', $application && $application->previous_school === 'Saint Luke Institute');

    $postIntake([]);
    $plain = Application::where('applicant_id', $applicant->id)->latest('id')->first();
    check('an ordinary application is not a transfer', $plain && $plain->id !== $application->id && !$plain->is_transfer && $plain->entry_semester_id === null);

    echo "\n=== the previous school's transcript ===\n";
    $docs = DegreeTypeFormConfig::documents($application->degreeType, $application);
    $key = DegreeTypeFormConfig::TRANSFER_TRANSCRIPT;
    check('a transfer applicant is asked for it', isset($docs[$key]) && $docs[$key]['required'] === true);
    check('naming their school', isset($docs[$key]) && str_contains($docs[$key]['description'], 'Saint Luke Institute'));
    check('an ordinary applicant is not', !isset(DegreeTypeFormConfig::documents($plain->degreeType, $plain)[$key]));
    $missing = json_encode(ApplicationCompleteness::missing($application->fresh()));
    check('the form is not complete without it', str_contains($missing, 'Transcript from your previous school') || str_contains($missing, $key), $missing);
    $application->documents()->create(['document_type' => $key, 'file_path' => 'test/transcript.pdf', 'is_received' => 1]);
    $missing = json_encode(ApplicationCompleteness::missing($application->fresh()));
    check('and that line goes once it is uploaded', !str_contains($missing, 'Transcript from your previous school') && !str_contains($missing, $key));

    $form = $kernel->handle(tap(Request::create('/application/' . $application->id . '/edit', 'GET'), fn ($r) => $r->setLaravelSession($session)));
    $formHtml = (string) $form->getContent();
    check('the form shows where they transfer from', str_contains($formHtml, 'Transferring from') && str_contains($formHtml, 'Saint Luke Institute'), (string) $form->getStatusCode());

    echo "\n=== admission ===\n";
    Auth::guard('applicant')->logout();
    Auth::guard('web')->login($admin);
    $application->forceFill(['stage' => 'submitted', 'status' => 1, 'first_name' => 'Online', 'last_name' => 'Transfer',
        'gender' => 2, 'dob' => '2002-02-02', 'phone' => '600000001', 'registration_no' => '98' . random_int(100000, 999999)])->save();

    $list = (string) $kernel->handle(tap(Request::create($STAFF . '/admin/admission/application?registration_no=' . $application->registration_no, 'GET'), fn ($r) => $r->setLaravelSession($session)))->getContent();
    check('the application list badges it as a transfer', str_contains($list, '>Transfer</span>') || str_contains($list, 'Transferring from Saint Luke Institute'));

    $editView = app(App\Http\Controllers\Admin\ApplicationController::class)->edit($application->fresh());
    $vd = $editView->getData();
    if ($vd['convert_semesters']->contains('id', $entry->id)) {
        check('"Create student record" defaults to the semester asked for', (int) $vd['convert_default_semester'] === (int) $entry->id, (string) $vd['convert_default_semester']);
    } else {
        echo "  SKIP  programme {$program->id} does not run {$entry->title}, so the first semester stays the default\n";
    }
    view()->share('errors', new Illuminate\Support\ViewErrorBag());
    check('the application page says it is a transfer', str_contains($editView->render(), 'Transfer student'));

    foreach (Application::approvalStepKeys() as $step) {
        app(App\Services\ApplicationApprovalService::class)->approve($application->fresh(), $step, $admin);
    }
    $sectionId = DB::table('sections')->value('id');
    $batch = DB::table('batches')->where('status', '1')->orderByDesc('id')->value('id');
    $ready = Student::matriculeReadiness($program->faculty_id, $batch, $program->id)['ready'];
    if (!$ready) {
        echo "  SKIP  matricules cannot be generated for programme {$program->id} here\n";
    } else {
        $convert = Request::create($STAFF . '/admin/admission/application', 'POST', [
            '_token' => $session->token(), 'registration_no' => $application->registration_no,
            'batch' => $batch, 'program' => $program->id, 'session' => $intake->id, 'semester' => $entry->id, 'section' => $sectionId,
            'first_name' => 'Online', 'last_name' => 'Transfer', 'email' => 'online.transfer.student.' . uniqid() . '@example.test',
            'phone' => '600000001', 'gender' => 2, 'dob' => '2002-02-02', 'admission_date' => now()->format('Y-m-d'),
        ]);
        $convert->setLaravelSession($session);
        $res = $kernel->handle($convert);
        $student = Student::where('registration_no', $application->registration_no)->first();
        check('the student is created', $student !== null, (string) $res->getStatusCode());
        if ($student) {
            $enroll = StudentEnroll::where('student_id', $student->id)->latest('id')->first();
            $transfer = StudentTransfer::where('student_id', $student->id)->first();
            check('as a transfer', (string) $student->is_transfer === '1');
            check('in the semester asked for', $enroll && (int) $enroll->semester_id === (int) $entry->id);
            check('with a transfer record naming the school', $transfer && $transfer->university_name === 'Saint Luke Institute');
            check('the year\'s fees are raised', $enroll && App\Models\Fee::where('student_enroll_id', $enroll->id)->where('note', 'not like', '%dmission%')->count() > 0);
            check('and the admin goes on to the credit evaluation', $transfer && str_ends_with((string) $res->headers->get('Location'), '/admission/student-transfer-in/' . $transfer->id . '/edit'), (string) $res->headers->get('Location'));
            $ctx = app(App\Services\Academic\TransferCreditEvaluation::class)->context($transfer);
            check('which lists the courses before the semester entered', $ctx['enrolment'] && $ctx['groups']->isNotEmpty() && $ctx['groups']->every(fn ($g) => (int) $g['semester']->year < (int) $entry->year || (int) $g['semester']->semester_type < (int) $entry->semester_type));
            $after = (string) app(App\Http\Controllers\Admin\ApplicationController::class)->edit($application->fresh())->render();
            check('the converted application links to the credit evaluation', str_contains($after, 'Credit evaluation'));
        }
    }
} finally {
    DB::rollBack();
}

check('nothing was left behind', Application::count() === $before['applications'] && Student::count() === $before['students'] && StudentTransfer::count() === $before['transfers']);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
