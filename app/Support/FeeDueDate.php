<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * The calendar date a fee configured as "due on day D of month M" falls on,
 * for a student enrolled in a given academic year.
 *
 * The day and month fall within that academic year: on or after the year's
 * start date, else the following calendar year (a 1 Sep start makes 15 Dec
 * 2026 and 4 Mar 2027).
 *
 * Two copies of this used to exist. One took `$semester->year` - the
 * programme year, "1", "2" or "3" - as the calendar year, so the fee fell due
 * in year 0001 (68 instalment fees at SAHIK, Oct-Nov 2026). One rule now, used
 * by the student and the application screens alike.
 */
class FeeDueDate
{
    /**
     * @param object|null $session anything with a start_date (an academic Session)
     */
    public static function inAcademicYear($session, int $month, int $day): string
    {
        $yearStart = $session && !empty($session->start_date)
            ? Carbon::parse($session->start_date)->startOfDay()
            : now()->startOfDay();

        $due = Carbon::createFromDate($yearStart->year, $month, $day)->startOfDay();

        if ($due->lt($yearStart)) {
            $due->addYear();
        }

        return $due->format('Y-m-d');
    }
}
