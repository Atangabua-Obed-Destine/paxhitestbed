<?php
/**
 * End to end: a graduate comes back for another programme.
 *
 * Grace Fon finished HND Nursing here. A year later she applies online for a
 * Bachelor's top-up. The school's rule (decided 2026-12-07): she stays ONE
 * student - one login, one record - with a second programme and a new
 * matricule for it; the HND keeps its own matricule, transcript and results.
 *
 * The run, in order:
 *   0. Staff set up the Bachelor's degree: degree type, its OWN application
 *      form (qualifications, documents, fee), a top-up programme with Year 3
 *      semesters, courses, fees and an intake - all through the admin screens.
 *   1. Grace's HND years (test setup: enrolments and published results, the
 *      way the results workflow leaves them), then she is graduated on
 *      Student > Course Graduation like any graduate.
 *   2. She applies online for the Bachelor's, sees that degree's own form and
 *      fee, uploads its documents and pays by MTN MoMo.
 *   3. The bursar approves the payment; admissions approve the application.
 *   4. Admission: she is admitted onto her existing record with a new
 *      matricule. E2E_MODE=baseline instead stops here and records what the
 *      system did BEFORE the returning-student path existed (run against that
 *      code on 2026-12-07: the e-mail was refused, and another e-mail made a
 *      second student record for the same person).
 *   5. Her portal, her two transcripts, fees, course registration, graduation.
 *
 * Nothing leaves the machine: mail is faked. Everything is rolled back unless
 * E2E_COMMIT=1 (the demo run, backup taken first).
 *
 * Usage:
 *   php scripts/returning_student_e2e.php                  full run, rolled back
 *   E2E_MODE=baseline php scripts/returning_student_e2e.php
 *   E2E_COMMIT=1 E2E_OUT=result.json php scripts/returning_student_e2e.php
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Application;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentEnroll;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

$MODE = getenv('E2E_MODE') ?: 'full';
$COMMIT = getenv('E2E_COMMIT') === '1' && $MODE === 'full';
$OUT = getenv('E2E_OUT') ?: null;

$log = [];
$facts = [];
function step(string $section, string $label, $ok, string $detail = ''): void
{
    global $log;
    $ok = (bool) $ok;
    $log[] = compact('section', 'label', 'ok', 'detail');
    echo ($ok ? '  ok    ' : '  FAIL  ') . "[$section] $label" . ($detail !== '' ? "   [$detail]" : '') . "\n";
}

$session = app('session.store');
$session->start();
Mail::fake();

$send = function (string $method, string $uri, array $params = [], array $files = [], bool $json = false) use ($kernel, $session) {
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $server = $json ? ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : [];
    $request = Request::create($uri, $method, $params, [], $files, $server);
    $request->setLaravelSession($session);

    return $kernel->handle($request);
};
$flash = function () use ($session) {
    $messages = [];
    $errors = $session->get('errors');
    if ($errors) {
        foreach ($errors->getBag('default')->all() as $m) {
            $messages[] = 'error: ' . $m;
        }
    }
    foreach ((array) $session->get('flasher::envelopes', []) as $envelope) {
        $messages[] = method_exists($envelope, 'getMessage') ? $envelope->getMessage() : (string) json_encode($envelope);
    }

    return implode(' | ', $messages);
};
$clearFlash = function () use ($session) {
    foreach (array_keys($session->all()) as $key) {
        if (stripos($key, 'flasher') !== false || $key === 'errors') {
            $session->forget($key);
        }
    }
};

$tmp = sys_get_temp_dir() . '/e2e_returning';
@mkdir($tmp);
$pdf = function (string $name, string $text) use ($tmp) {
    $path = "$tmp/$name.pdf";
    file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]>>endobj\n% $text\ntrailer<</Root 1 0 R>>\n%%EOF\n");

    return new UploadedFile($path, "$name.pdf", 'application/pdf', null, true);
};
$jpg = function (string $name) use ($tmp) {
    $path = "$tmp/$name.jpg";
    $im = imagecreatetruecolor(300, 380);
    imagefill($im, 0, 0, imagecolorallocate($im, 225, 215, 235));
    imagestring($im, 5, 80, 180, 'TEST PHOTO', imagecolorallocate($im, 60, 20, 80));
    imagejpeg($im, $path, 85);

    return new UploadedFile($path, "$name.jpg", 'image/jpeg', null, true);
};

$admin = App\User::where('email', 'kentojava@gmail.com')->firstOrFail();
$HND = Program::findOrFail(4);                 // HND - NURSING
$intake = App\Models\Session::findOrFail(5);    // 2026/2027, applications open
$hndYear = App\Models\Session::findOrFail(2);   // 2025/2026, Grace's HND year
$section = 1;                                   // "All"
$facultyId = (int) $HND->faculty_id;

$GRACE = ['first' => 'Grace', 'last' => 'Fon', 'other' => 'Mbuh', 'email' => 'grace.fon.returning@example.test',
    'phone' => '678445120', 'dob' => '2002-09-18', 'password' => 'Graduate2026!'];
if (!$COMMIT) {
    // A rolled-back run must not collide with the committed demo student.
    $GRACE['email'] = 'grace.fon.returning.' . date('His') . '@example.test';
}

DB::beginTransaction();
Auth::guard('web')->login($admin);

/* ============ 0. Staff set up the Bachelor's degree ============ */
$S = '0 Setup';

$degreeType = App\Models\DegreeType::where('shortcode', 'BACH')->first();
if (!$degreeType) {
    $res = $send('POST', '/admin/academic/degree-type', [
        'title' => "BACHELOR'S DEGREE", 'shortcode' => 'BACH', 'code_append_to_student_matricule' => 'B',
        'level' => 'Undergraduate', 'duration_years' => 3, 'min_credits' => 180, 'sort_order' => 2, 'status' => 1,
        'description' => "Bachelor's degree, including the one-year top-up for HND holders.",
        'requirements' => 'An HND or equivalent for the top-up; GCE A-Level for the full degree.',
    ]);
    $degreeType = App\Models\DegreeType::where('shortcode', 'BACH')->first();
}
step($S, "Degree type \"Bachelor's degree\" created on Academic > Degree Types (matricule code B)", $degreeType && $degreeType->code_append_to_student_matricule === 'B', $degreeType ? "id {$degreeType->id}" : $flash());

// Its own application form: first the fields, qualifications, documents and fee.
$formPage = (string) $send('GET', "/admin/academic/degree-type/{$degreeType->id}/form-config")->getContent();
preg_match_all('#name="all_slugs\[\]"\s+value="([^"]+)"#', $formPage, $m);
$allSlugs = array_values(array_unique($m[1]));
$off = ['application_program_choice_second', 'application_program_choice_third', 'application_registration_fee_bank',
    'application_registration_fee_reference', 'application_caste', 'application_blood_group'];
$on = ['application_emergency_phone', 'application_marital_status'];
$fields = [];
foreach ($allSlugs as $slug) {
    $enabled = in_array($slug, $on, true) || (!in_array($slug, $off, true) && App\Services\DegreeTypeFormConfig::fieldEnabled($degreeType, $slug));
    if ($enabled) {
        $fields[$slug] = 1;
    }
}
$settings = [
    'intro_html' => "<p>The Bachelor's top-up is a one-year programme for holders of an HND or equivalent.</p>",
    'requirements_html' => '<p>An HND (or equivalent) in a related field, with its certificate and transcript.</p>',
    'fee_enabled' => 1, 'fee_amount' => 25000, 'fee_due_days' => 7,
    'fee_instructions' => 'Pay 25,000 FCFA by MTN MoMo or Orange Money and upload the receipt.',
    'acceptance_letter_enabled' => 1,
    'acceptance_letter_html' => "<p>Dear {student_name},</p><p>You have been admitted to {program} for {session}.</p>",
];
if (!$degreeType->applicationQualifications()->exists()) {
    $res = $send('POST', "/admin/academic/degree-type/{$degreeType->id}/form-config", ['all_slugs' => $allSlugs, 'fields' => $fields]
        + ['newqual_label' => ['HND or equivalent', 'GCE Advanced Level'], 'newqual_key' => ['hnd', 'gce_al'], 'newqual_required' => [0 => 1]]
        + ['newdoc_label' => ['Birth certificate', 'National ID card', 'HND certificate', 'HND transcript', 'GCE A-Level certificate'],
           'newdoc_key' => ['birth_certificate', 'national_id_card', 'hnd_certificate', 'hnd_transcript', 'gce_al_certificate'],
           'newdoc_required' => [0 => 1, 1 => 1, 2 => 1, 3 => 1]]
        + $settings);
    // Second save: put the HND and A-Level papers under their qualification.
    $docs = $degreeType->applicationDocuments()->get();
    $docPayload = [];
    foreach ($docs as $doc) {
        $group = ['hnd_certificate' => 'hnd', 'hnd_transcript' => 'hnd', 'gce_al_certificate' => 'gce_al'][$doc->doc_key] ?? '';
        $docPayload[$doc->id] = ['label' => $doc->label, 'description' => $doc->description, 'qualification_group' => $group,
            'required' => $doc->required ? 1 : 0, 'status' => 1, 'sort_order' => $doc->sort_order];
    }
    $quals = [];
    foreach ($degreeType->applicationQualifications()->get() as $q) {
        $quals[$q->id] = ['label' => $q->label, 'description' => $q->description, 'required' => $q->required ? 1 : 0, 'status' => 1, 'sort_order' => $q->sort_order];
    }
    $send('POST', "/admin/academic/degree-type/{$degreeType->id}/form-config", ['all_slugs' => $allSlugs, 'fields' => $fields, 'doc' => $docPayload, 'qual' => $quals] + $settings);
}
$degreeType->refresh();
$bachSettings = App\Services\DegreeTypeFormConfig::settings($degreeType);
$bachDocs = App\Services\DegreeTypeFormConfig::documents($degreeType);
step($S, 'Its own form configuration saved: HND or equivalent as the entry qualification, HND certificate + transcript required, fee 25,000',
    (float) ($bachSettings['fee_amount'] ?? 0) === 25000.0 && !empty($bachDocs['hnd_transcript']['required']) && ($bachDocs['hnd_transcript']['qualification_group'] ?? null) === 'hnd',
    'fee ' . ($bachSettings['fee_amount'] ?? '?') . '; documents: ' . implode(', ', array_map(fn ($d) => ($d['label'] ?? '') . (!empty($d['required']) ? '*' : ''), $bachDocs)));
step($S, 'The form differs from the HND form: no 2nd/3rd programme choice, emergency phone and marital status asked',
    !App\Services\DegreeTypeFormConfig::fieldEnabled($degreeType, 'application_program_choice_second')
    && App\Services\DegreeTypeFormConfig::fieldEnabled($degreeType, 'application_emergency_phone')
    && App\Services\DegreeTypeFormConfig::fieldEnabled($HND->degreeType, 'application_program_choice_second')
    && !App\Services\DegreeTypeFormConfig::fieldEnabled($HND->degreeType, 'application_emergency_phone'),
    count($allSlugs) . ' field toggles on the page; 2nd choice ' . var_export(App\Services\DegreeTypeFormConfig::fieldEnabled($degreeType, 'application_program_choice_second'), true)
    . ', emergency phone ' . var_export(App\Services\DegreeTypeFormConfig::fieldEnabled($degreeType, 'application_emergency_phone'), true));

$bach = Program::where('shortcode', 'BSCN-TOPUP')->first();
if (!$bach) {
    $send('POST', '/admin/academic/program', ['faculty' => $facultyId, 'degree_type' => $degreeType->id,
        'title' => 'B.SC. NURSING (TOP-UP)', 'shortcode' => 'BSCN-TOPUP', 'duration' => '1 year', 'credit' => 60,
        'excerpt' => 'One-year top-up to a Bachelor of Science in Nursing for HND holders.']);
    $bach = Program::where('shortcode', 'BSCN-TOPUP')->first();
}
step($S, 'Programme "B.Sc. Nursing (Top-up)" created under the Bachelor\'s degree, same faculty as the HND', $bach && (int) $bach->degree_type_id === $degreeType->id && (int) $bach->faculty_id === $facultyId, $bach ? "id {$bach->id}" : $flash());

$y3 = [];
foreach ([1 => 'First Semester - Y3', 2 => 'Second Semester - Y3'] as $type => $title) {
    $semester = Semester::where('title', $title)->first();
    if (!$semester) {
        $send('POST', '/admin/academic/semester', ['title' => $title, 'year' => 3, 'semester_type' => $type, 'programs' => [$bach->id], 'status' => 1]);
        $semester = Semester::where('title', $title)->first();
    } elseif (!$semester->programs()->where('programs.id', $bach->id)->exists()) {
        $semester->programs()->attach($bach->id);
    }
    $y3[$type] = $semester;
}
step($S, 'Year 3 semesters created and attached to the top-up', $y3[1] && $y3[2] && $bach->semesters()->count() === 2);

$programIds = $intake->programs()->pluck('programs.id')->push($bach->id)->unique()->values()->all();
$send('PUT', "/admin/academic/session/{$intake->id}", ['title' => $intake->title, 'start_date' => $intake->start_date, 'end_date' => $intake->end_date,
    'programs' => $programIds, 'status' => $intake->status, 'applications_open' => $intake->applications_open ? 1 : 0]);
step($S, 'Top-up added to the 2026/2027 intake (applications still open)', $intake->fresh()->programs()->where('programs.id', $bach->id)->exists() && $intake->fresh()->applications_open);

$batch = App\Models\Batch::where('title', '2026')->first();
if (!$batch) {
    $send('POST', '/admin/academic/batch', ['title' => '2026', 'start_date' => '2026-10-05', 'programs' => [$bach->id]]);
    $batch = App\Models\Batch::where('title', '2026')->first();
}
step($S, 'Batch 2026 created for the new intake', (bool) $batch);

$pairs = DB::table('program_semester_sections')->where('section_id', $section)->get()
    ->map(fn ($r) => $r->program_id . '_' . $r->semester_id)->merge([$bach->id . '_' . $y3[1]->id, $bach->id . '_' . $y3[2]->id])->unique()->values();
$send('PUT', "/admin/academic/section/$section", ['title' => 'All', 'status' => 1, 'program_semesters_json' => json_encode($pairs)]);
step($S, 'Section "All" opened for both Year 3 semesters', DB::table('program_semester_sections')->where('section_id', $section)->where('program_id', $bach->id)->count() === 2);

$courses = [
    1 => [['NUB301', 'Advanced Nursing Practice', 4, 1], ['NUB302', 'Nursing Research Methods', 3, 1], ['NUB303', 'Community Health Nursing', 3, 1], ['NUB304', 'Leadership in Health Services', 2, 2]],
    2 => [['NUB311', 'Evidence-Based Nursing', 4, 1], ['NUB312', 'Health Policy and Ethics', 3, 1], ['NUB313', 'Research Project', 6, 1]],
];
foreach ($courses as $type => $list) {
    $ids = [];
    foreach ($list as [$code, $title, $credits, $kind]) {
        $subject = App\Models\Subject::where('code', $code)->first();
        if (!$subject) {
            $send('POST', '/admin/academic/subject', ['title' => $title, 'code' => $code, 'credit_hour' => $credits, 'subject_type' => $kind,
                'class_type' => 1, 'total_marks' => 100, 'passing_marks' => 50, 'programs' => [$bach->id]]);
            $subject = App\Models\Subject::where('code', $code)->first();
        }
        $ids[] = optional($subject)->id;
    }
    $send('POST', '/admin/academic/enroll-subject', ['program' => $bach->id, 'semester' => $y3[$type]->id, 'section' => $section, 'subjects' => array_filter($ids)]);
}
$y3s1Courses = App\Models\EnrollSubject::where('program_id', $bach->id)->where('semester_id', $y3[1]->id)->first();
step($S, 'Courses created and listed for each Year 3 semester (4 + 3)', $y3s1Courses && $y3s1Courses->subjects()->count() === 4
    && optional(App\Models\EnrollSubject::where('program_id', $bach->id)->where('semester_id', $y3[2]->id)->first())->subjects()->count() === 3);

foreach ([1 => [5, 250000], 2 => [7, 250000]] as $type => [$category, $amount]) {
    $send('POST', '/admin/program-semester-fee', ['program' => $bach->id, 'semester_type' => $type, 'fees_category' => [$category], 'amount' => [$amount]]);
}
$tuition = App\Models\ProgramSemesterFee::where('program_id', $bach->id)->get();
step($S, 'Tuition set: First Instalment 250,000 (Year 3 First Semester), Second 250,000', $tuition->count() === 2, $tuition->map(fn ($f) => $f->semester_id . ':' . (int) $f->amount)->implode(', ') . ' ' . ($tuition->count() === 2 ? '' : $flash()));
$clearFlash();
$facts['setup'] = ['degree_type_id' => $degreeType->id, 'program_id' => $bach->id, 'semesters' => [$y3[1]->id, $y3[2]->id], 'batch_id' => optional($batch)->id];

/* ============ 1. Grace's HND, then graduation ============ */
$S = '1 Graduate';

$grace = new Student();
foreach (['first_name' => $GRACE['first'], 'last_name' => $GRACE['last'], 'email' => $GRACE['email'], 'phone' => $GRACE['phone'],
    'dob' => $GRACE['dob'], 'gender' => 2, 'batch_id' => 1, 'program_id' => $HND->id, 'admission_date' => '2025-10-01',
    'country' => 'Cameroon', 'present_province' => 'North West', 'present_district' => 'Ngoketunjia', 'nationality' => 'Cameroonian',
    'status' => 1, 'created_by' => $admin->id] as $k => $v) {
    $grace->{$k} = $v;
}
$grace->password = Hash::make($GRACE['password']);
$grace->password_text = Illuminate\Support\Facades\Crypt::encryptString($GRACE['password']);
Student::saveWithIssuedId($grace, $facultyId, 1, $HND->id);
$hndMatricule = $grace->student_id;

$publish = function (int $enrollId, int $subjectId, float $total) use ($admin) {
    DB::table('student_enroll_subject')->insert(['student_enroll_id' => $enrollId, 'subject_id' => $subjectId]);
    DB::table('subject_markings')->insert(['student_enroll_id' => $enrollId, 'subject_id' => $subjectId,
        'exam_marks' => round($total * 0.7, 2), 'assignments' => round($total * 0.3, 2), 'attendances' => 0, 'activities' => 0,
        'total_marks' => $total, 'validated' => 1, 'publish_date' => '2026-07-15', 'publish_time' => '09:00:00', 'status' => 1,
        'workflow_state' => 'published', 'state_changed_at' => '2026-07-15 09:00:00', 'state_changed_by' => $admin->id,
        'created_by' => $admin->id, 'created_at' => '2026-07-10 10:00:00', 'updated_at' => '2026-07-15 09:00:00']);
};
$hndEnrolls = [];
$marks = [62, 71, 58, 66, 74, 69, 55, 78, 64, 60, 72, 67, 59, 81, 63, 70, 57, 68, 75, 61, 65, 73, 56, 79, 62, 66, 70, 64];
$i = 0;
foreach ([1 => 2, 2 => 1] as $semesterId => $status) {
    $enroll = new StudentEnroll();
    foreach (['student_id' => $grace->id, 'matricule' => $hndMatricule, 'program_id' => $HND->id, 'session_id' => $hndYear->id,
        'semester_id' => $semesterId, 'section_id' => $section, 'status' => $status, 'created_by' => $admin->id] as $k => $v) {
        $enroll->{$k} = $v;
    }
    $enroll->save();
    $hndEnrolls[$semesterId] = $enroll;
    $listId = DB::table('enroll_subjects')->where('program_id', $HND->id)->where('semester_id', $semesterId)->where('section_id', $section)->value('id');
    $subjectIds = DB::table('enroll_subject_subject')->where('enroll_subject_id', $listId)->pluck('subject_id');
    if ($semesterId === 2) {
        // Two programme courses the testbed lists in no semester: taken in the final term.
        $subjectIds = $subjectIds->merge(App\Models\Subject::whereIn('code', ['NUS129', 'MLS122'])->pluck('id'))->unique();
    }
    foreach ($subjectIds as $subjectId) {
        $publish($enroll->id, (int) $subjectId, $marks[$i++ % count($marks)]);
    }
}
$eligibility = app(App\Services\GraduationEligibilityService::class);
$check = $eligibility->checkEligibility($grace->fresh(), $HND->id);
step($S, "Test setup: Grace Fon's two HND semesters (2025/2026) with published results in all 28 courses", ($check['is_eligible'] ?? false) === true,
    "matricule $hndMatricule; " . json_encode(array_intersect_key($check, array_flip(['is_eligible', 'reasons']))));

$list = $send('GET', '/admin/student/course-complete?' . http_build_query(['faculty' => $facultyId, 'program' => $HND->id, 'session' => $hndYear->id, 'semester' => 2, 'section' => $section]));
$listHtml = (string) $list->getContent();
step($S, 'Student > Course Graduation lists her as eligible', $list->getStatusCode() === 200 && str_contains($listHtml, $hndMatricule) && (bool) preg_match('#name="students\[\]"[^>]*value="' . $grace->id . '"#', $listHtml), (string) $list->getStatusCode());
$res = $send('POST', '/admin/student/course-complete', ['students' => [$grace->id], 'program' => $HND->id]);
$grace->refresh();
step($S, 'Staff press "Make Alumni": she is a graduate (status Passed Out), HND enrolment completed', (string) $grace->status === '2' && (string) $hndEnrolls[2]->fresh()->status === '2', 'status ' . $grace->status . ' ' . $flash());
$alumni = (string) $send('GET', '/admin/student/student-alumni?' . http_build_query(['batch' => 1, 'program' => $HND->id, 'session' => $hndYear->id]))->getContent();
step($S, 'She appears on the Alumni list for HND Nursing', str_contains($alumni, $hndMatricule));
$hndCgpa = DB::table('subject_markings')->whereIn('student_enroll_id', collect($hndEnrolls)->pluck('id'))->avg('total_marks');
$facts['grace'] = ['student_id' => $grace->id, 'hnd_matricule' => $hndMatricule, 'email' => $GRACE['email'], 'password' => $GRACE['password'], 'hnd_enrolls' => collect($hndEnrolls)->pluck('id')->all()];
$clearFlash();
Auth::guard('web')->logout();

/* ============ 2. She applies online for the Bachelor's ============ */
$S = '2 Application';
$res = $send('POST', '/application/register', ['first_name' => $GRACE['first'], 'last_name' => $GRACE['last'], 'email' => $GRACE['email'],
    'email_confirmation' => $GRACE['email'], 'phone' => $GRACE['phone'], 'password' => $GRACE['password'], 'password_confirmation' => $GRACE['password'], 'agree_terms' => 1]);
$applicant = App\Models\Applicant::where('email', $GRACE['email'])->first();
step($S, 'She creates an applicant account with the same email as her student login', $applicant && Auth::guard('applicant')->check(), $res->getStatusCode() . ' -> ' . $res->headers->get('Location'));

$start = (string) $send('GET', '/application/create')->getContent();
step($S, "The start page offers \"Bachelor's degree\" and the top-up", str_contains($start, "BACHELOR&#039;S DEGREE") || str_contains($start, "BACHELOR'S DEGREE"));
step($S, "On that page the Bachelor's offers no 2nd or 3rd choice (its own form setting)", (bool) preg_match('#"' . $degreeType->id . '":\{[^}]*"second_choice":false[^}]*"third_choice":false#', $start));
step($S, 'The start page asks "Have you studied at ... before?", with her old programme on offer', str_contains($start, 'name="studied_here_before"') && str_contains($start, 'name="former_matricule"') && str_contains($start, e($HND->title)));
$countBefore = Application::where('applicant_id', optional($applicant)->id)->count();
$clearFlash();
$send('POST', '/application', ['degree_type_id' => $degreeType->id, 'session_id' => $intake->id, 'program' => $bach->id, 'studied_here_before' => 1]);
step($S, 'Answering "Yes" without the programme and year is refused, with the reason', Application::where('applicant_id', optional($applicant)->id)->count() === $countBefore && str_contains($flash(), 'Enter the programme you studied here'), $flash());
$clearFlash();
// A second choice sent anyway is not kept for a degree that does not ask for one.
$res = $send('POST', '/application', ['degree_type_id' => $degreeType->id, 'session_id' => $intake->id, 'program' => $bach->id, 'second_program_choice_id' => $HND->id,
    'studied_here_before' => 1, 'former_programme' => $HND->title, 'former_last_year' => 2026, 'former_matricule' => ' ' . strtolower($hndMatricule) . ' ']);
$application = Application::where('applicant_id', optional($applicant)->id)->latest('id')->first();
step($S, 'Application started for B.Sc. Nursing (Top-up), 2026/2027 (a stray 2nd choice dropped)', $application && (int) $application->program_id === $bach->id && $application->second_program_choice_id === null, $application ? "application {$application->id}, no. {$application->registration_no}" : $flash());
if (!$application) {
    goto finish;
}
step($S, 'Her answer is saved: studied here before, ' . $HND->title . ', 2026, matricule ' . $hndMatricule . ' (cleaned up from lower case)',
    $application->studied_here_before && $application->former_matricule === $hndMatricule && $application->former_last_year === '2026');
$formHtml = (string) $send('GET', "/application/{$application->id}/edit")->getContent();
step($S, 'Her form shows her answer back, and nothing about whether it matched', str_contains($formHtml, 'Studied here before') && str_contains($formHtml, $hndMatricule)
    && !str_contains($formHtml, 'is the matricule of') && !str_contains($formHtml, 'Returning student'));
step($S, "The form is the Bachelor's own: asks for the HND certificate and transcript, no second programme choice",
    str_contains($formHtml, 'HND transcript') && str_contains($formHtml, 'HND or equivalent') && !str_contains($formHtml, 'name="second_program_choice_id"'),
    json_encode(['hnd_transcript' => str_contains($formHtml, 'HND transcript'), 'hnd_qualification' => str_contains($formHtml, 'HND or equivalent'), 'second_choice_shown' => str_contains($formHtml, 'name="second_program_choice_id"')]));

$res = $send('POST', "/application/{$application->id}/save-draft", [
    'first_name' => $GRACE['first'], 'last_name' => $GRACE['last'], 'other_names' => $GRACE['other'], 'gender' => 2, 'dob' => $GRACE['dob'],
    'nationality' => 'Cameroonian', 'country' => 'Cameroon', 'present_province' => 'North West', 'present_district' => 'Ngoketunjia',
    'present_village' => 'Ndop', 'present_address' => 'Bamunka, Ndop', 'phone' => $GRACE['phone'], 'email' => $GRACE['email'],
    'emergency_phone' => '677001122', 'marital_status' => 1,
    'birth_city' => 'Kumbo', 'birth_division' => 'Bui', 'birth_region' => 'North West', 'birth_country' => 'Cameroon',
    'studied_in_english' => 1, 'academic_year' => $intake->title, 'program' => $bach->id,
    'guardians' => [['full_name' => 'Joseph Fon', 'type' => 'father', 'relationship' => 'father', 'occupation' => 'Teacher', 'phone_primary' => '670112233', 'country' => 'Cameroon']],
    'academic_history' => [
        ['qualification_key' => 'hnd', 'certificate_obtained' => 'HND Nursing', 'institution_name' => 'PAX Higher Institute', 'city' => 'Ndop', 'country' => 'Cameroon', 'start_year' => 2025, 'end_year' => 2026],
        ['qualification_key' => 'gce_al', 'certificate_obtained' => 'GCE Advanced Level', 'institution_name' => 'GBHS Kumbo', 'city' => 'Kumbo', 'country' => 'Cameroon', 'start_year' => 2018, 'end_year' => 2020],
    ],
    'declaration_name' => 'Grace Mbuh Fon', 'declaration_signed_date' => date('Y-m-d'), 'agree_terms' => 1,
], ['photo' => $jpg('grace-photo')], true);
step($S, 'Form saved (personal, family, qualifications, programme, declaration)', $res->getStatusCode() === 200 && (json_decode((string) $res->getContent(), true)['success'] ?? false), $res->getStatusCode() . ' ' . substr((string) $res->getContent(), 0, 200));

$application->refresh();
$uploaded = [];
foreach (App\Services\DegreeTypeFormConfig::documents($application->degreeType, $application) as $key => $doc) {
    if (empty($doc['required'])) {
        continue;
    }
    $res = $send('POST', "/application/{$application->id}/documents/$key", [], ['file' => $pdf($key, $doc['label'] ?? $key)], true);
    $uploaded[] = ($doc['label'] ?? $key) . (($res->getStatusCode() === 200 && (json_decode((string) $res->getContent(), true)['ok'] ?? false)) ? '' : ' (FAILED ' . $res->getStatusCode() . ')');
}
$missing = App\Services\ApplicationCompleteness::missingLabels($application->fresh());
step($S, 'Required documents uploaded; nothing outstanding', $missing === [] && !str_contains(implode($uploaded), 'FAILED'), implode('; ', $uploaded) . ($missing ? ' | missing: ' . implode('; ', $missing) : ''));
$facts['documents'] = $uploaded;

$send('GET', "/application/{$application->id}/readiness", [], [], true);
$fee = $application->fresh()->admissionFee;
step($S, "Application fee raised at the Bachelor's own amount: 25,000 FCFA", $fee && (float) $fee->fee_amount === 25000.0, $fee ? number_format($fee->fee_amount) . ' FCFA' : 'no fee');
$res = $send('POST', "/application/{$application->id}/admission-fee/payment/upload", ['payment_date' => date('Y-m-d'),
    'payment_reference' => 'MOMO-GRACE-' . date('His'), 'payment_method' => 6, 'student_note' => 'Paid by MTN MoMo (test)'], ['receipt_file' => $jpg('grace-momo')], true);
$receipt = App\Models\PaymentReceipt::where('applicant_id', $application->id)->latest('id')->first();
step($S, 'She uploads her MTN MoMo receipt', $receipt && $receipt->verification_status === 'pending');
Auth::guard('applicant')->logout();

/* ============ 3. Payment and approvals ============ */
$S = '3 Admission';
Auth::guard('web')->login($admin);
$send('POST', "/admin/payment-verification/fee/{$receipt->id}/approve", ['verification_note' => 'E2E test: MoMo reference checked']);
step($S, 'Bursar approves the receipt; the application submits itself', $application->fresh()->stage === 'submitted' && (int) $fee->fresh()->status === 1, 'stage ' . $application->fresh()->stage);
foreach (['received', 'documents', 'board'] as $stepKey) {
    $send('POST', "/admin/admission/application/{$application->id}/approval/approve", ['step' => $stepKey, 'note' => 'E2E test']);
}
step($S, 'Approvals given: received, documents verified, board', $application->fresh()->hasApproved('board'));
$clearFlash();
$editHtml = (string) $send('GET', "/admin/admission/application/{$application->id}/edit")->getContent();
if (getenv('E2E_SAVE_HTML')) {
    // For screenshots of a page that only exists before admission.
    file_put_contents(getenv('E2E_SAVE_HTML'), $editHtml);
}
$facts['application'] = ['id' => $application->id, 'no' => $application->registration_no];

$convert = ['registration_no' => $application->registration_no, 'batch' => $batch->id, 'program' => $bach->id, 'session' => $intake->id,
    'semester' => $y3[1]->id, 'section' => $section, 'first_name' => $GRACE['first'], 'last_name' => $GRACE['last'], 'email' => $GRACE['email'],
    'phone' => $GRACE['phone'], 'gender' => 2, 'dob' => $GRACE['dob'], 'admission_date' => date('Y-m-d')];
$studentsBefore = Student::count();

if ($MODE === 'baseline') {
    $res = $send('POST', '/admin/admission/application', $convert);
    $message = $flash();
    step($S, 'BASELINE - the page gives no sign that she is already a graduate here', !str_contains($editHtml, 'Returning student') && !str_contains($editHtml, $hndMatricule));
    step($S, 'BASELINE - "Create student record" with her email is refused: "' . (str_contains($message, 'already been taken') ? 'The email has already been taken' : $message) . '"', str_contains($message, 'already been taken') && Student::count() === $studentsBefore, $message);
    $clearFlash();
    $convert['email'] = 'grace.fon.2@example.test';
    $send('POST', '/admin/admission/application', $convert);
    $second = Student::where('registration_no', $application->registration_no)->first();
    step($S, 'BASELINE - typing another email makes a SECOND student record for the same person', $second && $second->id !== $grace->id,
        $second ? "new record {$second->id}, matricule {$second->student_id}; her graduate record {$grace->id} ($hndMatricule) untouched; new GPA starts from zero" : $flash());
    $facts['baseline'] = ['duplicate_matricule' => optional($second)->student_id];
    goto finish;
}

step($S, 'The application page shows her answer, checked: "' . $hndMatricule . ' is the matricule of Grace Fon; their surname and date of birth agree."',
    str_contains($editHtml, 'The applicant says they studied here before') && str_contains(html_entity_decode($editHtml), $hndMatricule . ' is the matricule of Grace Fon; their surname and date of birth agree'));
step($S, 'The applications list marks it "Studied here before"', str_contains((string) $send('GET', '/admin/admission/application?registration_no=' . $application->registration_no)->getContent(), 'Studied here before'));
step($S, 'The application page flags her as a returning student, naming her HND record', str_contains($editHtml, 'Returning student') && str_contains($editHtml, $hndMatricule) && str_contains($editHtml, e($HND->title)));
step($S, '"Create student record" offers to add the programme to her existing record (chosen by default)', (bool) preg_match('#name="admit_as"\s+value="returning"[^>]*checked#', $editHtml)
    && str_contains($editHtml, 'name="returning_student_id" value="' . $grace->id . '"'));

$res = $send('POST', '/admin/admission/application', $convert + ['admit_as' => 'returning', 'returning_student_id' => $grace->id]);
$landing = (string) $send('GET', parse_url((string) $res->headers->get('Location'), PHP_URL_PATH) ?: '/admin/admission/application')->getContent();
$message = $flash() . ' ' . html_entity_decode(strip_tags($landing));
$grace->refresh();
$bachEnroll = StudentEnroll::where('student_id', $grace->id)->where('program_id', $bach->id)->latest('id')->first();
step($S, 'Admitted onto her existing record: no new student was created', Student::count() === $studentsBefore && $bachEnroll !== null, 'students before ' . $studentsBefore . ', after ' . Student::count());
step($S, 'New matricule for the Bachelor\'s, from the 2026 intake: ' . optional($bachEnroll)->matricule, $bachEnroll && preg_match('#^[A-Z]+26MBB\d{3}$#', (string) $bachEnroll->matricule) && $bachEnroll->matricule !== $hndMatricule);
step($S, 'Her record now carries the Bachelor\'s as current programme and matricule; she is active again', (int) $grace->program_id === $bach->id && $grace->student_id === optional($bachEnroll)->matricule && (string) $grace->status === '1' && (int) $grace->batch_id === $batch->id);
step($S, 'The HND keeps its matricule ' . $hndMatricule . ' and stays completed', collect($hndEnrolls)->every(fn ($e) => $e->fresh()->matricule === $hndMatricule && (string) $e->fresh()->status === '2'));
step($S, 'Enrolled in First Semester - Y3, 2026/2027', $bachEnroll && (int) $bachEnroll->semester_id === $y3[1]->id && (int) $bachEnroll->session_id === $intake->id && (string) $bachEnroll->status === '1');
step($S, 'The application is linked to her record', (int) $application->fresh()->student_id === $grace->id && optional($application->fresh()->admittedStudent())->id === $grace->id);
step($S, 'Her password is unchanged and no new login details were emailed', Hash::check($GRACE['password'], $grace->password) && Mail::sent(App\Mail\SendPassword::class)->count() === 0);
step($S, 'Staff are told she keeps the same portal login and the old matricule stays on the HND', str_contains($message, 'same portal login') && str_contains($message, $hndMatricule), str_contains($message, 'same portal login') ? 'shown on the page staff land on' : 'not found on ' . $res->headers->get('Location'));
$fees = App\Models\Fee::where('student_enroll_id', optional($bachEnroll)->id)->with('category')->get();
step($S, 'Application fee (25,000, paid) moved onto the Bachelor\'s enrolment; First Instalment 250,000 raised', $fees->contains(fn ($f) => (int) $f->category_id === 4 && (float) $f->fee_amount === 25000.0 && (int) $f->status === 1)
    && $fees->contains(fn ($f) => (int) $f->category_id === 5 && (float) $f->fee_amount === 250000.0),
    $fees->map(fn ($f) => optional($f->category)->title . ' ' . (int) $f->fee_amount . ' (status ' . $f->status . ')')->implode('; '));
$hndFees = App\Models\Fee::whereIn('student_enroll_id', collect($hndEnrolls)->pluck('id'))->count();
$facts['admission'] = ['bach_enroll' => optional($bachEnroll)->id, 'bach_matricule' => optional($bachEnroll)->matricule,
    'fees' => $fees->map(fn ($f) => ['title' => optional($f->category)->title, 'amount' => (float) $f->fee_amount, 'status' => (int) $f->status, 'due' => (string) $f->due_date])->all()];
$clearFlash();

$editAfter = (string) $send('GET', "/admin/admission/application/{$application->id}/edit")->getContent();
step($S, 'The application now reads "converted", with the new matricule', str_contains($editAfter, 'This application has been converted') && str_contains($editAfter, (string) optional($bachEnroll)->matricule));

// Guard rails, on the same service the screen uses.
$returning = app(App\Services\Admission\ReturningStudent::class);
step($S, 'Refused: admitting her again to the HND she already finished', $returning->blockers($grace->fresh(), $HND->id) !== [], implode(' ', $returning->blockers($grace->fresh(), $HND->id)));
$activeStudent = Student::where('status', 1)->whereHas('studentEnrolls', fn ($q) => $q->where('status', 1)->where('program_id', '!=', $bach->id))->where('id', '!=', $grace->id)->first();
step($S, 'Refused: a student still studying another programme (that is a programme change)', $activeStudent && $returning->blockers($activeStudent, $bach->id) !== [], $activeStudent ? implode(' ', $returning->blockers($activeStudent, $bach->id)) : 'no active student found');

// What the applicant says about studying here before, in the cases that matter.
// Unsaved applications: nothing is written.
$probe = fn (array $attrs) => (new Application())->forceFill($attrs + ['first_name' => $GRACE['first'], 'last_name' => $GRACE['last'], 'dob' => $GRACE['dob'],
    'email' => 'someone.new@example.test', 'phone' => '699000111', 'studied_here_before' => true, 'former_programme' => $HND->title, 'former_last_year' => '2026']);
$a = $probe(['former_matricule' => $hndMatricule]);
$m = $returning->match($a);
step($S, 'New e-mail and phone, old HND matricule: found her by the matricule, confirmed by surname and date of birth', $m && (int) $m['student']->id === $grace->id && $m['reason'] === 'matricule',
    $m ? $m['reason'] : 'no match');
$b = $probe(['former_matricule' => $hndMatricule, 'last_name' => 'Nkeng', 'first_name' => 'Divine', 'dob' => '1999-01-01']);
$claimB = $returning->claim($b);
step($S, 'Someone else giving her matricule: flagged as a mismatch, and her record is not offered', $claimB['status'] === 'mismatch' && !$returning->belongsTo($b, $grace->fresh()));
$c = $probe(['former_matricule' => 'PAX20ZZZ999']);
step($S, 'A matricule nobody ever had: reported as not found', $returning->claim($c)['status'] === 'not_found');
$d = $probe(['former_matricule' => null]);
$md = $returning->match($d);
step($S, 'No matricule, new e-mail and phone: still found by name and date of birth', $returning->claim($d)['status'] === 'none_given'
    && $returning->matches($d)->contains(fn ($x) => (int) $x['student']->id === $grace->id && $x['reason'] === 'name_dob'),
    $md ? $md['reason'] : 'no match');

/* ============ 4. Registrar registers her Year 3 courses ============ */
$S = '4 Courses';
$send('POST', '/admin/student/subject-adddrop', ['student' => $grace->id, 'enrollment_id' => $bachEnroll->id, 'subjects' => $y3s1Courses->subjects()->pluck('subjects.id')->all()]);
step($S, 'Registrar adds the four Year 3 courses on Subject Add/Drop (self-registration closed 16 Nov)', $bachEnroll->subjects()->count() === 4, $bachEnroll->subjects()->pluck('code')->implode(', '));
$ad = (string) $send('GET', '/admin/student/subject-adddrop?student=' . urlencode($grace->student_id))->getContent();
step($S, 'Add/Drop finds her by the new matricule', str_contains($ad, (string) $bachEnroll->matricule));
$clearFlash();
$adOld = $send('GET', '/admin/student/subject-adddrop?student=' . urlencode($hndMatricule));
$adOldHtml = html_entity_decode((string) $adOld->getContent());
step($S, 'Searching the old HND matricule explains it is finished and names her current one (it used to be a server error)', $adOld->getStatusCode() === 200 && str_contains($adOldHtml, 'which is finished') && str_contains($adOldHtml, (string) $bachEnroll->matricule), (string) $adOld->getStatusCode());
$clearFlash();
$profile = (string) $send('GET', "/admin/admission/student/{$grace->id}")->getContent();
step($S, 'Her student record shows both programmes and both matricules', str_contains($profile, (string) $bachEnroll->matricule) && str_contains($profile, $hndMatricule) && str_contains($profile, e($bach->title)) && str_contains($profile, e($HND->title)));
Auth::guard('web')->logout();
$clearFlash();

/* ============ 5. Her portal ============ */
$S = '5 Portal';
$send('POST', '/student/login', ['email' => $GRACE['email'], 'password' => $GRACE['password']]);
step($S, 'She signs in to the student portal with her old email and password', Auth::guard('student')->id() === $grace->id);
// The platform fee gate is online-only on the testbed: excuse her for the session, as for the transfer test.
DB::table('platform_fee_exemptions')->insertOrIgnore(['exemption_type' => 'student', 'student_id' => $grace->id, 'session_id' => $intake->id,
    'reason' => 'E2E test', 'status' => 1, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
$dash = $send('GET', '/student/dashboard');
$dashHtml = (string) $dash->getContent();
step($S, 'Her dashboard opens on the Bachelor\'s: new matricule, First Semester - Y3', $dash->getStatusCode() === 200 && str_contains($dashHtml, (string) $bachEnroll->matricule) && stripos($dashHtml, 'First Semester - Y3') !== false, $dash->getStatusCode() . ' ' . $dash->headers->get('Location'));
step($S, 'The programme switcher also offers her HND (' . $hndMatricule . ')', str_contains($dashHtml, $hndMatricule));
$programmes = (string) $send('GET', '/student/select-program')->getContent();
step($S, "Her programmes page shows the HND as Graduated and the Bachelor's as current", str_contains($programmes, 'Graduated') && str_contains($programmes, $hndMatricule) && str_contains($programmes, (string) $bachEnroll->matricule));
$reg = (string) $send('GET', '/student/course-registration')->getContent();
step($S, 'Course Registration shows her four Year 3 courses', str_contains($reg, 'NUB301') && str_contains($reg, 'NUB304'));
$session->put('selected_enrollment_id', $hndEnrolls[2]->id);
$hndTranscript = (string) $send('GET', '/student/transcript')->getContent();
step($S, 'Switched to the HND, her transcript shows the HND results under ' . $hndMatricule, str_contains($hndTranscript, $hndMatricule) && str_contains($hndTranscript, 'NUS129') && !str_contains($hndTranscript, 'NUB301'));
$session->put('selected_enrollment_id', $bachEnroll->id);
$bachTranscript = (string) $send('GET', '/student/transcript')->getContent();
step($S, 'Back on the Bachelor\'s, its transcript has only the Year 3 courses (no HND results mixed in)', str_contains($bachTranscript, 'NUB301') && !str_contains($bachTranscript, 'NUS129'));
Auth::guard('student')->logout();

/* ============ 6. Records ============ */
$S = '6 Records';
Auth::guard('web')->login($admin);
$printHnd = function (int $enrollId) use ($grace) {
    $request = Request::create('/admin/transcript/marksheet-print/' . $grace->id . '?enrollment_id=' . $enrollId, 'GET', ['enrollment_id' => $enrollId]);
    app()->instance('request', $request);
    view()->share('errors', new Illuminate\Support\ViewErrorBag());

    return app(App\Http\Controllers\Admin\MarksheetController::class)->print($request, $grace->id)->render();
};
$official = $printHnd($hndEnrolls[2]->id);
step($S, 'Official HND transcript prints under ' . $hndMatricule . ' with only HND courses', str_contains($official, $hndMatricule) && !str_contains($official, (string) $bachEnroll->matricule) && str_contains($official, 'NUS129') && !str_contains($official, 'NUB301'));
step($S, "and gives the HND's own intake as its batch (2025), not the Bachelor's", (bool) preg_match('#batch\W{0,200}?2025#i', strip_tags($official)) && !preg_match('#batch\W{0,200}?2026#i', strip_tags($official)));
$officialBach = $printHnd($bachEnroll->id);
step($S, 'Official Bachelor\'s transcript prints under ' . $bachEnroll->matricule . ' with no HND courses', str_contains($officialBach, (string) $bachEnroll->matricule) && !str_contains($officialBach, 'NUS129'));
file_put_contents(sys_get_temp_dir() . '/returning_hnd_transcript.html', $official);
step($S, 'Graduation check: the HND is still complete', ($eligibility->checkEligibility($grace->fresh(), $HND->id)['is_eligible'] ?? false) === true);
step($S, 'Graduation check: the Bachelor\'s is not (nothing passed yet)', ($eligibility->checkEligibility($grace->fresh(), $bach->id)['is_eligible'] ?? true) === false);
Auth::guard('web')->logout();

finish:
$passed = count(array_filter($log, fn ($l) => $l['ok']));
$facts['mode'] = $MODE;
$facts['committed'] = $COMMIT;
if ($COMMIT && $passed === count($log)) {
    DB::commit();
    echo "\n(committed)\n";
} else {
    DB::rollBack();
    echo "\n(rolled back" . ($COMMIT ? ': not every check passed' : '') . ")\n";
}
if ($OUT) {
    file_put_contents($OUT, json_encode(['facts' => $facts, 'log' => $log], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
echo "\n$passed passed, " . (count($log) - $passed) . " failed\n";
exit(count($log) - $passed > 0 ? 1 : 0);
