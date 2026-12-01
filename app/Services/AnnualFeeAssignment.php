<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\ProgramSemesterFee;
use App\Models\Semester;
use App\Models\StudentEnroll;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The fees a student owes for an academic year, raised when they enter it.
 *
 * The school's model, as admission already applies it: every academic year a
 * student owes their programme's instalments (First, Second), and all of them
 * are raised when the year starts, on the first-semester enrolment. Fees do
 * not change from one year to the next:
 *
 *   - a semester with its own fee setup uses it;
 *   - a semester with none (Year 2, Year 3 ...) uses the programme's setup for
 *     the same semester of Year 1. Before this, a student progressing into
 *     Year 2 was charged nothing, silently: on paxhi.org all 36 Year 2
 *     students of 2026/2027 had no fees.
 *
 * Nothing is raised twice in one academic year: a fee of that category already
 * on any of the student's enrolments in the same academic year (session) counts,
 * whichever semester it sits on. Progression used to look only at the exact
 * semester, so a Second Instalment raised at admission was raised again on
 * reaching the second semester.
 *
 * Resit semesters raise nothing; resit fees come from the resit process.
 */
class AnnualFeeAssignment
{
    /**
     * What entering this enrolment should raise.
     *
     * @return Collection<int, array{semester: Semester, config: ProgramSemesterFee, from_year1: bool, exists: bool, due_date: string}>
     */
    public function plan(StudentEnroll $enrollment): Collection
    {
        $semester = $enrollment->semester;
        if (!$semester || $semester->is_resit) {
            return collect();
        }

        // This semester and the rest of its year (both instalments at the start of a year).
        $yearSemesters = Semester::where('year', $semester->year)->where('is_resit', 0)->where('status', 1)
            ->where('semester_type', '>=', $semester->semester_type)
            ->orderBy('semester_type')->orderBy('id')->get()
            ->unique('semester_type')->values();
        if (!$yearSemesters->contains('id', $semester->id)) {
            $yearSemesters = $yearSemesters->reject(fn ($s) => (int) $s->semester_type === (int) $semester->semester_type)->prepend($semester)->values();
        }

        $sameYearEnrolments = StudentEnroll::where('student_id', $enrollment->student_id)
            ->where('program_id', $enrollment->program_id)
            ->where('session_id', $enrollment->session_id)
            ->pluck('id');

        $out = collect();
        foreach ($yearSemesters as $s) {
            [$configs, $fromYear1] = $this->configFor((int) $enrollment->program_id, $s);
            foreach ($configs as $config) {
                $exists = Fee::whereIn('student_enroll_id', $sameYearEnrolments)
                    ->where('category_id', $config->fees_category_id)
                    ->where('status', '<>', 3)
                    ->exists();
                $out->push([
                    'semester' => $s,
                    'config' => $config,
                    'from_year1' => $fromYear1,
                    'exists' => $exists,
                    'due_date' => $this->dueDate($config, $s),
                ]);
            }
        }

        return $out;
    }

    /**
     * The fee setup for a programme's semester: its own, or Year 1's same semester.
     *
     * @return array{0: Collection<int, ProgramSemesterFee>, 1: bool}
     */
    public function configFor(int $programId, Semester $semester): array
    {
        $own = ProgramSemesterFee::with('feesCategory')->where('program_id', $programId)
            ->where('semester_id', $semester->id)->where('status', 1)->get();
        if ($own->isNotEmpty() || (string) $semester->year === '1') {
            return [$own, false];
        }

        $year1 = Semester::where('year', '1')->where('is_resit', 0)->where('semester_type', $semester->semester_type)->orderBy('id')->pluck('id');
        $fallback = ProgramSemesterFee::with('feesCategory')->where('program_id', $programId)
            ->whereIn('semester_id', $year1)->where('status', 1)->get()->unique('fees_category_id')->values();

        return [$fallback, $fallback->isNotEmpty()];
    }

    /**
     * Raise what the plan says is missing.
     *
     * @return array{created: array<int, Fee>, skipped: int, nothing_configured: bool}
     */
    public function assign(StudentEnroll $enrollment, ?int $userId = null): array
    {
        $enrollment->loadMissing('semester');
        $plan = $this->plan($enrollment);
        $created = [];

        DB::transaction(function () use ($plan, $enrollment, $userId, &$created) {
            foreach ($plan->where('exists', false) as $row) {
                $config = $row['config'];
                $year = $enrollment->semester->year;
                $note = "Auto-assigned for {$row['semester']->title} (Year {$year})"
                    . ($row['from_year1'] ? ' - Year 1 fee setup applied (no setup of its own)' : '');

                $fee = Fee::create([
                    'student_enroll_id' => $enrollment->id,
                    'category_id' => $config->fees_category_id,
                    'fee_amount' => $config->amount,
                    'fine_amount' => $this->fine($config),
                    'assign_date' => Carbon::now()->format('Y-m-d'),
                    'due_date' => $row['due_date'],
                    'note' => $note,
                    'status' => 0,
                    'created_by' => $userId,
                ]);

                try {
                    (new StudentCreditService())->autoApplyCreditsToNewFee($fee);
                } catch (\Throwable $e) {
                    Log::warning('Could not apply credit to a newly raised fee: ' . $e->getMessage(), ['fee_id' => $fee->id]);
                }

                $created[] = $fee->fresh();
            }
        });

        if ($plan->isEmpty() && !optional($enrollment->semester)->is_resit) {
            Log::warning('No fees configured for this semester, nor for the same semester of Year 1: the student owes nothing for it', [
                'enrollment_id' => $enrollment->id, 'program_id' => $enrollment->program_id, 'semester_id' => $enrollment->semester_id,
            ]);
        }

        return ['created' => $created, 'skipped' => $plan->where('exists', true)->count(), 'nothing_configured' => $plan->isEmpty()];
    }

    protected function dueDate(ProgramSemesterFee $config, Semester $semester): string
    {
        if ($config->due_month && $config->due_day) {
            $due = Carbon::create((int) date('Y'), (int) $config->due_month, (int) $config->due_day);

            return ($due->isPast() ? $due->addYear() : $due)->format('Y-m-d');
        }

        return Carbon::now()->addDays((int) $semester->semester_type === 1 ? 30 : 60)->format('Y-m-d');
    }

    protected function fine(ProgramSemesterFee $config): float
    {
        if (!$config->fine_amount || !$config->fine_type) {
            return 0.0;
        }

        return $config->fine_type === 'percentage'
            ? round(((float) $config->amount * (float) $config->fine_amount) / 100, 2)
            : (float) $config->fine_amount;
    }
}
