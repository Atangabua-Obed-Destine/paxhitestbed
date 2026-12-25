<?php

namespace App\Services\Audit;

/**
 * What the audit trail must never hold or show: passwords, keys, codes, and
 * the numbers that keep exam scripts anonymous. The line still says that the
 * field changed.
 */
class Secrets
{
    public const HIDDEN = '(hidden)';

    private const FIELD = '/(^|_)(password|password_text|passwd|secret|token|api_key|nexmo_key|private_key|access_key|pin|otp|ciphertext|anonymous_code)($|_)/i';

    /** What a person types into a form is judged more widely than a column. */
    private const TYPED = '/pass(word|wd|code)|secret|token|(^|[_-])(key|pin|otp|cvv|signature)$/i';

    private const HARMLESS = ['must_change_password'];

    public static function is(string $field): bool
    {
        return !in_array($field, self::HARMLESS, true) && preg_match(self::FIELD, $field) === 1;
    }

    public static function hide(?array $values, bool $typed = false): ?array
    {
        if ($values === null) {
            return null;
        }

        foreach ($values as $field => $value) {
            if (self::is((string) $field) || ($typed && preg_match(self::TYPED, (string) $field))) {
                $values[$field] = $value === null || $value === '' ? null : self::HIDDEN;
            } elseif (is_array($value)) {
                $values[$field] = self::hide($value, $typed);
            } elseif (is_string($value) && isset($value[1]) && ($value[0] === '{' || $value[0] === '[') && is_array($inside = json_decode($value, true))) {
                // settings packed into one field can hold a key as well
                $clean = self::hide($inside, $typed);
                if ($clean !== $inside) {
                    $values[$field] = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
        }

        return $values;
    }

    /** A reset link or a one-time pass in an address opens an account. */
    public static function url(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = preg_replace('/([?&][^=&]*(?:token|signature|secret|password|key|pin|otp|code)[^=&]*=)[^&]*/i', '$1' . self::HIDDEN, $url);

        return preg_replace('#/(reset|impersonate|verify)/[A-Za-z0-9]{20,}#', '/$1/' . self::HIDDEN, $url);
    }
}
