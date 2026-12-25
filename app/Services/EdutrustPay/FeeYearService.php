<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;
use EdutrustPay\Contract\Money;

/**
 * The fee position for the academic year a month falls in, as at the end of
 * that month: what is expected, collected, still owed and overpaid, class by
 * class and fee by fee, and how many students have paid. No student is named.
 *
 * Fees on an enrolment in the session the month falls in (the latest one
 * started by month end, as for students). Which of them count, and what each
 * had received by the end of the month, is said once for every part of the
 * report in FeePositions.
 *
 * Expected is what the fees report calls the total: the fee, plus any fine,
 * less any discount. Owed and overpaid are worked out fee by fee, so one
 * student's overpayment never hides another's debt, as in the fees report's
 * "remaining" and "overpaid".
 *
 * A fee can have less than nothing on it (FeePositions). Where that leaves a
 * whole row below zero, which the contract does not take, nothing is collected
 * on it and what is missing stands under overpaid: what is owed stays right.
 */
class FeeYearService
{
    private string $period;

    private string $end;

    public function __construct(string $period, private ?FeePositions $fees = null)
    {
        $this->fees ??= new FeePositions();
        $this->period = $period;
        // The month in progress stands at today, like everything owed.
        $this->end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth()->min(Carbon::today())->toDateString();
    }

    /**
     * @return array{
     *     session: string,
     *     rows: list<array{level: string, category: string, expected: Money, collected: Money, owed: Money, overpaid: Money}>,
     *     students: array{paid: int, part_paid: int, not_paid: int, not_charged: int}
     * }|null  null before any session has started, or any fee of it was billed
     */
    public function position(): ?array
    {
        $people = new PeopleSummaryService($this->period);
        $session = $people->session();

        if (! $session) {
            return null;
        }

        $rows = [];
        $students = [];

        foreach ($this->fees->at($this->end) as $fee) {
            if ($fee->session_id !== (int) $session->id) {
                continue;
            }

            $level = trim((string) $fee->level) !== '' ? (string) $fee->level : 'No programme';
            $category = trim((string) $fee->category) !== '' ? (string) $fee->category : 'Uncategorised';
            $key = $level."\x1F".$category;

            $rows[$key] ??= ['level' => $level, 'category' => $category, 'expected' => 0, 'collected' => 0, 'owed' => 0, 'overpaid' => 0];
            $rows[$key]['expected'] += $fee->expected;
            $rows[$key]['collected'] += $fee->collected;
            $rows[$key]['owed'] += $fee->owed;
            $rows[$key]['overpaid'] += $fee->overpaid;

            $students[$fee->student_id] ??= ['collected' => 0, 'owed' => 0];
            $students[$fee->student_id]['collected'] += $fee->collected;
            $students[$fee->student_id]['owed'] += $fee->owed;
        }

        // Nothing billed is no position at all, not a position of nought.
        if ($rows === []) {
            return null;
        }

        foreach ($rows as &$row) {
            $row['overpaid'] -= min(0, $row['collected']);
            $row['collected'] = max(0, $row['collected']);
        }

        unset($row);

        $counts = ['paid' => 0, 'part_paid' => 0, 'not_paid' => 0, 'not_charged' => 0];

        foreach ($students as $money) {
            $counts[$money['owed'] === 0 ? 'paid' : ($money['collected'] > 0 ? 'part_paid' : 'not_paid')]++;
        }

        // On the roll for the session, but no fee at all.
        $counts['not_charged'] = count(array_diff_key($people->studentProgrammes(), $students));

        return [
            'session' => (string) $session->title,
            'rows' => array_values(array_map(fn (array $row) => [
                'level' => $row['level'],
                'category' => $row['category'],
                'expected' => Cents::money($row['expected']),
                'collected' => Cents::money($row['collected']),
                'owed' => Cents::money($row['owed']),
                'overpaid' => Cents::money($row['overpaid']),
            ], $rows)),
            'students' => $counts,
        ];
    }
}
