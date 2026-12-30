<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Regions, religions and nationalities as people typed them, brought back to
 * one name for counting. "Southwest", "South West" and "Southweat" are one
 * region. The records themselves are never changed.
 */
class TypedNames
{
    public const REGIONS = [
        'Adamawa' => ['adamaoua', 'ngaoundere'],
        'Centre' => ['center', 'yaounde'],
        'East' => ['est', 'bertoua'],
        'Far North' => ['extremenord', 'maroua'],
        'Littoral' => ['douala', 'nkongsamba', 'edea'],
        'North' => ['nord', 'garoua'],
        'North West' => ['nordouest', 'nw', 'nwr', 'bamenda', 'kumbo'],
        'South' => ['sud', 'ebolowa', 'kribi'],
        'South West' => ['sudouest', 'sw', 'swr', 'buea', 'kumba', 'limbe', 'mamfe', 'tiko', 'muyuka'],
        'West' => ['ouest', 'bafoussam', 'dschang'],
    ];

    /** The region meant, or null when it cannot be told. */
    public static function region(?string $typed, array $titles = []): ?string
    {
        $key = self::key($titles[trim((string) $typed)] ?? $typed);
        $key = preg_replace('/(region|province|cameroon|cameroun)+$|^(region|province)(of|du|de|the)*/', '', $key);
        if ($key === '') {
            return null;
        }

        $known = [];
        foreach (self::REGIONS as $name => $others) {
            foreach ([self::key($name), ...$others] as $k) {
                $known[$k] = $name;
            }
        }

        return $known[$key] ?? self::nearest($key, $known);
    }

    /**
     * The religion meant. A number is the school's own list; a word is matched
     * to that list, and otherwise kept as its own church.
     *
     * @param array $titles id => title, the school's list
     */
    public static function religion(?string $typed, array $titles): ?string
    {
        $typed = trim((string) $typed);
        if ($typed === '' || $typed === '0') {
            return null;
        }
        if (isset($titles[$typed])) {
            return $titles[$typed];
        }
        if (ctype_digit($typed)) {
            return null; // taken off the list since
        }

        $words = preg_replace('/\s+/', ' ', $typed);
        $key = self::religionKey($words);
        $known = [];
        foreach ($titles as $title) {
            $known[self::key($title)] = $title;
        }
        foreach (['romancatholic' => 'catholic', 'catholique' => 'catholic', 'islam' => 'muslim', 'moslem' => 'muslim', 'musulman' => 'muslim', 'pcc' => 'presbyterian', 'cbc' => 'baptist'] as $other => $k) {
            if (isset($known[$k])) {
                $known[$other] = $known[$k];
            }
        }

        return $known[$key] ?? self::nearest($key, $known) ?? ($words === mb_strtoupper($words) || $words === mb_strtolower($words) ? Str::title(mb_strtolower($words)) : $words);
    }

    /** "Apostolic Church" and "Apostolic" are one; "Church of Christ" is its own. */
    public static function religionKey(string $name): string
    {
        return self::key(preg_replace('/(\s+(church|mission|eglise))+\s*$/i', '', $name));
    }

    public static function nationality(?string $typed): ?string
    {
        $key = self::key($typed);
        if ($key === '' || ctype_digit($key)) {
            return null;
        }

        return str_starts_with($key, 'camero') ? 'Cameroonian' : Str::title(mb_strtolower(trim((string) $typed)));
    }

    /** Letters and figures only, without accents or capitals. */
    public static function key(?string $typed): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii((string) $typed)));
    }

    /**
     * One wrong, missing or extra letter, and only in a long word with one
     * possible answer: "west" and "east" are one letter apart too.
     */
    private static function nearest(string $key, array $known): ?string
    {
        if (strlen($key) < 7) {
            return null;
        }
        $found = [];
        foreach ($known as $k => $name) {
            if (strlen((string) $k) >= 7 && levenshtein($key, (string) $k) <= 1) {
                $found[$name] = $name;
            }
        }

        return count($found) === 1 ? reset($found) : null;
    }
}
