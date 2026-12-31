<?php

namespace App\Services\EdutrustPay;

use App\Models\AccountingPeriod;
use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Validator;
use Illuminate\Support\Facades\DB;

/**
 * Assembles this institution's contract payload for one calendar month.
 *
 * The report is GENERATED, never authored. Nobody here types a figure into a
 * form: everything below is read from the ledger and the accounting services
 * that already exist. That is the whole of the first control — a bursar cannot
 * edit a report before submitting it if there is no report to edit.
 *
 * WHAT IS DECLARED IS WHAT CAN BE COMPUTED. A capability is added to the payload
 * only when the figures behind it are actually available; if config lists one
 * that cannot be produced, the build FAILS rather than sending a zero. On the
 * console a missing figure and a zero figure are different facts, and the wrong
 * one here would be a lie told in this institution's name.
 */
class PeriodReportBuilder implements MonthlyDocument
{
    /** The finished months in which any change is worth sending. */
    private const RECENT_MONTHS = 3;

    public function __construct(
        private OwedService $owed,
        private FeePositions $fees,
        private PayrollSummaryService $payroll,
    ) {
    }

    public function kind(): string
    {
        return 'report';
    }

    public function document(string $period, int $sequence = 1): array
    {
        return $this->build($period, $sequence);
    }

    /**
     * Every month already sent is looked at each night, so this has to be strict
     * both ways: a payment dated back into March must go, and a member of staff
     * engaged today must not send twenty old months again.
     *
     * While a month is recent and open, anything new in it goes. Once it is
     * closed, or over for some months, only its own content counts: its books,
     * its payroll, what was collected, its status. The staff list, the number of
     * students and what a fee asks are read as they stand today, and today's are
     * in the latest month.
     *
     * A month sent while it was still running goes once more after it has ended,
     * whatever changed. What was owed, and for how long, was as at the day it was
     * written, and the console takes no later change of that month for a change
     * of an old month until it holds one written after the month was over.
     *
     * What is owed is not in either comparison. So a report built before it was
     * counted once and by bill (EdutrustPayOutbox::EDITION) holds a wrong figure
     * nothing would correct: it is compared whole, this one time.
     */
    public function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        $before = Canonical::decode($sent->payload);
        $now = Canonical::decode(Canonical::encode($document));

        if (self::ranOut($before)) {
            return true;
        }

        if ($sent->isOfOlderEdition() && self::figures($before) !== self::figures($now)) {
            return true;
        }

        if (($before['status'] ?? null) !== 'final' && ! self::isLongOver((string) $now['period'])) {
            return Fingerprint::needsRefiling($sent->payload, $document);
        }

        unset($before['operational']['enrolment'], $now['operational']['enrolment']);

        return Fingerprint::of($before) !== Fingerprint::of($now);
    }

    /** Everything a report says, less how and when it was written. */
    private static function figures(array $payload): string
    {
        unset($payload['generated_at'], $payload['sequence'], $payload['contract_version'], $payload['status'], $payload['integrity']['audit_events']);

        return Canonical::encode($payload);
    }

    /** Was this written before its month had ended, and has it ended since? */
    private static function ranOut(array $sent): bool
    {
        if (empty($sent['generated_at']) || empty($sent['period'])) {
            return false;
        }

        $last = Carbon::createFromFormat('!Y-m', $sent['period'])->endOfMonth()->toDateString();

        return self::day(Carbon::parse($sent['generated_at'])) <= $last && self::day(Carbon::now()) > $last;
    }

    /**
     * The day of a moment, here or on the console's clock (UTC), whichever is
     * the earlier: a month is over only when it is over for both.
     */
    private static function day(Carbon $moment): string
    {
        return min($moment->copy()->setTimezone((string) config('app.timezone'))->toDateString(), $moment->copy()->utc()->toDateString());
    }

    private static function isLongOver(string $period): bool
    {
        return $period < Carbon::now()->startOfMonth()->subMonths(self::RECENT_MONTHS)->format('Y-m');
    }

    public function errors(array $document): array
    {
        $result = app(Validator::class)->validate($document);

        return $result['valid'] ? [] : array_values($result['errors']);
    }

    /** A month with no entry in the accounts. */
    public function isEmpty(array $document): bool
    {
        return (int) ($document['financial']['control']['journal_entry_count'] ?? 0) === 0;
    }

    /**
     * @param  string  $period  calendar month, "YYYY-MM"
     * @return array<string, mixed>
     */
    public function build(string $period, int $sequence = 1, ?string $status = null): array
    {
        $ledger = new LedgerSummaryService($period);
        $capabilities = (array) config('edutrustpay.capabilities', []);

        $settings = app(SettingsResolver::class)->resolve();

        if ($settings === null) {
            throw new \RuntimeException(
                'No EdutrustPay credentials are configured. They are issued by the operator at the '
                .'body and pasted in under Settings, EdutrustPay Reporting.'
            );
        }

        $builder = PayloadBuilder::for($settings['institution_ref'], $period)
            ->status($status ?? $this->statusFor($period))
            ->sequence($sequence)
            ->generatedAt(Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z'))
            ->currency('XAF');

        // The ledger is the one capability nothing else can stand in for, so
        // before its first entry nothing is said about income, spending or cash.
        $books = $ledger->hasStarted();

        if ($books) {
            $income = $ledger->incomeByGroup();
            $expenditure = $ledger->expenditureByGroup();

            $builder->ledger(
                $income,
                $expenditure,
                Money::sum(array_values($income))->subtract(Money::sum(array_values($expenditure))),
                $ledger->cash(),
                $ledger->control()
            );

            // The school's own names for the groups above. Only groups with an
            // amount travel; the contract drops the rest.
            $builder->groupNames($ledger->groupNames());
        }

        // Balances are as at the end of the month, or today for the month in
        // progress: nobody can say yet what will be owed at the end of it.
        $asAt = min($ledger->endDate(), Carbon::today()->toDateString());

        // Nothing owed is a figure only where fees, bills or accounts are kept.
        if (in_array(Capability::RECEIVABLES, $capabilities, true) && ($books || $this->fees->at($asAt) !== [])) {
            $builder->receivables(...self::aged($this->owed->receivables($asAt)));
        }

        if (in_array(Capability::PAYABLES, $capabilities, true) && ($books || DB::table('supplier_bills')->where('bill_date', '<=', $asAt)->exists())) {
            $builder->payables(...self::aged($this->owed->payables($asAt)));
        }

        if (in_array(Capability::BUDGET, $capabilities, true)) {
            // Reached only if somebody re-enables it in config. Fail loudly
            // rather than invent a monthly figure — see config/edutrustpay.php.
            throw new \RuntimeException(
                'This system has no monthly budget to report: budgets here are annual and allocations '
                .'quarterly at best. Dividing an annual budget by twelve would make every seasonal month '
                .'look like a variance. Remove "budget" from edutrustpay.capabilities.'
            );
        }

        if (in_array(Capability::PAYROLL, $capabilities, true)) {
            $this->addPayroll($builder, $period, $asAt);
        }

        if ($books && in_array(Capability::INTEGRITY, $capabilities, true)) {
            $builder->integrity(
                $ledger->ledgerHash(),
                $ledger->auditEvents(),
                $ledger->reversals(),
                $ledger->lateEntries()
            );
        }

        if (in_array(Capability::FEES_CHARGED, $capabilities, true)) {
            $this->addFeesCharged($builder, $ledger->endDate());
        }

        $people = new PeopleSummaryService($period);

        // Students per programme, in the session the month falls in. Before any
        // session, nothing is sent.
        if (in_array(Capability::STUDENTS, $capabilities, true) && ($session = $people->session())) {
            $builder->students($session->title, collect($people->studentsByProgramme())
                ->map(fn (int $students, string $programme) => ['level' => $programme, 'students' => $students])
                ->values()
                ->all());
        }

        // Number, name, department and post. Never pay.
        if (in_array(Capability::STAFF, $capabilities, true)) {
            $builder->staff($people->staff());
        }

        // The fee position for the academic year, as at month end: expected,
        // collected, owed and overpaid, by programme and fee, and how many
        // students have paid. Before any session, or any fee of it, nothing is sent.
        if (in_array(Capability::FEES, $capabilities, true) && ($fees = (new FeeYearService($period, $this->fees))->position())) {
            $builder->fees($fees['session'], $fees['rows'], $fees['students']);
        }

        if (in_array(Capability::ENROLMENT, $capabilities, true)) {
            $this->addCollection($builder, $people, $asAt);
        }

        return $builder->build();
    }

    /**
     * What each programme is actually charged, so the body can compare it with
     * the fees it has set. Amounts and head counts only: no student is named.
     *
     * Taken from the fees students were really billed, not from a price list,
     * because the bill is what a family pays. The amount is before any discount,
     * so one student's scholarship does not read as a cheaper fee.
     *
     * Cancelled fees are left out, as from everything else about fees
     * (FeePositions).
     *
     * With no session under way, or nothing billed yet, the block is omitted and
     * the console says it cannot check. A zero would look like a fee of nothing.
     */
    private function addFeesCharged(PayloadBuilder $builder, string $asOf): void
    {
        $session = DB::table('sessions')
            ->whereDate('start_date', '<=', $asOf)
            ->orderByDesc('start_date')
            ->first();

        if (! $session) {
            return;
        }

        $rows = DB::table('fees as f')
            ->join('student_enrolls as e', 'e.id', '=', 'f.student_enroll_id')
            ->join('programs as p', 'p.id', '=', 'e.program_id')
            ->join('fees_categories as c', 'c.id', '=', 'f.category_id')
            ->where('e.session_id', $session->id)
            ->whereNotNull('e.student_id')
            ->whereDate('f.assign_date', '<=', $asOf)
            ->whereRaw('COALESCE(f.status, 0) <> ?', [FeePositions::CANCELLED])
            ->selectRaw('p.title as level, c.title as category, f.fee_amount as amount, COUNT(DISTINCT e.student_id) as students')
            ->groupBy('p.title', 'c.title', 'f.fee_amount')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $builder->feesCharged($session->title, $rows->map(fn ($row) => [
            'level' => $row->level,
            'category' => $row->category,
            'amount' => Money::of(number_format((float) $row->amount, 2, '.', '')),
            'students' => (int) $row->students,
        ])->all());
    }

    /**
     * Fees billed and received since the school started here, the part of what
     * was billed that has been paid, and how much came as physical cash.
     *
     * The part paid is what is no longer owed. What was received can be more:
     * money paid ahead pays none of the fees billed, and does not raise it.
     *
     * The share is of the money whose way of paying is known. When too much of
     * it is not (edutrustpay.cash_share_max_unknown), the share would be a
     * guess, and the contract cannot carry the rest of this part without it, so
     * the part is left out: the numbers of students and the fees of the year
     * are sent on their own anyway. The same before anything is billed or
     * received. remarks() says which it was.
     */
    private function addCollection(PayloadBuilder $builder, PeopleSummaryService $people, string $asAt): void
    {
        $fees = $this->fees->at($asAt);
        $billed = array_sum(array_column($fees, 'expected'));
        $share = $this->cashShare($asAt);

        if ($billed <= 0 || $share === null) {
            return;
        }

        $paid = $billed - array_sum(array_column($fees, 'owed'));

        $builder->enrolment(
            array_sum($people->studentsByProgramme()),
            Cents::money($billed),
            Cents::money(max(0, $this->fees->received($asAt))),
            number_format(max(0, $paid / $billed), 4, '.', ''),
            $share
        );
    }

    /** The share of the fees received that came as physical cash, or null when it cannot be said. */
    private function cashShare(string $asAt): ?string
    {
        $paid = $this->fees->waysOfPaying($asAt);
        $known = $paid['total'] - $paid['unknown'];

        if ($known <= 0 || self::tooManyUnknown($paid)) {
            return null;
        }

        return number_format(max(0, min(1, $paid['cash'] / $known)), 4, '.', '');
    }

    /** @param  array{total: int, cash: int, unknown: int}  $paid */
    private static function tooManyUnknown(array $paid): bool
    {
        return $paid['total'] > 0 && $paid['unknown'] / $paid['total'] > (float) config('edutrustpay.cash_share_max_unknown', 0.2);
    }

    /**
     * Why parts of a month's report are not sent, in plain words: the month was
     * before the first fee, the first salary or the first entry, or too little
     * is known. The same words for every month, with %s for the day, so months
     * with the same reason can be told together.
     *
     * @return list<string>
     */
    public function leftOut(string $period): array
    {
        $asAt = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->min(Carbon::today())->toDateString();
        $paid = $this->fees->waysOfPaying($asAt);
        $fees = $this->fees->at($asAt);
        $session = (new PeopleSummaryService($period))->session();
        $billed = array_sum(array_column($fees, 'expected')) > 0;
        $why = [];

        if (! $session) {
            $why[] = 'No school year had begun by %s, so the students and the fees of the school year are not sent.';
        } elseif ($billed && ! in_array((int) $session->id, array_column($fees, 'session_id'), true)) {
            $why[] = 'No fee of the school year '.str_replace('%', '%%', $session->title).' had been billed by %s, so the fees of that year are not sent.';
        }

        if (! $billed) {
            $why[] = 'No fee had been billed by %s, so fees billed and collected, and the fees of the school year, are not sent. What was received by then is in the daybook.';
        } elseif ($paid['total'] <= 0) {
            $why[] = 'No fee had been received by %s, so fees billed and collected are not sent. What was billed is in the fees of the school year.';
        } elseif (self::tooManyUnknown($paid)) {
            $why[] = 'Too much of the money received in fees by %s has no way of paying recorded to say how much of it came in cash, so fees collected and the share in cash are not sent. Record how each fee was paid and they go.';
        }

        if (! $this->payroll->inUseBy($period)) {
            $why[] = 'No salary had been paid through the payroll here by %s, so staff cost and the taxes to pay over are not sent.';
        }

        if (! (new LedgerSummaryService($period))->hasStarted()) {
            $why[] = 'There was no entry in the accounts by %s, so income, spending and cash are not sent. They go from the month of the first entry.';
        }

        return $why;
    }

    /**
     * What somebody reading a month's figures should know about them, in plain
     * words: what is not sent and why, money whose way of paying nobody recorded,
     * and what students owe when the ledger and the fees do not say the same.
     *
     * @return list<string>
     */
    public function remarks(string $period): array
    {
        $end = Carbon::createFromFormat('!Y-m', $period)->endOfMonth();
        $asAt = $end->min(Carbon::today())->toDateString();
        $day = Carbon::parse($asAt)->format('j F Y');
        $amount = fn (int $cents) => number_format($cents / 100, 0, '.', ' ').' FCFA';
        $remarks = array_map(fn (string $why) => sprintf($why, $day), $this->leftOut($period));

        $paid = $this->fees->waysOfPaying($asAt);
        $fees = $this->fees->at($asAt);

        if ($paid['total'] > 0 && $paid['unknown'] > 0 && array_sum(array_column($fees, 'expected')) > 0) {
            $remarks[] = sprintf('%s of the %s received in fees by %s have no way of paying recorded.%s', $amount($paid['unknown']), $amount($paid['total']), $day,
                self::tooManyUnknown($paid) ? '' : ' They are left out of the share taken in cash.');
        }

        $unbacked = -array_sum(array_map(fn ($fee) => min(0, $fee->collected), $fees));

        if ($unbacked > 0) {
            $remarks[] = sprintf('%s of credit was used on other fees, and the payment it came from was cancelled since. It counts as owed again, as on the fees report here.', $amount($unbacked));
        }

        if (! (new LedgerSummaryService($period))->hasStarted()) {
            return $remarks;
        }

        $check = $this->owed->againstLedger($asAt);

        if ($check !== null && $check['difference'] !== 0) {
            $remarks[] = sprintf('What students owe is counted fee by fee: %s on %s. The ledger has %s %s than the fees say. The fees are what is sent; the difference is in the postings of some fees.',
                $amount($check['owed']), $day, $amount(abs($check['difference'])), $check['difference'] > 0 ? 'more' : 'less');
        }

        return $remarks;
    }

    /**
     * What only a hospital sends, or a body asks for: nobody here misses it. By
     * name, because an older copy of the contract in vendor knows none of them.
     */
    private const NOT_FOR_A_SCHOOL = ['health_activity', 'pharmacy', 'insurance', 'health_controls', 'indicators', 'daily'];

    /**
     * The parts a school could send and this one does not.
     *
     * @return list<string>
     */
    public static function notSent(): array
    {
        return array_values(array_diff(Capability::all(), self::NOT_FOR_A_SCHOOL, (array) config('edutrustpay.capabilities', [])));
    }

    /**
     * A total and its four age bands, as the contract takes them. The total is
     * the sum of the bands, so the two always agree.
     *
     * @param  array<string, int>  $bands  cents
     * @return array{0: Money, 1: array<string, Money>}
     */
    private static function aged(array $bands): array
    {
        return [Cents::money(array_sum($bands)), array_map(fn (int $cents) => Cents::money($cents), $bands)];
    }

    /**
     * Staff cost, and the taxes and social insurance still to be paid over.
     *
     * Reported separately on purpose: an institution paying salaries but not
     * remitting the withholdings is a specific and common failure, and it is
     * completely invisible inside a single staff-cost total.
     *
     * Left out until the school has paid a first salary through its payroll. A
     * school that enters salaries as ordinary expenses has no figure to give
     * here, and zero would say it pays nobody.
     */
    private function addPayroll(PayloadBuilder $builder, string $period, string $asAt): void
    {
        if ($this->payroll->inUseBy($period)) {
            $builder->payroll(Cents::money($this->payroll->staffCost($period)), Cents::money($this->payroll->toPayOver($asAt)));
        }
    }

    /**
     * final once the month's accounting period is closed, provisional before.
     *
     * The distinction is not cosmetic: restating a FINAL month is a control
     * event at the other end, while a provisional month changing is ordinary
     * bookkeeping. Reporting everything as final would turn every normal
     * month-end correction into an incident.
     *
     * Falls back to a grace period when no accounting period exists for the
     * month, because accounting_period_id is nullable in this schema and a month
     * with no period row is common enough not to be an error.
     *
     * A month still running is provisional whatever the books say.
     */
    private function statusFor(string $period): string
    {
        $end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth();

        if ($end->isFuture()) {
            return 'provisional';
        }

        $accountingPeriod = AccountingPeriod::query()
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $end->toDateString())
            ->first();

        if ($accountingPeriod) {
            return $accountingPeriod->is_closed ? 'final' : 'provisional';
        }

        $graceDays = (int) config('edutrustpay.assume_final_after_days', 10);

        return $end->copy()->addDays($graceDays)->isPast() ? 'final' : 'provisional';
    }
}
