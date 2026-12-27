<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Whether the season's greeting shows today, and which half of it leads:
 * Christmas until 31 December, the new year from 1 January. The days are in
 * config/festive.php.
 */
class Festive
{
    public static function on(): bool
    {
        if (!config('festive.enabled')) {
            return false;
        }

        $today = now()->toDateString();

        return $today >= config('festive.from') && $today <= config('festive.until');
    }

    public static function year(): int
    {
        return (int) config('festive.year');
    }

    /** Midnight, by the school's clock. */
    public static function newYear(): Carbon
    {
        return Carbon::create(self::year(), 1, 1, 0, 0, 0, config('app.timezone'));
    }

    public static function isNewYear(): bool
    {
        return now()->gte(self::newYear());
    }

    /** A greeting that was closed comes back once, when the new year does. */
    public static function key(): string
    {
        return 'festive-' . self::year() . (self::isNewYear() ? '-newyear' : '-christmas');
    }

    /** Address of one of its two files, new whenever the file changes. */
    public static function asset(string $file): string
    {
        $path = public_path('festive/' . $file);

        return asset('festive/' . $file) . '?v=' . (is_file($path) ? filemtime($path) : self::year());
    }
}
