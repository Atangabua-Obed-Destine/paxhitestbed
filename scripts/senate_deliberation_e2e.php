<?php
/**
 * End to end: the senate's path from results to publishing.
 *
 *   A. The results preview grades each result as the transcript does
 *      (the stored total, rounded) and gives the transcript's GPA.
 *   B. A stored result that has fallen behind its exams or attendance is
 *      flagged; "Review and recalculate" lists it first and saves only the
 *      results the office ticked.
 *   C. Generating standings leaves out students with a course still without a
 *      result, and says who they are.
 *   D. A meeting is numbered by year and semester; its programmes and their
 *      figures follow the standings while it is open.
 *   E. Per-student decisions for flagged students: saved, logged, cleared,
 *      no "repeat", printed on the PDF, locked once the meeting is completed.
 *   F. Final exam results publish only after the senate approved the
 *      programme for that semester.
 *   G. Attendance recorded later recalculates a result still waiting to be
 *      published, never a published one.
 *
 * Runs on last year's First Semester. Everything is rolled back.
 * On a server that sends staff pages to their own host, pass it:
 *   php scripts/senate_deliberation_e2e.php https://staff.paxhi.org
 */

chdir(__DIR__ . '/../public');
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Admin\SenateDeliberationController;
use App\Models\AcademicStanding;
use App\Models\ExamPublishingState;
use App\Models\Grade;
use App\Models\Program;
use App\Models\SenateDeliberation;
use App\Models\SenateDeliberationLog;
use App\Models\SenateStudentDecision;
use App\Models\StudentAttendance;
use App\Models\StudentEnroll;
use App\Models\SubjectMarking;
use App\Observers\StudentAttendanceObserver;
use App\Services\Academic\ProgrammeResults;
use App\Services\ExamMarksSyncService;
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

$host = rtrim($argv[1] ?? '', '/');
$session = app('session.store');
$session->start();
$send = function (string $method, string $uri, array $params = [], bool $json = false) use ($kernel, $session, $host) {
    app('flasher.storage_manager')->clear();
    if ($method !== 'GET') {
        $params['_token'] = $session->token();
    }
    $request = Request::create($host . $uri, $method, $params);
    if ($json) {
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }
    $request->setLaravelSession($session);
    $res = $kernel->handle($request);
    $kernel->terminate($request, $res);

    return $res;
};
// What Flasher queued during the request, as "type: text".
$flashes = function () {
    return collect(app('flasher.storage_manager')->all())->map(fn ($e) => $e->getNotification()->getType() . ': ' . $e->getNotification()->getMessage())->values()->all();
};
$flashText = fn () => implode(' | ', $flashes());
$page = fn ($res) => html_entity_decode((string) $res->getContent(), ENT_QUOTES);
$body = fn ($res) => json_decode((string) $res->getContent(), true) ?: [];

$tables = ['subject_markings', 'academic_standings', 'senate_deliberations', 'senate_deliberation_programs', 'senate_student_decisions', 'senate_deliberation_logs', 'exam_publishing_states', 'student_attendances'];
$before = [];
foreach ($tables as $t) {
    $before[$t] = DB::table($t)->count();
}
$sumBefore = (float) DB::table('subject_markings')->sum('total_marks');

$sessionId = 2;
$semesterId = 1;

DB::beginTransaction();
try {
    $admin = User::role('Super Admin')->first();
    Auth::guard('web')->login($admin);
    $grades = Grade::where('status', '1')->orderBy('min_mark', 'desc')->get();
    $gradeOf = fn ($t) => optional($grades->first(fn ($g) => round((float) $t) >= (float) $g->min_mark && round((float) $t) <= (float) $g->max_mark));
    $controller = app(SenateDeliberationController::class);
    $matrix = function (Program $program) use ($controller, $sessionId, $semesterId, $grades) {
        $m = new ReflectionMethod($controller, 'programMatrix');
        $m->setAccessible(true);
        return $m->invoke($controller, $program, $sessionId, $semesterId, $grades);
    };

    // a programme with results that semester
    $programId = SubjectMarking::join('student_enrolls', 'student_enrolls.id', '=', 'subject_markings.student_enroll_id')
        ->where('student_enrolls.session_id', $sessionId)->where('student_enrolls.semester_id', $semesterId)
        ->whereIn('student_enrolls.status', [1, 2])
        ->select('student_enrolls.program_id', DB::raw('COUNT(*) c'))->groupBy('student_enrolls.program_id')
        ->orderByDesc('c')->value('student_enrolls.program_id');
    $program = Program::find($programId);
    step('setup', 'a programme with last year\'s First Semester results', (bool) $program, optional($program)->title ?? '-');

    /* ── A. Preview = transcript ─────────────────────────────────────────── */
    $res = $send('GET', "/admin/exam/senate-deliberation/results-preview?session=$sessionId&semester=$semesterId");
    step('A', 'the results preview opens', $res->getStatusCode() === 200, (string) $res->getStatusCode());
    step('A', 'it says the figures are the stored results, rounded as on the transcript', str_contains($page($res), 'rounded'));

    $mx = $matrix($program);
    $cells = 0;
    $gradeWrong = [];
    $passWrong = [];
    foreach ($mx['students'] as $row) {
        foreach ($row['courses'] ?? [] as $sid => $cell) {
            if (!in_array($cell['status'] ?? '', ['P', 'F'], true)) continue;
            $cells++;
            $stored = (float) SubjectMarking::where('student_enroll_id', $row['enroll_id'])->where('subject_id', $cell['subject_id'] ?? $sid)->value('total_marks');
            if (($cell['grade'] ?? null) !== ($gradeOf($stored)->title ?? '-')) $gradeWrong[] = $row['matricule'] . ':' . $stored . '=' . ($cell['grade'] ?? '?');
            $passMark = (float) (\App\Models\Subject::find($cell['subject_id'] ?? $sid)->passing_marks ?: 50);
            if ((($cell['status'] ?? '') === 'P') !== (round($stored) >= $passMark)) $passWrong[] = $row['matricule'] . ':' . $stored;
        }
    }
    step('A', 'every result is graded from its stored total, rounded', $cells > 0 && !$gradeWrong, "$cells results" . ($gradeWrong ? ' wrong: ' . implode(', ', array_slice($gradeWrong, 0, 5)) : ''));
    step('A', 'pass / fail follows the rounded total and the course pass mark', $cells > 0 && !$passWrong, $passWrong ? implode(', ', array_slice($passWrong, 0, 5)) : '');

    $gpaWrong = [];
    $results = app(ProgrammeResults::class);
    foreach ($mx['students'] as $row) {
        if (($row['summary']['courses_incomplete'] ?? 0) > 0) continue;
        $t = $results->semesterGpa(StudentEnroll::find($row['enroll_id']));
        $p = $row['summary']['gpa'] ?? null;
        if ($t !== null && abs((float) $t - (float) $p) > 0.005) $gpaWrong[] = $row['matricule'] . " $p≠$t";
    }
    step('A', 'each student\'s GPA is the transcript\'s', !$gpaWrong, count($mx['students']) . ' students' . ($gpaWrong ? ' wrong: ' . implode(', ', array_slice($gpaWrong, 0, 5)) : ''));

    /* ── B. Out of date + recalculate ────────────────────────────────────── */
    $target = SubjectMarking::whereIn('student_enroll_id', collect($mx['students'])->pluck('enroll_id'))
        ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', SubjectMarking::SOURCE_MIGRATED))
        ->get()->first(fn ($m) => ($c = ExamMarksSyncService::compute($m->student_enroll_id, $m->subject_id, $m)) && abs($c['total_marks'] - (float) $m->total_marks) < 0.01 && $c['total_marks'] < 90);
    step('B', 'a result that matches its exams and attendance', (bool) $target, $target ? "#{$target->id} {$target->total_marks}" : '');
    $true = (float) $target->total_marks;
    DB::table('subject_markings')->where('id', $target->id)->update(['total_marks' => $true + 7]);
    $other = SubjectMarking::whereIn('student_enroll_id', collect($mx['students'])->pluck('enroll_id'))
        ->where('id', '!=', $target->id)
        ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', SubjectMarking::SOURCE_MIGRATED))
        ->get()->first(fn ($m) => ($c = ExamMarksSyncService::compute($m->student_enroll_id, $m->subject_id, $m)) && abs($c['total_marks'] - (float) $m->total_marks) < 0.01);
    $otherTrue = (float) $other->total_marks;
    DB::table('subject_markings')->where('id', $other->id)->update(['total_marks' => $otherTrue + 5]);

    $mx2 = $matrix($program);
    $flag = collect($mx2['students'])->firstWhere('enroll_id', $target->student_enroll_id);
    $tcell = collect($flag['courses'] ?? [])->first(fn ($c, $k) => ($c['subject_id'] ?? $k) == $target->subject_id);
    step('B', 'the preview shows the stored total and flags it out of date', $tcell && !empty($tcell['out_of_date']) && abs((float) $tcell['stored_total'] - ($true + 7)) < 0.01, json_encode(['total' => $tcell['stored_total'] ?? null, 'recalc' => $tcell['recalculated_total'] ?? null]));

    $res = $send('POST', '/admin/exam/senate-deliberation/results-preview/recalculate', ['session' => $sessionId, 'semester' => $semesterId], true);
    $changes = collect($body($res)['changes'] ?? []);
    $row = $changes->firstWhere('id', $target->id);
    step('B', 'the review lists both results with what they would become', $row && $changes->firstWhere('id', $other->id) && abs($row['to'] - $true) < 0.01, $row ? "{$row['from']} → {$row['to']}" : (string) $res->getStatusCode());
    step('B', 'the review saved nothing', abs((float) SubjectMarking::find($target->id)->total_marks - ($true + 7)) < 0.01);

    $res = $send('POST', '/admin/exam/senate-deliberation/results-preview/recalculate', ['session' => $sessionId, 'semester' => $semesterId, 'confirm' => 1, 'ids' => [$target->id]]);
    step('B', 'saving recalculates the ticked result', abs((float) SubjectMarking::find($target->id)->total_marks - $true) < 0.01, (string) SubjectMarking::find($target->id)->total_marks);
    step('B', 'the result left unticked is untouched', abs((float) SubjectMarking::find($other->id)->total_marks - ($otherTrue + 5)) < 0.01);
    step('B', 'the office is told how many were recalculated', str_contains($flashText(), 'success'), $flashText());
    DB::table('subject_markings')->where('id', $other->id)->update(['total_marks' => $otherTrue]);

    /* ── C. Standings leave out incomplete students ─────────────────────── */
    $victim = collect($mx['students'])->first(fn ($r) => ($r['summary']['courses_incomplete'] ?? 0) === 0 && count(array_filter($r['courses'] ?? [], fn ($c) => in_array($c['status'] ?? '', ['P', 'F']))) >= 2);
    $dropped = SubjectMarking::where('student_enroll_id', $victim['enroll_id'])->first();
    DB::table('exams')->where('student_enroll_id', $victim['enroll_id'])->where('subject_id', $dropped->subject_id)->delete();
    DB::table('subject_markings')->where('id', $dropped->id)->delete();
    $res = $send('POST', '/admin/exam/senate-deliberation/classify', ['session' => $sessionId, 'semester' => $semesterId]);
    $standings = AcademicStanding::where('session_id', $sessionId)->where('semester_id', $semesterId)->get();
    step('C', 'standings are generated', $standings->count() > 0, $standings->count() . ' students');
    step('C', 'a student with a course still without a result is left out', !$standings->contains('student_enroll_id', $victim['enroll_id']), $victim['matricule']);
    step('C', '... and named in the message', str_contains($flashText(), $victim['matricule']), $flashText());
    $st = $standings->firstWhere('program_id', $program->id);
    $t = $st ? $results->semesterGpa(StudentEnroll::find($st->student_enroll_id)) : null;
    step('C', 'a standing carries the transcript GPA', $st && $t !== null && abs((float) $st->gpa - $t) < 0.005, $st ? "{$st->gpa} / $t" : '');

    /* ── D. Meeting ──────────────────────────────────────────────────────── */
    $res = $send('POST', '/admin/exam/senate-deliberation/store', ['session_id' => $sessionId, 'semester_id' => $semesterId, 'meeting_date' => '2026-12-12', 'venue' => 'Senate Hall', 'chairperson' => 'Chair', 'registrar' => 'Registrar']);
    $d = SenateDeliberation::latest('id')->first();
    step('D', 'the meeting is created', $d && $d->session_id == $sessionId && $d->semester_id == $semesterId, $flashText());
    step('D', 'its number names the year and semester', (bool) preg_match('~^SEN/\d{4}-\d{4}/Y\dS\d/\d{3}$~', (string) $d->meeting_number), (string) $d->meeting_number);
    $pd = $d->programs()->where('program_id', $program->id)->first();
    $progStand = $standings->where('program_id', $program->id);
    step('D', 'the programme\'s figures come from its standings', $pd && (int) $pd->total_students === $progStand->count() && (int) $pd->total_passed === $progStand->where('courses_failed', 0)->count(), $pd ? "{$pd->total_students} students, {$pd->total_passed} passed all" : 'no row');
    $res = $send('GET', "/admin/exam/senate-deliberation/{$d->id}");
    step('D', 'the meeting page opens', $res->getStatusCode() === 200, (string) $res->getStatusCode());
    step('D', 'it says approval opens publishing of Final results', str_contains($page($res), 'can be published once its decision here is Approved'));

    /* ── E. Student decisions ───────────────────────────────────────────── */
    $flagged = AcademicStanding::where('session_id', $sessionId)->where('semester_id', $semesterId)->flagged()->get();
    if ($flagged->isEmpty()) {
        // make one so the section has something to decide
        $s0 = $standings->first();
        $s0->update(['standing' => AcademicStanding::STANDING_PROBATION]);
        $flagged = collect([$s0->fresh()]);
    }
    $f1 = $flagged->first();
    $html = $page($send('GET', "/admin/exam/senate-deliberation/{$d->id}"));
    step('E', 'flagged students are listed for a decision', str_contains($html, 'id="student-decisions"') && str_contains($html, "decisions[{$f1->student_enroll_id}][decision]"), $flagged->count() . ' flagged');
    step('E', 'there is no "repeat" option', !preg_match('~<option value="repeat~i', $html));

    $res = $send('POST', "/admin/exam/senate-deliberation/{$d->id}/student-decisions", ['decisions' => [$f1->student_enroll_id => ['decision' => 'repeat']]]);
    step('E', '"repeat" is refused', SenateStudentDecision::count() === $before['senate_student_decisions'] && $session->has('errors'));
    $session->forget('errors');

    $res = $send('POST', "/admin/exam/senate-deliberation/{$d->id}/student-decisions", ['decisions' => [$f1->student_enroll_id => ['decision' => SenateStudentDecision::CONTINUE, 'note' => 'Carry over failed courses']]]);
    $rec = SenateStudentDecision::where('senate_deliberation_id', $d->id)->where('student_enroll_id', $f1->student_enroll_id)->first();
    step('E', 'a decision is saved with the student\'s standing and GPA', $rec && $rec->decision === 'continue' && $rec->standing === $f1->standing && abs((float) $rec->gpa - (float) $f1->gpa) < 0.005 && $rec->decided_by == $admin->id);
    step('E', '... the office is told', str_contains($flashText(), 'Student decisions saved'), $flashText());
    step('E', '... and it is in the meeting\'s log', SenateDeliberationLog::where('senate_deliberation_id', $d->id)->where('action', SenateDeliberationLog::ACTION_STUDENT_DECIDED)->exists());
    $html = $page($send('GET', "/admin/exam/senate-deliberation/{$d->id}"));
    step('E', 'the page shows the decision', (bool) preg_match('~<option value="continue"\s+selected~', $html) && str_contains($html, 'Carry over failed courses'));

    $outsider = StudentEnroll::where('session_id', $sessionId)->where('semester_id', $semesterId)->whereNotIn('id', AcademicStanding::where('session_id', $sessionId)->where('semester_id', $semesterId)->pluck('student_enroll_id'))->value('id');
    if ($outsider) {
        $send('POST', "/admin/exam/senate-deliberation/{$d->id}/student-decisions", ['decisions' => [$outsider => ['decision' => 'dismissed']]]);
        step('E', 'a student without a standing this semester cannot be given a decision', !SenateStudentDecision::where('student_enroll_id', $outsider)->exists());
    }

    $res = $send('POST', '/admin/exam/senate-deliberation/export-pdf', ['deliberation_id' => $d->id]);
    step('E', 'the senate report PDF is produced', $res->getStatusCode() === 200 && str_contains((string) $res->headers->get('content-disposition'), '.pdf'), (string) $res->getStatusCode());
    $pdfHtml = view('admin.senate-deliberation.exports.senate-report-pdf', [
        'deliberation' => $d->fresh(['session', 'semester', 'creator', 'programs.program.faculty', 'signatures']),
        'standingCounts' => [], 'programsByFaculty' => collect(), 'overallStats' => ['total_students' => 0, 'avg_gpa' => 0, 'highest_gpa' => 0, 'lowest_gpa' => 0],
        'flaggedStudents' => AcademicStanding::where('id', $f1->id)->with(['student', 'program', 'enrollment'])->get(),
        'studentDecisions' => SenateStudentDecision::where('senate_deliberation_id', $d->id)->get()->keyBy('student_enroll_id'),
        'standingLabels' => AcademicStanding::standingLabels(), 'decisionLabels' => SenateDeliberation::decisionLabels(),
    ])->render();
    step('E', 'the report prints the senate decision for the student', str_contains($pdfHtml, 'Continues, carrying over failed courses') && str_contains($pdfHtml, 'Carry over failed courses'));

    $send('POST', "/admin/exam/senate-deliberation/{$d->id}/student-decisions", ['decisions' => [$f1->student_enroll_id => ['decision' => '', 'note' => '']]]);
    step('E', 'choosing "Not decided yet" clears it', !SenateStudentDecision::where('senate_deliberation_id', $d->id)->where('student_enroll_id', $f1->student_enroll_id)->exists());
    step('E', '... logged as cleared', str_contains((string) SenateDeliberationLog::where('senate_deliberation_id', $d->id)->where('action', SenateDeliberationLog::ACTION_STUDENT_DECIDED)->latest('id')->value('description'), 'cleared'));

    /* ── F. Publishing gate ─────────────────────────────────────────────── */
    $finalState = ExamPublishingState::where('session_id', $sessionId)->where('semester_id', $semesterId)->where('program_id', $program->id)
        ->whereHas('examType', fn ($q) => $q->where('is_final', 1))
        ->get()->first(fn ($s) => app(\App\Services\Academic\ResultsWaiting::class)->caPublished($s->program_id, $s->session_id, $s->semester_id, $s->section_id, $s->subject_id));
    if (!$finalState) {
        step('F', 'a Final exam course of the programme with its CA published', false);
    } else {
        DB::table('senate_deliberation_programs')->join('senate_deliberations', 'senate_deliberations.id', '=', 'senate_deliberation_programs.senate_deliberation_id')
            ->where('senate_deliberations.session_id', $sessionId)->where('senate_deliberations.semester_id', $semesterId)
            ->where('senate_deliberation_programs.program_id', $program->id)->update(['senate_deliberation_programs.decision' => 'pending']);
        DB::table('exam_publishing_states')->where('id', $finalState->id)->update(['workflow_state' => ExamPublishingState::STATE_APPROVED]);
        $res = $send('POST', "/admin/exam/exam-publishing/{$finalState->id}/transition", ['state' => 'published']);
        step('F', 'without the senate\'s approval Final results do not publish', ExamPublishingState::find($finalState->id)->workflow_state === ExamPublishingState::STATE_APPROVED, $flashText());
        step('F', '... and the office is told why', str_contains($flashText(), 'once the senate has approved'));

        $res = $send('POST', '/admin/exam/exam-publishing/bulk-transition', ['state' => 'published', 'subject_ids' => [$finalState->subject_id], 'program_id' => $finalState->program_id, 'session_id' => $finalState->session_id, 'semester_id' => $finalState->semester_id, 'section_id' => $finalState->section_id, 'exam_type_id' => $finalState->exam_type_id]);
        step('F', 'the bulk publish is held back too', ExamPublishingState::find($finalState->id)->workflow_state === ExamPublishingState::STATE_APPROVED, $flashText());

        // the Subject Marking screen publishes a student's whole result
        $sm = SubjectMarking::whereIn('student_enroll_id', collect($mx['students'])->pluck('enroll_id'))->where('subject_id', $finalState->subject_id)->first();
        $svc = app(\App\Services\Assessment\SubjectMarkingWorkflowService::class);
        $blocked = null;
        if ($sm) {
            DB::table('subject_markings')->where('id', $sm->id)->update(['workflow_state' => SubjectMarking::STATE_APPROVED]);
            try { $svc->transition($sm->fresh(), 'published'); $blocked = false; } catch (\Illuminate\Validation\ValidationException $e) { $blocked = str_contains($e->getMessage(), 'senate'); }
        }
        step('F', 'the Subject Marking screen cannot publish it either', $blocked === true && SubjectMarking::find($sm->id)->workflow_state === SubjectMarking::STATE_APPROVED);
        $caOnly = SubjectMarking::whereIn('student_enroll_id', collect($mx['students'])->pluck('enroll_id'))->get()
            ->first(fn ($m) => !\App\Models\Exam::where('student_enroll_id', $m->student_enroll_id)->where('subject_id', $m->subject_id)->whereHas('type', fn ($q) => $q->where('is_final', 1))->exists()
                && !DB::table('subject_marking_exam_states')->join('exam_types', 'exam_types.id', '=', 'subject_marking_exam_states.exam_type_id')->where('subject_marking_id', $m->id)->where('exam_types.is_final', 1)->exists());
        if ($caOnly) {
            DB::table('subject_markings')->where('id', $caOnly->id)->update(['workflow_state' => SubjectMarking::STATE_APPROVED]);
            $ok = true;
            try { $svc->transition($caOnly->fresh(), 'published'); } catch (\Throwable $e) { $ok = false; }
            step('F', 'a course with no Final exam still publishes without the senate', $ok && SubjectMarking::find($caOnly->id)->workflow_state === SubjectMarking::STATE_PUBLISHED);
        }

        $pd = $d->programs()->where('program_id', $program->id)->first();
        $send('POST', "/admin/exam/senate-deliberation/{$d->id}/program-decision", ['program_deliberation_id' => $pd->id, 'decision' => 'approved_with_conditions', 'remarks' => 'Approved']);
        step('F', 'the senate approves the programme', SenateDeliberation::approvedFor($program->id, $sessionId, $semesterId), $flashText());
        $res = $send('POST', "/admin/exam/exam-publishing/{$finalState->id}/transition", ['state' => 'published']);
        if (($asks = $res->original ?? null) instanceof Illuminate\View\View && ($asked = $asks->getData()['review'] ?? null)) { // students without a mark: the page asks first (see unfilled_marks_test)
            $send('POST', "/admin/exam/exam-publishing/{$finalState->id}/transition", ['state' => 'published', 'unfilled_ok' => $asked['sign'], 'unfilled_reason' => 'marks still awaited']);
        }
        step('F', 'now the Final results publish', ExamPublishingState::find($finalState->id)->workflow_state === ExamPublishingState::STATE_PUBLISHED, $flashText());
        if ($sm) {
            DB::table('subject_markings')->where('id', $sm->id)->update(['workflow_state' => SubjectMarking::STATE_APPROVED]);
            $ok = true;
            try { $svc->transition($sm->fresh(), 'published'); } catch (\Throwable $e) { $ok = false; }
            step('F', '... and so does the Subject Marking screen', $ok && SubjectMarking::find($sm->id)->workflow_state === SubjectMarking::STATE_PUBLISHED);
        }
    }

    /* ── G. Attendance follows into results ─────────────────────────────── */
    $res0 = SubjectMarking::whereIn('student_enroll_id', collect($mx['students'])->pluck('enroll_id'))
        ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', SubjectMarking::SOURCE_MIGRATED))
        ->get()->first(function ($m) {
            $c = ExamMarksSyncService::compute($m->student_enroll_id, $m->subject_id, $m);
            return $c && abs($c['total_marks'] - (float) $m->total_marks) < 0.01
                && StudentAttendance::where('student_enroll_id', $m->student_enroll_id)->where('subject_id', $m->subject_id)->where('attendance', 2)->exists();
        });
    if (!$res0) {
        step('G', 'a result with an absence on its register', false);
    } else {
        StudentAttendanceObserver::flush();
        DB::table('subject_markings')->where('id', $res0->id)->update(['workflow_state' => SubjectMarking::STATE_DRAFT]);
        $was = (float) $res0->total_marks;
        $abs = StudentAttendance::where('student_enroll_id', $res0->student_enroll_id)->where('subject_id', $res0->subject_id)->where('attendance', 2)->first();
        $abs->update(['attendance' => 1]);
        $n = StudentAttendanceObserver::flush();
        $now = (float) SubjectMarking::find($res0->id)->total_marks;
        step('G', 'an absence corrected to present raises a result not yet published', $n === 1 && $now > $was, "$was → $now");

        DB::table('subject_markings')->where('id', $res0->id)->update(['workflow_state' => SubjectMarking::STATE_PUBLISHED, 'total_marks' => $was]);
        $abs->update(['attendance' => 2]);
        $abs->update(['attendance' => 1]);
        $n = StudentAttendanceObserver::flush();
        step('G', 'a published result is never changed behind the students\' backs', $n === 0 && abs((float) SubjectMarking::find($res0->id)->total_marks - $was) < 0.01);
        $mx3 = $matrix(Program::find(StudentEnroll::find($res0->student_enroll_id)->program_id));
        $c3 = collect(collect($mx3['students'])->firstWhere('enroll_id', $res0->student_enroll_id)['courses'] ?? [])->first(fn ($c, $k) => ($c['subject_id'] ?? $k) == $res0->subject_id);
        step('G', '... the preview flags it for the office to recalculate instead', !empty($c3['out_of_date']));
    }

    /* ── H. Completed meeting locks decisions ───────────────────────────── */
    $send('PUT', "/admin/exam/senate-deliberation/{$d->id}", ['status' => 'completed', 'overall_decision' => 'approved']);
    $send('POST', "/admin/exam/senate-deliberation/{$d->id}/student-decisions", ['decisions' => [$f1->student_enroll_id => ['decision' => 'dismissed']]]);
    step('H', 'a completed meeting\'s decisions cannot change', !SenateStudentDecision::where('senate_deliberation_id', $d->id)->exists() && str_contains($flashText(), 'completed'), $flashText());
    $html = $page($send('GET', "/admin/exam/senate-deliberation/{$d->id}"));
    step('H', 'the completed meeting page opens with the decisions read-only', str_contains($html, 'can no longer change'));
} catch (Throwable $e) {
    step('run', 'no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
}

$after = [];
foreach ($tables as $t) {
    $after[$t] = DB::table($t)->count();
}
step('cleanup', 'nothing left behind', $after === $before && abs((float) DB::table('subject_markings')->sum('total_marks') - $sumBefore) < 0.001);

$failed = count(array_filter($log, fn ($ok) => !$ok));
echo "\n" . (count($log) - $failed) . '/' . count($log) . " passed\n";
exit($failed ? 1 : 0);
