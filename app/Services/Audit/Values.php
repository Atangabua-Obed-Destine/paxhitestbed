<?php

namespace App\Services\Audit;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Query\Expression;

/** Values on their way into the audit trail, and whether two of them are really different. */
class Values
{
    private const LONGEST = 20000;

    public static function plain($value)
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format($value->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof Expression) {
            return '(' . __('worked out by the database') . ')';
        }
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }
        if (is_object($value)) {
            $value = method_exists($value, '__toString') ? (string) $value : (array) $value;
        }
        if (is_string($value) && mb_strlen($value) > self::LONGEST) {
            return mb_substr($value, 0, self::LONGEST) . ' … (' . __('cut') . ')';
        }

        return $value;
    }

    /** "5000" and 5000.00 are the same money, and nothing became nothing. */
    public static function same($a, $b): bool
    {
        $a = self::plain($a);
        $b = self::plain($b);

        if (($a === null || $a === '') && ($b === null || $b === '')) {
            return true;
        }
        if (is_bool($a)) {
            $a = (int) $a;
        }
        if (is_bool($b)) {
            $b = (int) $b;
        }
        if (is_array($a) || is_array($b)) {
            return self::decode($a) == self::decode($b);
        }
        if ($a === null || $b === null || $a === '' || $b === '') {
            return false;
        }
        if ((string) $a === (string) $b) {
            return true;
        }
        if (is_numeric($a) && is_numeric($b) && !self::isCode($a) && !self::isCode($b)) {
            return abs((float) $a - (float) $b) < 0.000001;
        }
        if (is_string($a) && is_string($b)) {
            $day = '/^\d{4}-\d{2}-\d{2}/';
            if (preg_match($day, $a) && preg_match($day, $b)) {
                return str_replace(' 00:00:00', '', $a) === str_replace(' 00:00:00', '', $b);
            }
            if (in_array($a[0], ['{', '['], true) && in_array($b[0], ['{', '['], true)) {
                return self::decode($a) == self::decode($b);
            }
        }

        return false;
    }

    /** What a line holds: an array, whether it was packed once or twice. */
    public static function decode($json): array
    {
        for ($i = 0; $i < 2 && is_string($json); $i++) {
            $json = json_decode($json, true);
        }

        return is_array($json) ? $json : [];
    }

    /** 0677… and 007 are written like numbers and are not. */
    private static function isCode($v): bool
    {
        return is_string($v) && strlen($v) > 1 && $v[0] === '0' && $v[1] !== '.';
    }
}
