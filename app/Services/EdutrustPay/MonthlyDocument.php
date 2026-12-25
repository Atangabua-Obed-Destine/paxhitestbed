<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;

/**
 * One of the three things sent for each month: the report, the daybook or the
 * budget sheet. What they have in common lives here, so MonthFiler treats all
 * three by the same rules.
 */
interface MonthlyDocument
{
    /** The outbox kind: 'report', 'daybook' or 'budget_sheet'. */
    public function kind(): string;

    /**
     * @param  string  $period  calendar month, "YYYY-MM"
     * @return array<string, mixed>|null  null when there is nothing of this kind for the month
     */
    public function document(string $period, int $sequence = 1): ?array;

    /**
     * Is this document different from the one already sent?
     *
     * @param  array<string, mixed>  $document
     */
    public function changed(EdutrustPayOutbox $sent, array $document): bool;

    /**
     * What is wrong with it by the contract. Empty means it can go.
     *
     * @param  array<string, mixed>  $document
     * @return array<int, string>
     */
    public function errors(array $document): array;

    /**
     * Does it hold nothing at all? A month that was sent with something in it
     * is never replaced by one with nothing.
     *
     * @param  array<string, mixed>  $document
     */
    public function isEmpty(array $document): bool;
}
