<?php

namespace App\Services\Migration;

use App\Models\EnrollSubject;
use App\Models\MigrationBatch;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Session;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\Subject;
use App\Models\SubjectMarking;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Mark sheets: one programme x recorded year x semester, one row per student,
 * one column per course - the broadsheet registries keep.
 *
 * check() judges the file and writes nothing. import() checks it again and
 * writes it as one batch, NOT yet visible to students: results come in as
 * approved, and only verify() - by somebody other than the uploader -
 * publishes them. Until then the sheet can be sent again (it replaces itself)
 * or withdrawn; after it, it is locked, and reopening needs a reason.
 *
 * Written per student who has at least one mark: an enrolment in that year
 * and semester (completed, so nothing acts on it), the courses taken, and one
 * result per course - the final mark out of 100 (a mark out of 20 is
 * converted), tagged migrated, dated in its own semester so the latest attempt
 * is always the most recent one. No exam-by-exam marks, no resit requests.
 *
 * A blank cell: the student did not take that course that semester.
 * ABS: registered but absent, which counts as a fail (0).
 */
class MarkSheetImporter
{
    /** Columns that are not courses. */
    private const OTHER = ['matricule', 'name', 'surname', 'first_names', 'semester_gpa_as_printed', 'gpa', 'remark', 'remarks', 'note', 'notes', 'no', 's_n', 'sn'];

    private const ALIASES = [
        'student_id' => 'matricule', 'mat' => 'matricule', 'matricule_no' => 'matricule', 'reg_no' => 'matricule',
        'nom' => 'name', 'full_name' => 'name', 'names' => 'name', 'student' => 'name',
        'gpa_as_printed' => 'semester_gpa_as_printed', 'semester_gpa' => 'semester_gpa_as_printed', 'mgp' => 'semester_gpa_as_printed', 'moyenne' => 'semester_gpa_as_printed',
    ];

    /** The courses of a semester for a programme, in code order. For a resit semester, its parent's. */
    public function courses(Program $program, Semester $semester): Collection
    {
        $semesterId = $semester->is_resit && $semester->parent_semester_id ? (int) $semester->parent_semester_id : (int) $semester->id;
        $lists = EnrollSubject::where('program_id', $program->id)->where('semester_id', $semesterId)->get();
        $ids = $lists->flatMap(fn ($l) => $l->subjects()->pluck('subjects.id'))->unique();

        return Subject::whereIn('id', $ids)->orderBy('code')->get();
    }

    /**
     * The students who belong on this sheet: for a regular semester, the
     * programme's intake that was in that year of study then; for a resit,
     * those who failed a course of the original semester that year.
     */
    public function cohort(Program $program, Session $session, Semester $semester): Collection
    {
        if ($semester->is_resit && $semester->parent_semester_id) {
            $failed = DB::table('subject_markings')
                ->join('student_enrolls', 'student_enrolls.id', '=', 'subject_markings.student_enroll_id')
                ->where('student_enrolls.program_id', $program->id)
                ->where('student_enrolls.session_id', $session->id)
                ->where('student_enrolls.semester_id', $semester->parent_semester_id)
                ->where('subject_markings.total_marks', '<', 50)
                ->pluck('student_enrolls.student_id')
                ->unique();

            return Student::whereIn('id', $failed)->orderBy('last_name')->orderBy('first_name')->get();
        }

        $startYear = (int) Carbon::parse($session->start_date)->format('Y');
        $intake = (string) ($startYear - ((int) $semester->year - 1));

        return Student::whereHas('batch', fn ($q) => $q->where('title', $intake))
            ->where(fn ($q) => $q->where('program_id', $program->id)->orWhereHas('studentEnrolls', fn ($e) => $e->where('program_id', $program->id)))
            ->orderBy('last_name')->orderBy('first_name')
            ->get();
    }

    /**
     * Read and judge a sheet. Writes nothing.
     *
     * @return array{rows: list<array>, courses: list<array>, counts: array, problems: list<string>, warnings: list<string>, can_import: bool, replaces: ?int}
     */
    public function check(string $path, string $originalName, Program $program, Session $session, Semester $semester, int $outOf): array
    {
        $problems = [];
        $warnings = [];

        if (!$session->is_recorded) {
            $problems[] = __(':year is not a recorded past year. Mark sheets go into the years set up under Data migration.', ['year' => $session->title]);
        }
        if (!$semester->programs()->where('programs.id', $program->id)->exists() && !($semester->is_resit && $semester->parent_semester_id)) {
            $problems[] = __(':semester is not a semester of :programme.', ['semester' => $semester->title, 'programme' => $program->title]);
        }
        if (!in_array($outOf, [10, 20, 100], true)) {
            $problems[] = __('Say what the marks are out of: 20 or 100.');
        }

        [$headers, $rows] = SheetReader::read($path, $originalName, self::ALIASES);
        if (!in_array('matricule', $headers, true)) {
            $problems[] = __('The file has no matricule column. Start from the template.');
        }

        // Which column is which course.
        $semesterCourses = $this->courses($program, $semester)->keyBy('id');
        $programmeCourses = Subject::whereHas('programs', fn ($q) => $q->where('programs.id', $program->id))->get();
        $columns = [];
        foreach ($headers as $i => $header) {
            if ($header === '' || in_array($header, self::OTHER, true)) {
                continue;
            }
            $course = $this->courseForHeader($header, $semesterCourses) ?? $this->courseForHeader($header, $programmeCourses);
            if (!$course) {
                $problems[] = __('Column ":column" is not a course of :programme.', ['column' => $header, 'programme' => $program->title]);
                continue;
            }
            if (!$semesterCourses->has($course->id)) {
                $warnings[] = __(':code is not on the :semester course list of :programme; its marks are imported all the same.', ['code' => $course->code, 'semester' => $semester->title, 'programme' => $program->title]);
            }
            $columns[$i] = $course;
        }

        $judged = [];
        $seen = [];
        $finder = app(\App\Services\Admission\ReturningStudent::class);

        // Earlier uploads of the same programme, year and semester. A school
        // may send one file per class, so a file replaces an earlier upload
        // only when it is about the same students; other students' files
        // stand side by side.
        $replaces = null;
        $sameSheet = MigrationBatch::where('type', MigrationBatch::TYPE_MARKS)->where('program_id', $program->id)
            ->where('session_id', $session->id)->where('semester_id', $semester->id)
            ->where('status', '!=', MigrationBatch::STATUS_WITHDRAWN)->orderBy('id')->get();
        if ($sameSheet->isNotEmpty()) {
            $fileStudents = collect($rows)
                ->map(fn ($row) => strtoupper(preg_replace('/\s+/', '', (string) (SheetReader::combine($headers, $row)['matricule'] ?? ''))))
                ->filter()
                ->map(fn ($m) => optional($finder->studentByMatricule($m))->id)
                ->filter()->unique()->values();
            $overlap = $sameSheet->filter(fn ($b) => StudentEnroll::where('migration_batch_id', $b->id)->whereIn('student_id', $fileStudents)->exists())->values();

            if ($overlap->count() > 1) {
                $problems[] = __('Students on this file are already on uploads :list of this sheet. Correct one upload at a time.', ['list' => $overlap->map(fn ($b) => '#' . $b->id)->implode(', ')]);
            } elseif ($overlap->count() === 1) {
                $existing = $overlap->first();
                if ($existing->status === MigrationBatch::STATUS_VERIFIED) {
                    $problems[] = __('This sheet was already imported and verified (upload #:id). The Registrar reopens it first, with a reason.', ['id' => $existing->id]);
                } else {
                    $replaces = $existing->id;
                    $warnings[] = __('Importing replaces upload #:id, which is not verified yet.', ['id' => $existing->id]);
                    $dropped = StudentEnroll::where('migration_batch_id', $existing->id)->whereNotIn('student_id', $fileStudents)->count();
                    if ($dropped > 0) {
                        $warnings[] = trans_choice(':count student of upload #:id is not on this file: their results for this semester go.|:count students of upload #:id are not on this file: their results for this semester go.', $dropped, ['count' => $dropped, 'id' => $existing->id]);
                    }
                }
            } else {
                $warnings[] = __('Upload :list of this sheet holds other students; this file adds to it.', ['list' => $sameSheet->map(fn ($b) => '#' . $b->id)->implode(', ')]);
            }
        }
        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $data = SheetReader::combine($headers, $row);
            $errors = [];
            $notes = [];

            $matricule = strtoupper(preg_replace('/\s+/', '', (string) ($data['matricule'] ?? '')));
            $student = $matricule !== '' ? $finder->studentByMatricule($matricule) : null;
            if ($matricule === '') {
                $errors[] = __('matricule is empty.');
            } elseif (!$student) {
                $errors[] = __('No student has the matricule :matricule. Import them in the Students file first.', ['matricule' => $matricule]);
            } elseif ((int) $student->program_id !== $program->id && !$student->studentEnrolls()->where('program_id', $program->id)->exists()) {
                $errors[] = __(':name is not a student of :programme.', ['name' => trim($student->first_name . ' ' . $student->last_name), 'programme' => $program->title]);
            }

            $marks = [];
            foreach ($columns as $i => $course) {
                $raw = trim((string) ($row[$i] ?? ''));
                if ($raw === '') {
                    continue;
                }
                if (in_array(mb_strtolower($raw), ['abs', 'absent', 'a'], true)) {
                    $marks[$course->id] = ['mark' => 0.0, 'absent' => true];
                    continue;
                }
                $value = SheetReader::number($raw);
                if ($value === null || $value < 0 || $value > $outOf) {
                    $errors[] = __(':code: ":value" is not a mark out of :out.', ['code' => $course->code, 'value' => $raw, 'out' => $outOf]);
                    continue;
                }
                $marks[$course->id] = ['mark' => round($value * 100 / $outOf, 2), 'absent' => false];
            }

            if ($student && $errors === []) {
                $already = StudentEnroll::where('student_id', $student->id)->where('program_id', $program->id)
                    ->where('session_id', $session->id)->where('semester_id', $semester->id)
                    ->where(fn ($q) => $q->whereNull('migration_batch_id')->orWhere('migration_batch_id', '!=', (int) $replaces))
                    ->exists();
                if ($already) {
                    $errors[] = __(':name already has :semester :year in the system.', ['name' => trim($student->first_name . ' ' . $student->last_name), 'semester' => $semester->title, 'year' => $session->title]);
                }
            }

            if ($matricule !== '') {
                $seen[$matricule][] = $line;
            }
            if ($errors === [] && $marks === []) {
                $notes[] = __('No marks: not enrolled in this semester. Skipped.');
            }

            $gpa = SheetReader::number($data['semester_gpa_as_printed'] ?? null);
            $judged[] = [
                'line' => $line,
                'matricule' => $matricule,
                'student_id' => optional($student)->id,
                'name' => $student ? trim($student->last_name . ' ' . $student->first_name) : trim((string) ($data['name'] ?? '')),
                'marks' => $marks,
                'printed_gpa' => $gpa,
                'errors' => $errors,
                'notes' => $notes,
                'outcome' => $errors !== [] ? 'error' : ($marks === [] ? 'skip' : 'create'),
            ];
        }

        foreach ($seen as $matricule => $lines) {
            if (count($lines) > 1) {
                foreach ($judged as &$row) {
                    if ($row['matricule'] === $matricule) {
                        $row['errors'][] = __('The same matricule is on rows :lines.', ['lines' => implode(', ', $lines)]);
                        $row['outcome'] = 'error';
                    }
                }
                unset($row);
            }
        }

        $counts = ['create' => 0, 'skip' => 0, 'error' => 0, 'results' => 0, 'absent' => 0, 'failed' => 0];
        foreach ($judged as $row) {
            $counts[$row['outcome']]++;
            if ($row['outcome'] === 'create') {
                $counts['results'] += count($row['marks']);
                foreach ($row['marks'] as $m) {
                    $counts['absent'] += $m['absent'] ? 1 : 0;
                    $counts['failed'] += $m['mark'] < 50 ? 1 : 0;
                }
            }
        }

        return [
            'rows' => $judged,
            'courses' => array_values(array_map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'title' => $c->title], $columns)),
            'counts' => $counts,
            'problems' => $problems,
            'warnings' => array_values(array_unique($warnings)),
            'can_import' => $problems === [] && $counts['error'] === 0 && $counts['create'] > 0,
            'replaces' => $replaces,
        ];
    }

    /** Check again, then write the sheet as one batch. Results are not visible until verified. */
    public function import(string $path, string $originalName, string $storedPath, Program $program, Session $session, Semester $semester, int $outOf, ?int $userId): MigrationBatch
    {
        $report = $this->check($path, $originalName, $program, $session, $semester, $outOf);
        if (!$report['can_import']) {
            throw new RuntimeException(__('The sheet no longer passes its checks. Upload it again to see why.'));
        }

        return DB::transaction(function () use ($report, $originalName, $storedPath, $program, $session, $semester, $outOf, $userId) {
            if ($report['replaces']) {
                $this->removeResults(MigrationBatch::findOrFail($report['replaces']));
                MigrationBatch::where('id', $report['replaces'])->update([
                    'status' => MigrationBatch::STATUS_WITHDRAWN, 'withdrawn_by' => $userId, 'withdrawn_at' => now(),
                    'withdraw_reason' => __('Replaced by a corrected sheet.'),
                ]);
            }

            $batch = MigrationBatch::create([
                'type' => MigrationBatch::TYPE_MARKS,
                'status' => MigrationBatch::STATUS_IMPORTED,
                'program_id' => $program->id,
                'session_id' => $session->id,
                'semester_id' => $semester->id,
                'out_of' => $outOf,
                'file_name' => $originalName,
                'stored_path' => $storedPath,
                'created_by' => $userId,
            ]);

            $stamp = $this->resultDate($session, $semester);
            $section = $this->section($program->id, $semester->is_resit && $semester->parent_semester_id ? (int) $semester->parent_semester_id : $semester->id);
            $printed = [];
            $students = 0;
            $results = 0;

            foreach ($report['rows'] as $row) {
                if ($row['outcome'] !== 'create') {
                    continue;
                }
                $student = Student::find($row['student_id']);
                $matricule = StudentEnroll::where('student_id', $student->id)->where('program_id', $program->id)->whereNotNull('matricule')->orderBy('id')->value('matricule')
                    ?: $student->student_id;

                $enroll = new StudentEnroll();
                $enroll->student_id = $student->id;
                $enroll->matricule = $matricule;
                $enroll->program_id = $program->id;
                $enroll->session_id = $session->id;
                $enroll->semester_id = $semester->id;
                $enroll->section_id = $section;
                $enroll->status = '2';
                $enroll->migration_batch_id = $batch->id;
                $enroll->created_by = $userId;
                $enroll->save();
                $enroll->subjects()->sync(array_keys($row['marks']));

                $insert = [];
                foreach ($row['marks'] as $subjectId => $mark) {
                    $insert[] = [
                        'student_enroll_id' => $enroll->id,
                        'subject_id' => $subjectId,
                        'exam_marks' => $mark['mark'],
                        'attendances' => 0,
                        'assignments' => 0,
                        'activities' => 0,
                        'total_marks' => $mark['mark'],
                        'validated' => 1,
                        'status' => 1,
                        'workflow_state' => SubjectMarking::STATE_APPROVED,
                        'source' => SubjectMarking::SOURCE_MIGRATED,
                        'migration_batch_id' => $batch->id,
                        'state_changed_at' => now(),
                        'state_changed_by' => $userId,
                        'created_by' => $userId,
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ];
                }
                DB::table('subject_markings')->insert($insert);

                if ($row['printed_gpa'] !== null) {
                    $printed[$student->id] = $row['printed_gpa'];
                }
                $students++;
                $results += count($insert);
            }

            $batch->summary = [
                'students' => $students,
                'results' => $results,
                'absent' => $report['counts']['absent'],
                'failed' => $report['counts']['failed'],
                'skipped' => $report['counts']['skip'],
                'printed_gpa' => $printed,
                'history' => [['at' => now()->toDateTimeString(), 'by' => $userId, 'what' => 'imported']],
            ];
            $batch->save();

            return $batch;
        });
    }

    /** Publish a sheet's results. Never by whoever imported it. */
    public function verify(MigrationBatch $batch, int $userId): void
    {
        if ($batch->type !== MigrationBatch::TYPE_MARKS || $batch->status !== MigrationBatch::STATUS_IMPORTED) {
            throw new RuntimeException(__('Only an imported mark sheet that is not verified yet can be verified.'));
        }
        if ((int) $batch->created_by === $userId) {
            throw new RuntimeException(__('You imported this sheet, so somebody else must verify it.'));
        }

        DB::transaction(function () use ($batch, $userId) {
            $now = now();
            DB::table('subject_markings')->where('migration_batch_id', $batch->id)->update([
                'workflow_state' => SubjectMarking::STATE_PUBLISHED,
                'publish_date' => $now->toDateString(),
                'publish_time' => $now->format('H:i:s'),
                'state_changed_at' => $now,
                'state_changed_by' => $userId,
                'reviewed_at' => $now,
                'reviewed_by' => $userId,
            ]);
            $summary = $batch->summary ?? [];
            $summary['history'][] = ['at' => $now->toDateTimeString(), 'by' => $userId, 'what' => 'verified'];
            $batch->summary = $summary;
            $batch->status = MigrationBatch::STATUS_VERIFIED;
            $batch->verified_by = $userId;
            $batch->verified_at = $now;
            $batch->save();
        });
    }

    /** Unlock a verified sheet for correction. Its results are hidden from students again until re-verified. */
    public function reopen(MigrationBatch $batch, string $reason, int $userId): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why the sheet is reopened.'));
        }
        if ($batch->type !== MigrationBatch::TYPE_MARKS || $batch->status !== MigrationBatch::STATUS_VERIFIED) {
            throw new RuntimeException(__('Only a verified mark sheet can be reopened.'));
        }

        DB::transaction(function () use ($batch, $reason, $userId) {
            DB::table('subject_markings')->where('migration_batch_id', $batch->id)->update([
                'workflow_state' => SubjectMarking::STATE_APPROVED,
                'state_changed_at' => now(),
                'state_changed_by' => $userId,
            ]);
            $summary = $batch->summary ?? [];
            $summary['history'][] = ['at' => now()->toDateTimeString(), 'by' => $userId, 'what' => 'reopened', 'reason' => $reason];
            $batch->summary = $summary;
            $batch->status = MigrationBatch::STATUS_IMPORTED;
            $batch->verified_by = null;
            $batch->verified_at = null;
            $batch->save();
        });
    }

    /** Remove everything a mark sheet wrote (its results, course registrations and enrolments). */
    public function removeResults(MigrationBatch $batch): void
    {
        $enrolIds = StudentEnroll::where('migration_batch_id', $batch->id)->pluck('id');
        DB::table('subject_markings')->where('migration_batch_id', $batch->id)->delete();
        DB::table('student_enroll_subject')->whereIn('student_enroll_id', $enrolIds)->delete();
        StudentEnroll::whereIn('id', $enrolIds)->delete();
    }

    /**
     * When the results of this semester are dated: its year's start, five
     * months on for a second semester, two more months for a resit. Graduation
     * checks take the latest attempt of a course, so the order must be real.
     */
    private function resultDate(Session $session, Semester $semester): Carbon
    {
        $date = Carbon::parse($session->start_date)->setTime(12, 0);
        $type = $semester->is_resit && $semester->parent_semester_id
            ? (int) optional(Semester::find($semester->parent_semester_id))->semester_type
            : (int) $semester->semester_type;
        if ($type === 2) {
            $date->addMonths(5);
        }
        if ($semester->is_resit) {
            $date->addMonths(2);
        }

        return $date;
    }

    private function section(int $programId, int $semesterId): ?int
    {
        $ids = DB::table('program_semester_sections')->where('program_id', $programId)->where('semester_id', $semesterId)->pluck('section_id');
        if ($ids->isEmpty()) {
            return (int) DB::table('sections')->whereRaw('LOWER(title) = ?', ['all'])->value('id') ?: null;
        }
        $all = DB::table('sections')->whereIn('id', $ids)->whereRaw('LOWER(title) = ?', ['all'])->value('id');

        return (int) ($all ?: $ids->first());
    }

    /** "NUS111 (3 cr)" -> NUS111; "CPT 127 (2 cr)" -> CPT 127. */
    private function courseForHeader(string $header, Collection $courses): ?Subject
    {
        foreach ($courses as $course) {
            $key = SheetReader::key((string) $course->code);
            if ($key !== '' && ($header === $key || str_starts_with($header, $key . '_'))) {
                return $course;
            }
        }

        return null;
    }
}
