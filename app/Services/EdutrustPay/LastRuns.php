<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;

/**
 * How the last run of each nightly job went.
 *
 * A month that could not be prepared used to leave nothing behind but a line on
 * a screen nobody was looking at. Now the last result of each job is kept: the
 * settings page shows it, the check-in says it in a few words, and the hourly
 * delivery tries again (EdutrustPayFlush). A night the computer was off, or its
 * database was not up yet, is made good the same way.
 *
 * In small files rather than the database, because a database that does not
 * answer is one of the things to be told about.
 */
class LastRuns
{
    /** Outbox kind => the command that prepares it. */
    public const JOBS = [
        'report' => 'edutrustpay:report',
        'daybook' => 'edutrustpay:daybook',
        'budget_sheet' => 'edutrustpay:budget-sheet',
    ];

    /** How the nightly jobs are run (App\Console\Kernel). */
    public const NIGHTLY = ['--months' => 3, '--to-date' => true];

    /** The daily check-in, kept beside them: only when it was last made. */
    private const CHECK_IN = 'check_in';

    /** The daily check-in goes at half past five; from six on it was missed. */
    private const CHECK_IN_FROM_HOUR = 6;

    /** Runs in one day before the rest is left for the night. */
    private const RUNS_A_DAY = 6;

    /** Just under the hour between two deliveries. */
    private const TRY_AGAIN_AFTER_MINUTES = 45;

    /** A nightly job not seen for this long missed its night. */
    private const MISSED_AFTER_HOURS = 25;

    /**
     * Keep how a run went.
     *
     * @param  list<string>  $months  the months it looked at
     * @param  int  $sent  how many of them needed to go
     * @param  list<array{month: ?string, detail: string}>  $problems  a null month means the whole run
     * @param  array<string, mixed>|null  $arguments  how the nightly run was started; null for a run of a few months
     * @param  list<string>  $remarks  what to know about the figures, in plain words
     */
    public static function record(string $job, array $months, int $sent, array $problems, ?array $arguments, array $remarks = []): void
    {
        $before = self::of($job) ?? [];
        $now = Carbon::now();

        // A run of a few months says nothing about the others, nor about the night.
        if ($arguments === null) {
            $others = array_filter($before['problems'] ?? [], fn (array $p) => $p['month'] === null || ! in_array($p['month'], $months, true));
            $problems = array_merge($others, $problems);
        }

        self::write($job, [
            'problems' => array_map(fn (array $p) => ['month' => $p['month'], 'detail' => mb_substr($p['detail'], 0, 1000)], array_values($problems)),
            'last_good' => $problems === [] ? $now->toIso8601String() : ($before['last_good'] ?? null),
            'tried_at' => $now->toIso8601String(),
            'runs' => self::isToday($before['tried_at'] ?? null) ? ($before['runs'] ?? 0) + 1 : 1,
        ] + ($arguments === null ? [] : [
            'at' => $now->toIso8601String(),
            'checked' => count($months),
            'sent' => $sent,
            'arguments' => $arguments,
            'remarks' => $remarks,
        ]) + $before);
    }

    /** @return array{at: ?string, checked: int, sent: int, problems: list<array{month: ?string, detail: string}>, remarks: list<string>, last_good: ?string}|null  null when it never ran */
    public static function of(string $job): ?array
    {
        $kept = is_file(self::file($job)) ? json_decode((string) @file_get_contents(self::file($job)), true) : null;

        return is_array($kept) ? $kept + ['at' => null, 'checked' => 0, 'sent' => 0, 'problems' => [], 'remarks' => [], 'last_good' => null] : null;
    }

    /**
     * The jobs to run now, and for which months: what could not be prepared
     * last time, once the hour is over, and a job that missed its night.
     *
     * A job seen here for the first time is only written down. It runs when a
     * night has gone by without it, so a delivery stays a delivery.
     *
     * @return array<string, array{months: list<string>, arguments: array<string, mixed>}> no months: all of them
     */
    public static function due(): array
    {
        $due = [];

        foreach (array_keys(self::JOBS) as $job) {
            $last = self::of($job);

            if ($last === null) {
                self::write($job, ['waiting_since' => Carbon::now()->toIso8601String()]);

                continue;
            }

            $months = array_column($last['problems'], 'month');
            $seen = $last['at'] ?? $last['waiting_since'] ?? $last['tried_at'];
            $missed = Carbon::parse($seen)->lte(Carbon::now()->subHours(self::MISSED_AFTER_HOURS));
            $rested = ! isset($last['tried_at']) || Carbon::parse($last['tried_at'])->lte(Carbon::now()->subMinutes(self::TRY_AGAIN_AFTER_MINUTES));
            $left = ! self::isToday($last['tried_at'] ?? null) || $last['runs'] < self::RUNS_A_DAY;

            if (($missed || $months !== []) && $rested && $left) {
                $due[$job] = [
                    'months' => $missed || in_array(null, $months, true) ? [] : $months,
                    'arguments' => $last['arguments'] ?? self::NIGHTLY,
                ];
            }
        }

        return $due;
    }

    /** The daily check-in was made. */
    public static function checkedIn(): void
    {
        self::write(self::CHECK_IN, ['at' => Carbon::now()->toIso8601String()]);
    }

    /**
     * Whether it is six and no check-in was made today: the computer was off at
     * half past five. By the clock of the school and not by the hours gone by, or
     * it would come later every day, and on some days not at all. Seen here for
     * the first time it counts from the last one the console took, or from now in
     * a school just set up.
     */
    public static function checkInDue(): bool
    {
        if (self::of(self::CHECK_IN) === null) {
            self::write(self::CHECK_IN, ['at' => Carbon::parse(EdutrustPayOutbox::where('kind', 'heartbeat')->max('delivered_at') ?? Carbon::now())->toIso8601String()]);
        }

        $last = self::of(self::CHECK_IN)['at'] ?? null;

        return $last !== null && ! self::isToday($last) && Carbon::now()->hour >= self::CHECK_IN_FROM_HOUR;
    }

    /**
     * What to tell the console with the check-in, or null when every job did
     * its work. Plain words only: the error itself stays here.
     */
    public static function note(): ?string
    {
        $parts = [];

        foreach (array_keys(self::JOBS) as $job) {
            if ($problems = self::of($job)['problems'] ?? []) {
                $parts[] = self::name($job).self::monthsInWords($problems);
            }
        }

        return $parts === [] ? null
            : mb_substr('Alive, but this could not be prepared here: '.implode('; ', $parts).'. It is tried again during the day.', 0, 255);
    }

    /**
     * What to say when a nightly job was last started without --to-date, as a
     * Windows task made for an older version does. Nothing fails then: the month
     * in progress is only never sent. Null when each was started with it.
     */
    public static function leftOutThisMonth(): ?string
    {
        $jobs = array_filter(array_keys(self::JOBS), fn (string $job) => isset(self::of($job)['arguments']) && empty(self::of($job)['arguments']['--to-date']));

        return $jobs === [] ? null
            : 'Only months that have ended are sent. Last started without --to-date: '.implode(', ', array_map([self::class, 'name'], $jobs))
                .'. Add --to-date to the end of the command in the tasks that start them.';
    }

    /** @param  list<array{month: ?string, detail: string}>  $problems */
    public static function monthsInWords(array $problems): string
    {
        $months = array_column($problems, 'month');

        return match (true) {
            in_array(null, $months, true) => '',
            count($months) === 1 => ' for '.Carbon::createFromFormat('!Y-m', $months[0])->format('F Y'),
            default => ' for '.count($months).' months',
        };
    }

    /**
     * Months by name, those that follow each other as "October 2025 to March 2026".
     *
     * @param  list<string>  $months  YYYY-MM, oldest first
     */
    public static function namesOf(array $months): string
    {
        $runs = [];

        foreach ($months as $month) {
            $at = Carbon::createFromFormat('!Y-m', $month);
            $last = array_key_last($runs);

            if ($last !== null && $runs[$last][1]->copy()->addMonth()->eq($at)) {
                $runs[$last][1] = $at;
            } else {
                $runs[] = [$at, $at];
            }
        }

        return implode(', ', array_map(fn (array $run) => $run[0]->format('F Y').($run[0]->eq($run[1]) ? '' : ' to '.$run[1]->format('F Y')), $runs));
    }

    public static function name(string $job): string
    {
        return ['report' => 'monthly report', 'daybook' => 'daybook', 'budget_sheet' => 'budget sheet'][$job] ?? $job;
    }

    private static function isToday(?string $at): bool
    {
        return $at !== null && Carbon::parse($at)->isSameDay(Carbon::now());
    }

    private static function file(string $job): string
    {
        return storage_path('app/edutrustpay-runs/'.$job.'.json');
    }

    private static function write(string $job, array $content): void
    {
        if (! is_dir(dirname(self::file($job)))) {
            @mkdir(dirname(self::file($job)), 0775, true);
        }

        @file_put_contents(self::file($job), json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }
}
