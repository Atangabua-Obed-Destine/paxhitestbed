<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which months a reporting job looks at.
 *
 * Every month already sent, and the current and the previous school year, so a
 * correction made in an old month reaches the console the night after. Looking
 * at a month is cheap and one that has not changed is not sent again.
 *
 * Months before the first entry in the accounts are never sent for the first
 * time: a school that was not here yet did not have an empty month. A school
 * that keeps no accounts here at all has only the last months looked at.
 *
 * With $toDate the month in progress as well. It goes out as provisional, goes
 * again whenever it changes, and its report goes once more after it has ended.
 */
final class ReportingMonths
{
    /**
     * @param  string  $kind  outbox kind
     * @param  int  $atLeast  the last so many finished months, whatever else
     * @return list<string> YYYY-MM, oldest first
     */
    public static function toCheck(string $kind, int $atLeast = 1, bool $toDate = false): array
    {
        $last = Carbon::now()->startOfMonth()->subMonth();
        $from = $last->copy()->subMonths(max(1, $atLeast) - 1)->format('Y-m');

        if ($books = self::booksStart()) {
            $from = max(min($from, self::previousYearStarts() ?? '9999-99'), $books);
        }

        $months = [];

        for ($month = Carbon::createFromFormat('!Y-m', $from); $month->lte($last); $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        $sent = EdutrustPayOutbox::query()->where('kind', $kind)->whereNotNull('period')
            ->where('period', '<=', $last->format('Y-m'))->distinct()->pluck('period')->all();

        if ($toDate) {
            $months[] = Carbon::now()->format('Y-m');
        }

        $months = array_values(array_unique(array_merge($months, $sent)));
        sort($months);

        return $months;
    }

    /** The month the school year before the current one started in. */
    private static function previousYearStarts(): ?string
    {
        $starts = DB::table('sessions')->whereDate('start_date', '<=', Carbon::today()->toDateString())
            ->orderByDesc('start_date')->limit(2)->pluck('start_date');

        return $starts->isEmpty() ? null : substr((string) $starts->last(), 0, 7);
    }

    /** The month of the first entry in the accounts. */
    private static function booksStart(): ?string
    {
        $first = DB::table('journal_entries')->where('is_posted', 1)->whereNull('deleted_at')->min('entry_date');

        return $first ? substr((string) $first, 0, 7) : null;
    }
}
