<?php

namespace App\Services\Migration;

use App\Models\EnrollSubject;
use App\Models\MigrationBatch;
use App\Models\MigrationCheck;
use App\Models\MigrationSignoff;
use App\Models\Program;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\Models\StudentGraduation;
use App\Services\Academic\OutstandingCourses;
use App\Services\Academic\ProgrammeResults;
use App\Services\Auth\StudentLogin;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Data migration, phase 4: the reconciliation report, the sign-off gate
 * before go-live.
 *
 * Plan: https://claude.ai/artifact/HpTGoHs6FEd3gi2pnH7QLq (section "Reconciling
 * the totals"). It sets what the system now holds beside the school's own
 * figures:
 *
 *   Counts     students per programme by status, graduates per programme
 *              and year, against the figures the Registrar types in from the
 *              school's lists.
 *   GPA        every semester GPA printed on an old result slip (the mark
 *              sheet's optional column) beside the one computed from the
 *              imported marks; every CGPA printed on a graduate's transcript
 *              beside the computed one. A difference above 0.05 must be
 *              corrected (send the sheet again) or explained.
 *   By year    the GPA differences grouped by academic year. Differences
 *              that cluster in some years mean the grading scale changed
 *              then (decision D5); scattered ones are typing errors.
 *   Courses    failed courses of current students that are not on their
 *              programme's course list, so cannot be registered as
 *              carry-overs until the Registrar adds or matches them.
 *   Sample     at least ten transcripts compared side by side with the old
 *              ones, across programmes and years.
 *
 * Results still waiting for verification are counted, so problems are found
 * before a sheet is locked. Sign-off is refused while anything is left; it
 * records the figures it approved, and the page says when they have changed.
 */
class Reconciliation
{
    public const TOLERANCE = 0.05;
    public const SAMPLE_SIZE = 10;
    /** Share of a year's compared GPAs that must differ to suggest a changed scale. */
    public const CLUSTER_SHARE = 0.5;
    public const CLUSTER_MIN = 3;

    public const STATUSES = ['1' => 'Current students', '2' => 'Graduates', '0' => 'Students who left'];

    public function __construct(
        private ProgrammeResults $results,
        private OutstandingCourses $outstanding
    ) {
    }

    /** Everything the page and the workbook show. */
    public function report(): array
    {
        $checks = MigrationCheck::with('checker')->get()
            ->groupBy('kind')
            ->map(fn (Collection $rows) => $rows->keyBy('key'));
        $of = fn (string $kind) => $checks->get($kind, collect());

        $programmes = Program::pluck('title', 'id');
        $counts = $this->counts($of(MigrationCheck::COUNT), $programmes);
        $sheets = $this->sheets();
        $gpa = $this->gpa($of(MigrationCheck::GPA), $programmes);
        $cgpa = $this->cgpa($of(MigrationCheck::CGPA), $programmes);
        $years = $this->byYear($gpa);
        $courses = $this->courses($of(MigrationCheck::COURSE), $programmes);
        $sample = $this->sample($of(MigrationCheck::SAMPLE), $programmes);
        $attention = $this->attention();

        $report = compact('counts', 'sheets', 'gpa', 'cgpa', 'years', 'courses', 'sample', 'attention');
        $report['blockers'] = $this->blockers($report);
        $report['figures'] = $this->figures($report);
        $report['fingerprint'] = hash('sha256', json_encode($this->fingerprintOf($report)));
        $report['signoff'] = MigrationSignoff::with('signer')->latest('id')->first();
        $report['signed_off'] = $report['signoff'] && hash_equals($report['signoff']->fingerprint, $report['fingerprint']);

        return $report;
    }

    /* ---------------------------------------------------------------- Counts */

    protected function counts(Collection $checks, Collection $programmes): Collection
    {
        $rows = collect();

        $students = Student::whereNotNull('migration_batch_id')
            ->selectRaw('program_id, status, COUNT(*) AS n')
            ->groupBy('program_id', 'status')
            ->get()
            ->groupBy('program_id');

        foreach ($students as $programId => $byStatus) {
            foreach (self::STATUSES as $status => $label) {
                $key = "students:$programId:$status";
                $rows->push($this->countRow($key, __('Students'), $programmes[$programId] ?? '?', __($label),
                    (int) optional($byStatus->firstWhere('status', $status))->n, $checks->get($key)));
            }
        }

        $graduates = StudentGraduation::where('source', StudentGraduation::SOURCE_MIGRATED)
            ->selectRaw('program_id, graduation_year, COUNT(*) AS n')
            ->groupBy('program_id', 'graduation_year')
            ->orderBy('program_id')->orderBy('graduation_year')
            ->get();

        foreach ($graduates as $g) {
            $key = "graduates:{$g->program_id}:{$g->graduation_year}";
            $rows->push($this->countRow($key, __('Graduates'), $programmes[$g->program_id] ?? '?',
                __('Graduated in :year', ['year' => $g->graduation_year]), (int) $g->n, $checks->get($key)));
        }

        return $rows;
    }

    protected function countRow(string $key, string $group, string $programme, string $what, int $system, ?MigrationCheck $check): array
    {
        $expected = $check && $check->expected !== null ? (int) round($check->expected) : null;

        $state = match (true) {
            $expected === null => 'missing',
            $expected === $system => 'match',
            $check->outcome === 'explained' => 'explained',
            default => 'differs',
        };

        return compact('key', 'group', 'programme', 'what', 'system', 'expected', 'state') + [
            'note' => $check->note ?? null,
        ];
    }

    /* ---------------------------------------------------------------- Sheets */

    /** Every mark sheet that holds results, newest year last. */
    protected function sheets(): Collection
    {
        return MigrationBatch::with(['program', 'session', 'semester'])
            ->where('type', MigrationBatch::TYPE_MARKS)
            ->where('status', '!=', MigrationBatch::STATUS_WITHDRAWN)
            ->get()
            ->sortBy(fn ($b) => [(string) optional($b->session)->start_date, (int) $b->semester_id, (string) optional($b->program)->title])
            ->values();
    }

    /* ------------------------------------------------------------------- GPA */

    protected function gpa(Collection $checks, Collection $programmes): Collection
    {
        $rows = collect();

        foreach ($this->sheets() as $batch) {
            $printed = (array) ($batch->summary['printed_gpa'] ?? []);
            if ($printed === []) {
                continue;
            }

            $enrolments = StudentEnroll::with('student')
                ->where('migration_batch_id', $batch->id)
                ->whereIn('student_id', array_keys($printed))
                ->get()
                ->keyBy('student_id');

            foreach ($printed as $studentId => $value) {
                $enrolment = $enrolments->get($studentId);
                if (!$enrolment || !$enrolment->student) {
                    continue;
                }
                $computed = $this->results->semesterGpa($enrolment);
                $key = $batch->id . ':' . $studentId;

                $rows->push($this->gpaRow($key, $enrolment->student, $programmes[$batch->program_id] ?? '?',
                    optional($batch->session)->title, optional($batch->semester)->title, (float) $value, $computed, $checks->get($key))
                    + ['batch_id' => $batch->id]);
            }
        }

        return $rows;
    }

    protected function cgpa(Collection $checks, Collection $programmes): Collection
    {
        $rows = collect();

        $graduations = StudentGraduation::with('student')
            ->where('source', StudentGraduation::SOURCE_MIGRATED)
            ->whereNotNull('cgpa_printed')
            ->orderBy('graduation_year')
            ->get();

        foreach ($graduations as $g) {
            if (!$g->student) {
                continue;
            }
            $computed = $this->results->summary($g->student, (int) $g->program_id, true)['cgpa'];
            $key = (string) $g->id;

            $rows->push($this->gpaRow($key, $g->student, $programmes[$g->program_id] ?? '?',
                (string) $g->graduation_year, __('Graduation'), (float) $g->cgpa_printed, $computed, $checks->get($key)));
        }

        return $rows;
    }

    protected function gpaRow(string $key, Student $student, string $programme, ?string $year, ?string $semester, float $printed, ?float $computed, ?MigrationCheck $check): array
    {
        $difference = $computed === null ? null : round($computed - $printed, 2);

        $state = match (true) {
            $difference !== null && abs($difference) <= self::TOLERANCE + 1e-9 => 'match',
            optional($check)->outcome === 'explained' => 'explained',
            default => 'differs',
        };

        return [
            'key' => $key,
            'student_id' => $student->id,
            'matricule' => $student->student_id,
            'name' => trim($student->last_name . ' ' . $student->first_name),
            'programme' => $programme,
            'year' => $year,
            'semester' => $semester,
            'printed' => round($printed, 2),
            'computed' => $computed,
            'difference' => $difference,
            'state' => $state,
            'note' => optional($check)->note,
        ];
    }

    /**
     * Semester GPA differences per academic year. A year where most compared
     * GPAs differ points at a grading scale that changed (D5).
     */
    protected function byYear(Collection $gpa): Collection
    {
        return $gpa->groupBy('year')->map(function (Collection $rows, $year) {
            $compared = $rows->count();
            $differ = $rows->where('state', '!=', 'match')->count();
            $share = $compared ? $differ / $compared : 0;

            return [
                'year' => $year,
                'compared' => $compared,
                'differ' => $differ,
                'share' => round($share * 100),
                'average' => $differ ? round($rows->where('state', '!=', 'match')->avg('difference'), 2) : null,
                'cluster' => $compared >= self::CLUSTER_MIN && $share >= self::CLUSTER_SHARE,
            ];
        })->values();
    }

    /* ---------------------------------------------------------------- Courses */

    /**
     * Failed courses that current migrated students still owe but that are on
     * no semester of their programme's course list. Registration only offers
     * listed courses, so these cannot be taken again until the Registrar adds
     * them to the list (or matches them to a listed course). Adding one clears
     * it here by itself.
     */
    protected function courses(Collection $checks, Collection $programmes): Collection
    {
        $listed = [];
        $rows = collect();

        $students = Student::whereNotNull('migration_batch_id')->where('status', '1')->whereNotNull('program_id')->get();

        foreach ($students as $student) {
            $programId = (int) $student->program_id;
            $listed[$programId] ??= EnrollSubject::where('program_id', $programId)->with('subjects:id')->get()
                ->flatMap(fn ($es) => $es->subjects->pluck('id'))->map(fn ($id) => (int) $id)->unique()->flip()->all();

            foreach ($this->outstanding->forStudent($student, $programId) as $subjectId => $row) {
                if (isset($listed[$programId][(int) $subjectId])) {
                    continue;
                }
                $key = $student->id . ':' . $subjectId;
                $check = $checks->get($key);

                $rows->push([
                    'key' => $key,
                    'student_id' => $student->id,
                    'matricule' => $student->student_id,
                    'name' => trim($student->last_name . ' ' . $student->first_name),
                    'programme' => $programmes[$programId] ?? '?',
                    'program_id' => $programId,
                    'code' => $row['subject_code'],
                    'title' => $row['subject_title'],
                    'credits' => $row['credit_hours'],
                    'best' => $row['best_marks'],
                    'from' => trim($row['from_session'] . ' ' . $row['from_semester']),
                    'state' => optional($check)->outcome === 'explained' ? 'explained' : 'open',
                    'note' => optional($check)->note,
                ]);
            }
        }

        return $rows;
    }

    /* ----------------------------------------------------------------- Sample */

    protected function sample(Collection $checks, Collection $programmes): array
    {
        $students = Student::whereIn('id', $checks->keys()->map(fn ($k) => (int) $k))->get()->keyBy('id');

        $rows = $checks->sortBy('id')->map(function (MigrationCheck $check) use ($students, $programmes) {
            $student = $students->get((int) $check->key);
            $summary = $student && $student->program_id ? $this->results->summary($student, (int) $student->program_id, true) : null;

            return [
                'student_id' => (int) $check->key,
                'matricule' => optional($student)->student_id,
                'name' => $student ? trim($student->last_name . ' ' . $student->first_name) : __('(removed)'),
                'programme' => $student ? ($programmes[$student->program_id] ?? '?') : '',
                'status' => $student ? __(self::STATUSES[(string) $student->status] ?? '') : '',
                'years' => $summary ? implode(' - ', array_unique(array_filter([$summary['first_year'] ?? null, $summary['last_year'] ?? null]))) : '',
                'cgpa' => $summary['cgpa'] ?? null,
                'outcome' => $check->outcome,
                'note' => $check->note,
                'checked_by' => $check->checker ? trim($check->checker->first_name . ' ' . $check->checker->last_name) : null,
                'checked_at' => $check->checked_at,
            ];
        })->values();

        return [
            'rows' => $rows,
            'matches' => $rows->where('outcome', 'matches')->count(),
            'differs' => $rows->where('outcome', 'differs')->count(),
            'programmes' => $rows->pluck('programme')->filter()->unique()->count(),
            'all_programmes' => Student::whereNotNull('migration_batch_id')->distinct()->count('program_id'),
        ];
    }

    /* -------------------------------------------------------------- Attention */

    /** Worth a look, not blocking: they can be right. */
    protected function attention(): array
    {
        $graduatesWithoutRecord = Student::whereNotNull('migration_batch_id')->where('status', '2')
            ->whereNotExists(fn ($q) => $q->from('student_graduations')->whereColumn('student_graduations.student_id', 'students.id'))
            ->orderBy('student_id')->get(['id', 'student_id', 'first_name', 'last_name']);

        $withoutResults = Student::whereNotNull('migration_batch_id')->whereIn('status', ['1', '2'])
            ->whereNotExists(fn ($q) => $q->from('student_enrolls')
                ->join('subject_markings', 'subject_markings.student_enroll_id', '=', 'student_enrolls.id')
                ->whereColumn('student_enrolls.student_id', 'students.id'))
            ->orderBy('student_id')->get(['id', 'student_id', 'first_name', 'last_name', 'status']);

        return [
            'graduates_without_record' => $graduatesWithoutRecord,
            'without_results' => $withoutResults,
        ];
    }

    /* --------------------------------------------------------------- Sign-off */

    protected function blockers(array $r): array
    {
        $b = [];

        if ($r['counts']->isEmpty() && $r['sheets']->isEmpty()) {
            $b[] = __('Nothing has been imported yet.');
        }

        $unverified = $r['sheets']->where('status', MigrationBatch::STATUS_IMPORTED)->count();
        if ($unverified) {
            $b[] = trans_choice(':count mark sheet is not verified yet.|:count mark sheets are not verified yet.', $unverified, ['count' => $unverified]);
        }

        $missing = $r['counts']->where('state', 'missing')->count();
        if ($missing) {
            $b[] = trans_choice(":count count has no figure from the school's lists yet.|:count counts have no figure from the school's lists yet.", $missing, ['count' => $missing]);
        }
        $differs = $r['counts']->where('state', 'differs')->count();
        if ($differs) {
            $b[] = trans_choice(":count count differs from the school's figure and is not explained.|:count counts differ from the school's figures and are not explained.", $differs, ['count' => $differs]);
        }

        foreach (['gpa' => __('semester GPA'), 'cgpa' => __('CGPA')] as $kind => $label) {
            $n = $r[$kind]->where('state', 'differs')->count();
            if ($n) {
                $b[] = trans_choice(':count :what differs from the printed one by more than :tolerance and is not corrected or explained.|:count :what figures differ from the printed ones by more than :tolerance and are not corrected or explained.', $n,
                    ['count' => $n, 'what' => $label, 'tolerance' => self::TOLERANCE]);
            }
        }

        $open = $r['courses']->where('state', 'open')->count();
        if ($open) {
            $b[] = trans_choice(":count failed course is not on its programme's course list, so it cannot be registered as a carry-over.|:count failed courses are not on their programme's course list, so they cannot be registered as carry-overs.", $open, ['count' => $open]);
        }

        if ($r['sample']['matches'] < self::SAMPLE_SIZE) {
            $b[] = __(':done of :need transcripts compared side by side and found to match.', ['done' => $r['sample']['matches'], 'need' => self::SAMPLE_SIZE]);
        }
        if ($r['sample']['differs']) {
            $b[] = trans_choice(':count transcript in the sample differs from the old one.|:count transcripts in the sample differ from the old ones.', $r['sample']['differs'], ['count' => $r['sample']['differs']]);
        }

        return $b;
    }

    /** The headline figures a sign-off approves. */
    protected function figures(array $r): array
    {
        $students = $r['counts']->where('group', __('Students'));

        return [
            'students' => $students->sum('system'),
            'current' => $students->filter(fn ($row) => str_ends_with($row['key'], ':1'))->sum('system'),
            'graduates' => $students->filter(fn ($row) => str_ends_with($row['key'], ':2'))->sum('system'),
            'left' => $students->filter(fn ($row) => str_ends_with($row['key'], ':0'))->sum('system'),
            'sheets' => $r['sheets']->count(),
            'results' => $r['sheets']->sum(fn ($b) => (int) ($b->summary['results'] ?? 0)),
            'gpa_compared' => $r['gpa']->count(),
            'gpa_explained' => $r['gpa']->where('state', 'explained')->count(),
            'cgpa_compared' => $r['cgpa']->count(),
            'cgpa_explained' => $r['cgpa']->where('state', 'explained')->count(),
            'transcripts_compared' => $r['sample']['matches'],
        ];
    }

    /** What a sign-off is a sign-off of: any change to it reopens the gate. */
    protected function fingerprintOf(array $r): array
    {
        return [
            'counts' => $r['counts']->map(fn ($x) => [$x['key'], $x['system'], $x['expected'], $x['state']])->values(),
            'sheets' => $r['sheets']->map(fn ($b) => [$b->id, $b->status])->values(),
            'gpa' => $r['gpa']->map(fn ($x) => [$x['key'], $x['computed'], $x['printed'], $x['state']])->values(),
            'cgpa' => $r['cgpa']->map(fn ($x) => [$x['key'], $x['computed'], $x['printed'], $x['state']])->values(),
            'courses' => $r['courses']->map(fn ($x) => [$x['key'], $x['state']])->values(),
            'sample' => $r['sample']['rows']->map(fn ($x) => [$x['student_id'], $x['outcome']])->values(),
        ];
    }

    /* ---------------------------------------------------------------- Actions */

    /** The school's figures for the counts, keyed as the report keys them. Blank clears one. */
    public function saveExpected(array $expected, int $userId): int
    {
        $valid = $this->report()['counts']->pluck('key')->flip();
        $saved = 0;

        foreach ($expected as $key => $value) {
            if (!$valid->has($key)) {
                continue;
            }
            $value = trim(str_replace([' ', "\u{00A0}"], '', (string) $value));
            if ($value !== '' && !ctype_digit($value)) {
                throw new RuntimeException(__('":value" is not a whole number.', ['value' => $value]));
            }
            $check = MigrationCheck::firstOrNew(['kind' => MigrationCheck::COUNT, 'key' => $key]);
            $new = $value === '' ? null : (float) $value;
            if ($check->exists && $check->expected === $new) {
                continue;
            }
            $check->fill(['expected' => $new, 'checked_by' => $userId, 'checked_at' => now()]);
            // A new figure needs explaining afresh if it still differs.
            $check->outcome = null;
            $check->save();
            $saved++;
        }

        return $saved;
    }

    /** Explain why a figure differs, or why a course is left off the list. An empty note withdraws it. */
    public function explain(string $kind, string $key, ?string $note, int $userId): void
    {
        if (!in_array($kind, [MigrationCheck::COUNT, MigrationCheck::GPA, MigrationCheck::CGPA, MigrationCheck::COURSE], true)) {
            throw new RuntimeException(__('Unknown check.'));
        }
        $note = trim((string) $note);
        $check = MigrationCheck::firstOrNew(['kind' => $kind, 'key' => $key]);
        $check->fill([
            'outcome' => $note === '' ? null : 'explained',
            'note' => $note === '' ? null : $note,
            'checked_by' => $userId,
            'checked_at' => now(),
        ]);
        $check->save();
    }

    /** Put a migrated student's transcript in the side-by-side sample. */
    public function addToSample(string $matricule, int $userId): Student
    {
        $student = app(StudentLogin::class)->find($matricule);
        if (!$student || !$student->migration_batch_id) {
            throw new RuntimeException(__('No migrated student has the matricule :matricule.', ['matricule' => $matricule]));
        }
        MigrationCheck::firstOrCreate(
            ['kind' => MigrationCheck::SAMPLE, 'key' => (string) $student->id],
            ['checked_by' => $userId]
        );

        return $student;
    }

    /** The outcome of comparing one transcript: matches, or differs (with what). */
    public function markSample(int $studentId, string $outcome, ?string $note, int $userId): void
    {
        if (!in_array($outcome, ['matches', 'differs'], true)) {
            throw new RuntimeException(__('Unknown outcome.'));
        }
        if ($outcome === 'differs' && trim((string) $note) === '') {
            throw new RuntimeException(__('Say what differs, so it can be put right.'));
        }
        $check = MigrationCheck::where('kind', MigrationCheck::SAMPLE)->where('key', (string) $studentId)->firstOrFail();
        $check->update(['outcome' => $outcome, 'note' => trim((string) $note) ?: null, 'checked_by' => $userId, 'checked_at' => now()]);
    }

    public function removeFromSample(int $studentId): void
    {
        MigrationCheck::where('kind', MigrationCheck::SAMPLE)->where('key', (string) $studentId)->delete();
    }

    public function signOff(int $userId, ?string $note): MigrationSignoff
    {
        $report = $this->report();
        if ($report['blockers'] !== []) {
            throw new RuntimeException(__('Not ready to sign off: :list', ['list' => implode(' ', $report['blockers'])]));
        }

        return MigrationSignoff::create([
            'signed_by' => $userId,
            'note' => trim((string) $note) ?: null,
            'figures' => $report['figures'],
            'fingerprint' => $report['fingerprint'],
        ]);
    }
}
