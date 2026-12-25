<?php

return [

    /*
    |--------------------------------------------------------------------------
    | EdutrustPay reporting client
    |--------------------------------------------------------------------------
    |
    | This institution PUSHES a signed summary of each calendar month to its
    | body's EdutrustPay console. EdutrustPay never reaches in here: there is no
    | inbound endpoint, no tunnel and no database access on its side. If this
    | block is not configured, nothing here does anything.
    |
    | Turning this off does not affect any other part of the system. The client
    | reads the ledger and writes only to its own outbox table.
    |
    */

    'enabled' => env('EDUTRUSTPAY_ENABLED', false),

    'endpoint' => env('EDUTRUSTPAY_ENDPOINT'),

    /*
     * Issued by the EdutrustPay operator, once, per institution.
     *
     * The secret is shown a single time at issue or rotation and cannot be
     * recovered from the console afterwards — only replaced. Keep it in .env,
     * out of version control, and out of the database backup.
     */
    'key_id' => env('EDUTRUSTPAY_KEY_ID'),
    'secret' => env('EDUTRUSTPAY_SECRET'),

    /* The institution's UUID on the platform — the contract's institution_ref. */
    'institution_ref' => env('EDUTRUSTPAY_INSTITUTION_REF'),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Reports are written to a local outbox first and delivered separately. A
    | bursary server here runs on unreliable power and may have a phone hotspot
    | for a few minutes a day, so a failed send must never lose a report, and a
    | month must never be skipped because the network was down when it closed.
    |
    */

    'timeout' => (int) env('EDUTRUSTPAY_TIMEOUT', 30),

    // For what the console itself fails on. Without an answer from it, an item waits.
    'max_attempts' => (int) env('EDUTRUSTPAY_MAX_ATTEMPTS', 12),

    /*
     * Backoff between attempts, in minutes. Grows, then plateaus: there is no
     * point hammering an endpoint every minute from a site whose connectivity
     * comes back once a day, and no point giving up either.
     */
    'backoff_minutes' => [1, 5, 15, 60, 240, 720],

    /*
    |--------------------------------------------------------------------------
    | What this institution reports
    |--------------------------------------------------------------------------
    |
    | Declare only what this system can genuinely produce. A capability listed
    | here that cannot be computed will make the client fail loudly rather than
    | send a zero — which is the intended behaviour: on the console, a missing
    | figure and a zero figure are different facts and must never be conflated.
    |
    | Remove a line rather than letting it report nothing.
    |
    */

    /*
    | Staff numbers starting with one of these belong to the software
    | supplier's support accounts, not to the institute's staff, and are left
    | out of the staff list sent to the console.
    */

    'staff_excluded_prefixes' => array_filter(explode(',', (string) env('EDUTRUSTPAY_STAFF_EXCLUDED_PREFIXES', 'I-NNOVA'))),

    'capabilities' => [
        'ledger',       // income/expenditure by OHADA group, cash, control totals
        'receivables',  // what students owe, fee by fee, and other customers (class 41), by age
        'payables',     // what suppliers are owed, bill by bill, and by hand (class 40), by age
        'payroll',      // salaries paid for the month, and taxes and insurance not yet paid over
        'integrity',    // ledger hash, reversals, late entries
        'fees_charged', // amounts charged per programme and fee, no student named
        'students',     // student_enrolls, each student once, per programme
        'staff',        // users: staff number, name, department, post. Never pay.
        'fees',         // the year's fees: expected, collected, owed, by programme and fee
        'enrolment',    // fees billed and collected since the start, and the share taken in cash

        /*
         * NOT DECLARED: 'budget'.
         *
         * This system has no monthly budget to report. `budgets` are annual
         * (start_date/end_date/total_amount), `budget_allocations` go no finer
         * than a quarter, and `budget_line_forecasts` are annual student-count
         * times rate. BudgetActualsService produces actuals per budget line for
         * any date range, but there is nothing to compare them against for a
         * single month.
         *
         * Dividing an annual budget by twelve was the obvious workaround and is
         * the wrong answer. A school's spending is seasonal — three term starts
         * carry most of it — so a twelfth is not what anyone budgeted, and the
         * console would raise budget_variance findings every month on pure
         * seasonality until people learned to ignore them.
         *
         * Better to report nothing and have the console show "not yet
         * reporting", which is true, than a plausible number that is not.
         * The year's budget, line by line, goes on its own as the budget sheet
         * (edutrustpay:budget-sheet).
         */
        // 'budget',
    ],

    /*
     * The share of fees taken in cash is worked out from the fees whose way of
     * paying was recorded. When more than this part of the money has none, the
     * share would be a guess and is not sent.
     */
    'cash_share_max_unknown' => (float) env('EDUTRUSTPAY_CASH_SHARE_MAX_UNKNOWN', 0.2),

    /*
    |--------------------------------------------------------------------------
    | Period status
    |--------------------------------------------------------------------------
    |
    | A month is reported as `final` once its accounting period is closed, and
    | `provisional` before that. The distinction matters at the other end:
    | restating a FINAL month is a control event, while a provisional month
    | changing is ordinary bookkeeping.
    |
    */

    'assume_final_after_days' => (int) env('EDUTRUSTPAY_FINAL_AFTER_DAYS', 10),

];
