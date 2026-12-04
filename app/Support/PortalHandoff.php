<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A one-time pass that carries "this admin is impersonating this student"
 * from the staff address to the student address (config/portals.php).
 *
 * Each address keeps its own session, so signing a student in on
 * staff.<school> did nothing on student.<school>, and the admin landed on the
 * student login. The pass is random, works once, and lasts a minute; the
 * student address still checks the admin may impersonate before using it.
 */
class PortalHandoff
{
    private const TTL_SECONDS = 60;

    public static function issue(int $adminId, int $studentId): string
    {
        $token = Str::random(48);
        Cache::put(self::key($token), ['admin' => $adminId, 'student' => $studentId], self::TTL_SECONDS);

        return $token;
    }

    /** The grant, once: a second use, or one after a minute, gets null. */
    public static function consume(string $token): ?array
    {
        if (strlen($token) !== 48) {
            return null;
        }
        $grant = Cache::pull(self::key($token));

        return is_array($grant) ? $grant : null;
    }

    private static function key(string $token): string
    {
        return 'portal-handoff:' . hash('sha256', $token);
    }
}
