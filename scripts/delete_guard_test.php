<?php

/**
 * Nothing that holds the school's records can be deleted, and what holds nothing still can.
 *
 * 1. The database's own cascades are read: each one whose parent has a delete action must be
 *    guarded (DeleteGuard::RECORDS), declared as set-up (DeleteGuard::SETUP) or listed below with
 *    the reason. A new table that is in none of them fails here.
 * 2. Real delete requests are sent. Everything is rolled back.
 *
 * Run on a testbed: php scripts/delete_guard_test.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Illuminate\Http\Request::create('http://localhost/'));
$kernel->bootstrap();

use App\Models;
use App\Services\DeleteGuard;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

config(['session.driver' => 'array', 'mail.default' => 'array']);
$app->bind(App\Http\Middleware\VerifyCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$host = parse_url((string) config('app.url'));
$base = ($host['scheme'] ?? 'http') . '://' . (getenv('H') ?: ($host['host'] ?? 'localhost'));

$ok = 0; $bad = 0;
$check = function (string $what, bool $pass, string $why = '') use (&$ok, &$bad) { $pass ? $ok++ : $bad++; echo $pass ? '  ok   ' : '  FAIL ', $what, $pass || $why === '' ? '' : "\n         " . $why, "\n"; };
$boss = User::where('is_admin', 1)->where('status', 1)->firstOrFail();
$delete = function (string $url) use ($kernel, $base, $boss) {
    auth()->guard('web')->setUser(User::find($boss->id));
    app('session')->forget('refused');
    $kernel->handle(Request::create($base . parse_url($url, PHP_URL_PATH), 'DELETE'));

    return (string) app('session')->get('refused');
};

echo "Every cascade is accounted for\n";
$guarded = [];
foreach (DeleteGuard::RECORDS as $class => $rules) {
    $check("$class exists", class_exists($class));
    $parent = (new $class)->getTable();
    foreach ($rules as $r) {
        if (!Schema::hasColumn($r[0], $r[1])) { $check("$r[0].$r[1] exists", false); }
        $guarded[$parent][] = $r[0] . '.' . $r[1];
    }
}
// Parents handled elsewhere, or never deleted from a screen.
$elsewhere = [
    'programs', 'sessions', 'semesters', 'sections',                    // AcademicDependencyGuard
    'students', 'users', 'student_enrolls',                             // DeleteGuard's own lists; enrolments go with an empty student
    'roles', 'permissions', 'fiscal_years', 'budgets', 'payment_accounts', 'fixed_assets', 'journal_entries', 'recurring_journal_entries',
    'chart_of_accounts', 'payment_plans', 'fees', 'fees_masters',       // each refuses in its own action
    'payrolls', 'subject_markings', 'subject_marking_exam_states', 'exams', 'exam_publishing_states', 'class_sessions', 'class_session_alerts',
    'applications', 'application_board_reviews', 'student_credits', 'multi_payments', 'payment_plan_installments', 'payment_plan_agreements',
    'resit_requests', 'senate_deliberations', 'marks_deadlines', 'bank_reconciliations', 'library_members', 'documents',
    'mailbox_threads', 'mailbox_messages', 'mailbox_offices',
    'enroll_subjects', 'fees_discounts', 'fees_fines', 'program_semester_fees', 'provinces', 'languages', 'e_books',  // set-up, or reading lists
];
$cascades = DB::select("select k.REFERENCED_TABLE_NAME p, k.TABLE_NAME c, k.COLUMN_NAME col from information_schema.KEY_COLUMN_USAGE k
    join information_schema.REFERENTIAL_CONSTRAINTS r on r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA and r.CONSTRAINT_NAME=k.CONSTRAINT_NAME and r.TABLE_NAME=k.TABLE_NAME
    where k.TABLE_SCHEMA=database() and k.REFERENCED_TABLE_NAME is not null and r.DELETE_RULE='CASCADE'");
$open = [];
foreach ($cascades as $x) {
    if (in_array($x->p, $elsewhere, true) || in_array($x->c, DeleteGuard::SETUP, true) || in_array("$x->c.$x->col", $guarded[$x->p] ?? [], true)) { continue; }
    $open[] = "$x->p -> $x->c.$x->col";
}
$check(count($cascades) . ' cascades read, none open', $open === [], implode(', ', $open));

DB::beginTransaction();
try {
    echo "What holds records stays\n";
    $subject = Models\Subject::findOrFail(DB::table('subject_markings')->value('subject_id'));
    $marks = DB::table('subject_markings')->where('subject_id', $subject->id)->count();
    $links = $subject->programs()->count();
    $said = $delete(route('admin.subject.destroy', $subject->id));
    $check("a course with $marks marks is refused, with the number", str_contains($said, number_format($marks) . ' ' . ($marks === 1 ? 'mark' : 'marks')), $said);
    $check('it says what to do instead', str_contains($said, 'Inactive'), $said);
    $check('course, marks and programmes are all still there', Models\Subject::whereKey($subject->id)->exists()
        && DB::table('subject_markings')->where('subject_id', $subject->id)->count() === $marks && $subject->programs()->count() === $links);
    echo "         $said\n";

    foreach ([
        ['faculty', Models\Faculty::class, 'programs', 'faculty_id'], ['fees-category', Models\FeesCategory::class, 'fees', 'category_id'],
        ['income-category', Models\IncomeCategory::class, 'incomes', 'category_id'], ['expense-category', Models\ExpenseCategory::class, 'expenses', 'category_id'],
        ['exam-type', Models\ExamType::class, 'exams', 'exam_type_id'], ['department', Models\Department::class, 'users', 'department_id'],
        ['designation', Models\Designation::class, 'users', 'designation_id'],
    ] as [$route, $class, $table, $column]) {
        $id = DB::table($table)->whereNotNull($column)->whereIn($column, (new $class)->newQuery()->select('id'))->value($column);
        if (!$id) { echo "  --   no $route in use here\n"; continue; }
        $was = DB::table($table)->where($column, $id)->count();
        $said = $delete(route("admin.$route.destroy", $id));
        $check("$route in use is refused", $said !== '' && $class::whereKey($id)->exists() && DB::table($table)->where($column, $id)->count() === $was, $said);
    }

    $student = Models\Student::findOrFail(DB::table('payment_receipts')->whereNotNull('student_id')->value('student_id'));
    $said = $delete(route('admin.student.destroy', $student->id));
    $check('a student with receipts is refused', str_contains($said, 'receipt') && Models\Student::whereKey($student->id)->exists(), $said);
    echo "         $said\n";

    $teacher = User::where('is_admin', '!=', 1)->findOrFail(DB::table('class_routines')->whereIn('teacher_id', User::where('is_admin', '!=', 1)->select('id'))->value('teacher_id'));
    $roles = $teacher->roles()->count();
    $said = $delete(route('admin.user.destroy', $teacher->id));
    $check('a lecturer with classes is refused, roles untouched', str_contains($said, 'timetable') && $teacher->roles()->count() === $roles, $said);
    $said = $delete(route('admin.user.destroy', $boss->id));
    $check('nobody deletes a Super Admin', $said !== '' && User::whereKey($boss->id)->exists(), $said);

    echo "What holds nothing can go\n";
    $new = Models\Subject::create(['title' => 'Delete guard test', 'code' => 'DGT999', 'credit_hour' => 1, 'subject_type' => 1, 'class_type' => 1, 'total_marks' => 100, 'passing_marks' => 50, 'status' => 1]);
    $new->programs()->attach(DB::table('programs')->value('id'));
    $said = $delete(route('admin.subject.destroy', $new->id));
    $check('a course nobody used is deleted, its programme links with it', $said === '' && !Models\Subject::whereKey($new->id)->exists()
        && !DB::table('program_subject')->where('subject_id', $new->id)->exists(), $said);
    $cat = Models\ExpenseCategory::create(['title' => 'Delete guard test', 'slug' => 'delete-guard-test', 'status' => 1]);
    $said = $delete(route('admin.expense-category.destroy', $cat->id));
    $check('an unused expense category is deleted', $said === '' && !Models\ExpenseCategory::whereKey($cat->id)->exists(), $said);

    // A student registered by mistake: enrolled, billed, nothing else.
    $like = Models\StudentEnroll::latest('id')->first();
    $copy = Models\Student::find($like->student_id)->replicate(['student_id', 'email', 'registration_no']);
    $copy->forceFill(['student_id' => 'DGT-1', 'email' => 'dgt1@example.test', 'registration_no' => 'DGT-1', 'photo' => null, 'signature' => null])->save();
    $enroll = Models\StudentEnroll::create(['student_id' => $copy->id, 'program_id' => $like->program_id, 'session_id' => $like->session_id,
        'semester_id' => $like->semester_id, 'section_id' => $like->section_id, 'status' => 1, 'created_by' => $boss->id]);
    $fee = Models\Fee::create(['student_enroll_id' => $enroll->id, 'category_id' => DB::table('fees_categories')->value('id'), 'fee_amount' => 1000,
        'fine_amount' => 0, 'discount_amount' => 0, 'paid_amount' => 0, 'assign_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'status' => 0]);
    $said = $delete(route('admin.student.destroy', $copy->id));
    $check('a student with an unpaid fee is refused, and told to cancel it', str_contains($said, '1 unpaid fee') && str_contains($said, 'cancel'), $said);
    $fee->update(['status' => 3]);
    $said = $delete(route('admin.student.destroy', $copy->id));
    $check('once cancelled, the student goes and leaves no fee behind', $said === '' && !Models\Student::whereKey($copy->id)->exists() && !Models\Fee::whereKey($fee->id)->exists(), $said);
} finally {
    DB::rollBack();
}

echo "\n$ok ok, $bad failed\n";
exit($bad ? 1 : 0);
