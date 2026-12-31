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
 * So every `schedule:run`, and every hourly delivery started on its own, leaves a
 * timestamp in a small file, and the EdutrustPay settings screen reads it back.
 * A file rather than the cache, so the answer does not depend on which cache
 * driver this install uses.
 *
 * Whoever sets a school up runs the same commands by hand. So "running" is said
 * only of what has come back in its own time, the scheduler within minutes and
 * the delivery an hour later: a school where nothing is set up must not look
 * fine because somebody tried it once.
 */
class SchedulerPulse
{
    /** Minutes without a run before the scheduler counts as stopped. */
    public const STALE_AFTER_MINUTES = 10;

    /** Of the jobs a computer may start one by one, the one that tells: it comes every hour, the others once a day. */
    public const HOURLY = 'edutrustpay:flush';

    /** The same when the jobs are started one by one. */
    public const JOBS_STALE_AFTER_MINUTES = 150;

    /** An hour, give or take the minutes a busy computer needs. */
    private const AN_HOUR_IN_MINUTES = [55, 65];

    /** How long what has come regularly is still believed after a night, a weekend or a week without power. */
    private const BELIEVED_FOR_DAYS = 7;

    public static function path(): string
    {
        return storage_path('app/edutrustpay-scheduler-pulse');
    }

    /** `schedule:run` was started. */
    public static function beat(): void
    {
        self::mark(self::path(), 0.5, self::STALE_AFTER_MINUTES);
    }

    /**
     * The delivery was started on its own, as Windows tasks do that run each job
     * directly and never `schedule:run`. Not when the scheduler has just run: it
     * is then the one that started it.
     */
    public static function jobBeat(): void
    {
        if (! self::read(self::path())[0]?->gt(now()->subMinutes(self::STALE_AFTER_MINUTES))) {
            self::mark(self::path().'-jobs', ...self::AN_HOUR_IN_MINUTES);
        }
    }

    public static function lastSeen(): ?Carbon
    {
        return self::reporting()['seen'];
    }

    /**
     * 'once': something started them a moment ago, and it is not known yet
     * whether it will come back.
     *
     * @return 'running'|'stopped'|'once'|'never'
     */
    public static function state(): string
    {
        return self::reporting()['state'];
    }

    /** @return array{state: 'running'|'stopped'|'once'|'never', by: 'scheduler'|'jobs', seen: ?Carbon} */
    public static function reporting(): array
    {
        $scheduler = self::regularity('scheduler', self::path(), self::STALE_AFTER_MINUTES);
        $jobs = self::regularity('jobs', self::path().'-jobs', self::JOBS_STALE_AFTER_MINUTES);

        // What runs, else what used to run and stopped, else what was tried once.
        $says = fn (array $one) => [array_search($one['state'], ['never', 'once', 'stopped', 'running'], true), $one['seen']?->getTimestamp() ?? 0];

        return $says($jobs) > $says($scheduler) ? $jobs : $scheduler;
    }

    /** @return array{state: 'running'|'stopped'|'once'|'never', by: string, seen: ?Carbon} */
    private static function regularity(string $by, string $path, int $staleAfter): array
    {
        [$last, $regular] = self::read($path);

        $state = match (true) {
            $last !== null && $last->gt(now()->subMinutes($staleAfter)) => $regular?->gt(now()->subDays(self::BELIEVED_FOR_DAYS)) ? 'running' : 'once',
            $regular !== null => 'stopped',
            // Started by hand some time ago, and by nothing since.
            default => 'never',
        };

        return ['state' => $state, 'by' => $by, 'seen' => $state === 'never' ? null : $last];
    }

    /** Write down that it came now, and whether that is as long after the last time as it should be. */
    private static function mark(string $path, float $atLeast, float $atMost): void
    {
        [$last, $regular] = self::read($path);
        $minutes = $last === null ? null : (now()->getTimestamp() - $last->getTimestamp()) / 60;

        if ($minutes !== null && $minutes >= $atLeast && $minutes <= $atMost) {
            $regular = now();
        }

        @file_put_contents($path, now()->getTimestamp().' '.($regular?->getTimestamp() ?? 0));
    }

    /** @return array{?Carbon, ?Carbon} when it last came, and when it last came in its own time */
    private static function read(string $path): array
    {
        $times = is_file($path) ? array_map('intval', explode(' ', trim((string) @file_get_contents($path)))) : [0];
        // Earlier versions wrote the first time only: every minute for the scheduler, after any job for the other.
        $times[1] ??= $path === self::path() ? $times[0] : 0;

        return array_map(fn (int $time) => $time > 0 ? Carbon::createFromTimestamp($time) : null, array_slice($times, 0, 2));
    }
}
