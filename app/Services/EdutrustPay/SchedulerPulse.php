<?php

namespace App\Services\EdutrustPay;

use Carbon\Carbon;

/**
 * Whether the scheduler is actually running on this computer.
 *
 * Reports are built and delivered by scheduled jobs, and the scheduler only
 * runs if the server has been told to start it every minute (cron on Linux,
 * Task Scheduler on Windows). When nobody has done that, nothing fails and
 * nothing is logged: the institution simply never reports, and from the
 * console it looks like a school that went quiet.
 *
 * So every `schedule:run`, and every reporting job started on its own, leaves a
 * timestamp in a small file, and the EdutrustPay settings screen reads it back.
 * A file rather than the cache, so the answer does not depend on which cache
 * driver this install uses.
 */
class SchedulerPulse
{
    /** Minutes without a run before the scheduler counts as stopped. */
    public const STALE_AFTER_MINUTES = 10;

    /** The jobs this computer may start one by one. */
    public const JOBS = ['edutrustpay:report', 'edutrustpay:daybook', 'edutrustpay:budget-sheet', 'edutrustpay:flush', 'edutrustpay:heartbeat'];

    /** The same when the jobs are started one by one: delivery is hourly. */
    public const JOBS_STALE_AFTER_MINUTES = 150;

    public static function path(): string
    {
        return storage_path('app/edutrustpay-scheduler-pulse');
    }

    /** `schedule:run` was started. */
    public static function beat(): void
    {
        @file_put_contents(self::path(), (string) time());
    }

    /**
     * One of the reporting jobs was started on its own, as Windows tasks do that
     * run each job directly and never `schedule:run`.
     */
    public static function jobBeat(): void
    {
        @file_put_contents(self::path().'-jobs', (string) time());
    }

    public static function lastSeen(): ?Carbon
    {
        $times = array_filter([self::read(self::path()), self::read(self::path().'-jobs')]);

        return $times === [] ? null : Carbon::createFromTimestamp(max($times));
    }

    private static function read(string $path): int
    {
        return is_file($path) ? (int) trim((string) @file_get_contents($path)) : 0;
    }

    /**
     * @return 'running'|'stopped'|'never'
     */
    public static function state(): string
    {
        [$scheduler, $jobs] = [self::read(self::path()), self::read(self::path().'-jobs')];
        $fresh = fn (int $time, int $minutes) => $time > now()->subMinutes($minutes)->getTimestamp();

        return match (true) {
            $fresh($scheduler, self::STALE_AFTER_MINUTES) => 'running',
            // Started by the scheduler, a job says nothing more than the scheduler did.
            $fresh($jobs, self::JOBS_STALE_AFTER_MINUTES) && $jobs - $scheduler > 60 * self::STALE_AFTER_MINUTES => 'running',
            $scheduler + $jobs > 0 => 'stopped',
            default => 'never',
        };
    }
}
