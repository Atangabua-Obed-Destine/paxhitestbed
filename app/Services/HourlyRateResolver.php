<?php

namespace App\Services;

use App\Models\HourlyRate;
use App\Models\Program;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rate a line of hours is paid at, when none is typed on the payroll.
 *
 * In this order:
 *  1. a rate on the rate card for this staff member (the most specific one
 *     that fits the line: programme, level, year of study, activity);
 *  2. the hourly rate on the staff record, for staff paid by the hour;
 *  3. a rate on the rate card for everybody (again the most specific).
 *
 * So a lecturer's own agreed rate beats the school's general rates, and a
 * rate the school sets for one of their courses beats their general rate.
 * A fixed-salary staff member's salary is a monthly amount, never an hourly
 * rate, so for them step 2 is skipped.
 *
 * Only rates in force for the month count: no start date, or a start date on
 * or before the month's last day. Between two rates with the same conditions
 * the later start date wins.
 */
class HourlyRateResolver
{
    /** How much each condition makes a rate more specific. */
    private const WEIGHT = ['program_id' => 8, 'degree_type_id' => 4, 'study_year' => 2, 'activity' => 1];

    /** @var array<string, Collection> rates in force, per month */
    private array $rates = [];

    /** @var array<int, ?int> */
    private array $degreeTypes = [];

    /** @var array<string, ?int> */
    private array $years = [];

    /**
     * @return array{rate: ?float, source: ?string, rule: ?HourlyRate, label: string}
     */
    public function resolve(User $user, ?int $subjectId, ?int $programId, string $activity, Carbon $month): array
    {
        $line = [
            'program_id' => $programId,
            'degree_type_id' => $programId ? $this->degreeType($programId) : null,
            'study_year' => ($programId && $subjectId) ? $this->studyYear($subjectId, $programId) : null,
            'activity' => $activity,
        ];

        $inForce = $this->inForce($month);

        $own = $this->best($inForce->where('user_id', $user->id), $line);
        if ($own) {
            return ['rate' => (float) $own->rate, 'source' => 'card', 'rule' => $own, 'label' => __('Rate card: :c', ['c' => $own->conditionsLabel()])];
        }

        if ((int) $user->salary_type === 2 && (float) $user->basic_salary > 0) {
            return ['rate' => round((float) $user->basic_salary, 2), 'source' => 'staff', 'rule' => null, 'label' => __('Hourly rate on the staff record')];
        }

        $general = $this->best($inForce->whereNull('user_id'), $line);
        if ($general) {
            return ['rate' => (float) $general->rate, 'source' => 'card', 'rule' => $general, 'label' => __('Rate card: :c', ['c' => $general->conditionsLabel()])];
        }

        return ['rate' => null, 'source' => null, 'rule' => null, 'label' => __('No rate found')];
    }

    /** The year of study a course is taught in, in a programme, when there is exactly one. */
    public function studyYear(int $subjectId, int $programId): ?int
    {
        $key = $subjectId . ':' . $programId;
        if (!array_key_exists($key, $this->years)) {
            $years = DB::table('enroll_subjects')
                ->join('enroll_subject_subject', 'enroll_subject_subject.enroll_subject_id', '=', 'enroll_subjects.id')
                ->join('semesters', 'semesters.id', '=', 'enroll_subjects.semester_id')
                ->where('enroll_subjects.program_id', $programId)
                ->where('enroll_subject_subject.subject_id', $subjectId)
                ->whereNotNull('semesters.year')
                ->distinct()
                ->pluck('semesters.year');

            $this->years[$key] = $years->count() === 1 ? (int) $years->first() : null;
        }

        return $this->years[$key];
    }

    private function degreeType(int $programId): ?int
    {
        if (!array_key_exists($programId, $this->degreeTypes)) {
            $this->degreeTypes[$programId] = Program::whereKey($programId)->value('degree_type_id');
        }

        return $this->degreeTypes[$programId] ? (int) $this->degreeTypes[$programId] : null;
    }

    private function inForce(Carbon $month): Collection
    {
        $key = $month->format('Y-m');
        if (!isset($this->rates[$key])) {
            $end = $month->copy()->endOfMonth()->toDateString();
            $this->rates[$key] = HourlyRate::with(['user', 'program', 'degreeType'])
                ->where('status', 1)
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $end))
                ->get();
        }

        return $this->rates[$key];
    }

    /** The most specific rate whose every condition fits the line. */
    private function best(Collection $rates, array $line): ?HourlyRate
    {
        return $rates
            ->filter(function (HourlyRate $r) use ($line) {
                foreach (array_keys(self::WEIGHT) as $field) {
                    if ($r->{$field} !== null && $r->{$field} !== '' && (string) $r->{$field} !== (string) $line[$field]) {
                        return false;
                    }
                }

                return true;
            })
            ->sort(function (HourlyRate $a, HourlyRate $b) {
                $score = fn (HourlyRate $r) => array_sum(array_map(
                    fn ($field, $w) => ($r->{$field} !== null && $r->{$field} !== '') ? $w : 0,
                    array_keys(self::WEIGHT),
                    self::WEIGHT
                ));

                return [$score($b), optional($b->effective_from)->timestamp ?? 0, $b->id]
                    <=> [$score($a), optional($a->effective_from)->timestamp ?? 0, $a->id];
            })
            ->first();
    }
}
