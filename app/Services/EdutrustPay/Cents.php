<?php

namespace App\Services\EdutrustPay;

use EdutrustPay\Contract\Money;

/**
 * Amounts as whole cents while they are being added up, so no sum drifts, and
 * as the contract's decimal strings once they are sent.
 */
final class Cents
{
    /** A database amount in cents, rounded once. */
    public static function of($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function money(int $cents): Money
    {
        return Money::of(sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100));
    }
}
