<?php

namespace App\Services\Activity;

use App\Models\ActivitySetting;
use Illuminate\Support\Facades\Cache;

/**
 * The activity bubble: one floating button on every staff, student and
 * applicant page that lists what needs the person now, what they left
 * unfinished, what is in progress and reminders — each with one button — and
 * holds the "Ask" box. Modelled on PosInnova's activity widget.
 *
 * The list for each portal comes from StaffActivity, StudentActivity and
 * ApplicantActivity; the page draws it once and the bubble asks again every
 * `poll` seconds (GET admin/activity, student/activity, application/activity).
 */
class Activity
{
    public const PORTALS = ['staff', 'student', 'applicant'];

    /** Seconds between two asks from the page. */
    public const POLL = ['staff' => 30, 'student' => 30, 'applicant' => 60];

    /** One answer is reused this long, so several open tabs cost one count. */
    public const CACHE_SECONDS = 25;

    /**
     * One line of the list. `n` lets the bubble chime when a count grows; `snooze` offers "Later";
     * `task` opens that quick task in the bubble instead of going to `url` (kept as the way there
     * when the task is not on the page).
     */
    public static function item(string $key, string $group, string $icon, string $color, string $title, string $sub,
        ?string $label, ?string $url, ?int $n = null, ?string $peek = null, bool $snooze = false, ?string $task = null): array
    {
        return compact('key', 'group', 'icon', 'color', 'title', 'sub', 'label', 'url', 'n', 'peek', 'snooze', 'task');
    }

    /** {items, needs, total, poll} for the signed-in person of a portal. */
    public static function build(string $portal, $person, bool $fresh = false): array
    {
        $key = 'activity:' . $portal . ':' . $person->getKey();
        $make = function () use ($portal, $person) {
            $items = static::source($portal)->items($person);

            return [
                'items' => $items,
                'needs' => count(array_filter($items, fn ($i) => $i['group'] === 'now')),
                'total' => count($items),
                'poll' => static::POLL[$portal],
            ];
        };

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, static::CACHE_SECONDS, $make);
    }

    /**
     * What a page draws the bubble with: the list if it is in the cache, else
     * an empty one marked `pending`, which the bubble fetches as soon as the
     * page is up. Working the list out can take a second; a page never waits.
     */
    public static function forPage(string $portal, $person): array
    {
        return Cache::get('activity:' . $portal . ':' . $person->getKey())
            ?? ['items' => [], 'needs' => 0, 'total' => 0, 'poll' => static::POLL[$portal], 'pending' => true];
    }

    /** Footer shortcuts for the person. */
    public static function links(string $portal, $person): array
    {
        try {
            return static::source($portal)->links($person);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** May this person use "Ask"? (switched on for the portal and a key set) */
    public static function askOn(string $portal): bool
    {
        try {
            return (bool) config('services.gemini.api_key') && ActivitySetting::current()->askOn($portal);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function source(string $portal)
    {
        return match ($portal) {
            'staff' => app(StaffActivity::class),
            'student' => app(StudentActivity::class),
            'applicant' => app(ApplicantActivity::class),
        };
    }
}
