<?php
/**
 * A small made-up school in 2018 and 2019, for the EdutrustPay test scripts.
 *
 * It is written straight into the tables, inside a transaction the script rolls
 * back, in years no real school here has records for. So the figures depend on
 * nothing that is already in the database, and a new empty one works as well.
 * Nothing is sent anywhere: every request to the console is answered here.
 */

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Services\Accounting\FeeAccrual;
use App\Services\EdutrustPay\LastRuns;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    $detail = is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . (! $ok && $detail !== '' ? "\n          $detail" : '') . "\n";
}

/** Runs a script's checks and undoes everything they wrote. */
function school(Closure $checks): void
{
    global $passed, $failed;

    // Nothing may leave this computer, whatever the settings say.
    Http::preventStrayRequests();
    config(['session.driver' => 'array', 'cache.default' => 'array']);
    app()->useStoragePath($storage = sys_get_temp_dir() . '/etp-test-' . getmypid());
    @mkdir($storage . '/app', 0775, true);
    @mkdir($storage . '/logs', 0775, true);
    @mkdir($storage . '/framework/views', 0775, true);
    DB::beginTransaction();

    try {
        $checks(new EtpSchool());
    } catch (Throwable $e) {
        check('no error', false, $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        while (DB::transactionLevel()) {
            DB::rollBack();
        }

        foreach (glob($storage . '/{app,app/edutrustpay-runs,framework/views,logs}/*', GLOB_BRACE) as $file) {
            is_file($file) && unlink($file);
        }
    }

    check('nothing is left behind', ! DB::table('sessions')->where('title', 'like', 'ETP test%')->exists());
    echo "\n$passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}

class EtpSchool
{
    /** @var array<string, int> account ids: cash, bank, momo, students, suppliers, staff, tax, social, capital, fees, sales, wages, supplies */
    public array $accounts = [];

    public int $year;

    public int $session;

    public int $programme;

    public int $category;

    private int $number = 0;

    public function __construct(string $today = '2019-06-20 09:00:00')
    {
        Carbon::setTestNow($today);

        foreach ([
            'cash' => ['5710T', 'Cash box', 5], 'bank' => ['5210T', 'Bank', 5], 'momo' => ['5550T', 'Mobile money', 5],
            'students' => ['4110T', 'Students', 4], 'suppliers' => ['4010T', 'Suppliers', 4], 'staff' => ['4210T', 'Staff advances', 4],
            'tax' => ['4470T', 'Taxes kept back', 4], 'social' => ['4310T', 'Social insurance', 4], 'capital' => ['1010T', 'Capital', 1],
            'fees' => ['7060T', 'Tuition', 7], 'sales' => ['7070T', 'Shop', 7], 'wages' => ['6610T', 'Salaries', 6], 'supplies' => ['6040T', 'Supplies', 6],
        ] as $key => [$code, $name, $class]) {
            $this->accounts[$key] = $this->row('chart_of_accounts', ['account_code' => $code, 'account_name' => $name, 'class_number' => $class,
                'normal_balance' => in_array($class, [1, 7], true) ? 'credit' : 'debit']);
        }

        // Only the settings this school needs; the real ones come back with the rollback.
        DB::table('ledger_cash_settings')->delete();
        DB::table('tax_settings')->update(['liability_account_id' => null]);
        DB::table('accounting_settings')->whereIn('setting_key', [FeeAccrual::SETTING_ENABLED, FeeAccrual::SETTING_ACCOUNT])->delete();
        $this->row('accounting_settings', ['setting_key' => FeeAccrual::SETTING_ENABLED, 'setting_value' => '1']);
        $this->row('accounting_settings', ['setting_key' => FeeAccrual::SETTING_ACCOUNT, 'setting_value' => (string) $this->accounts['students']]);
        FeeAccrual::flush();

        $this->year = $this->row('fiscal_years', ['name' => 'ETP test 2018-2019', 'start_date' => '2018-01-01', 'end_date' => '2019-12-31']);

        for ($month = Carbon::parse('2018-10-01'), $n = 1; $month->year < 2020; $month->addMonth()) {
            $this->row('accounting_periods', ['fiscal_year_id' => $this->year, 'name' => $month->format('F Y'), 'period_number' => $n++,
                'start_date' => $month->toDateString(), 'end_date' => $month->copy()->endOfMonth()->toDateString()]);
        }

        $this->session('ETP test 2017/2018', '2017-10-02', '2018-07-31');
        $this->session = $this->session('ETP test 2018/2019', '2018-10-01', '2019-07-31');
        $faculty = $this->row('faculties', ['title' => 'ETP test faculty', 'slug' => 'etp-test']);
        $this->programme = $this->row('programs', ['faculty_id' => $faculty, 'title' => 'Nursing (test)', 'slug' => 'etp-test-nursing']);
        $this->category = $this->row('fees_categories', ['title' => 'Tuition (test)', 'slug' => 'etp-test-tuition']);

        DB::table('edutrustpay_outbox')->delete();
        DB::table('edutrustpay_settings')->delete();
        $setting = EdutrustPaySetting::current();
        $setting->forceFill(['enabled' => true, 'endpoint' => 'http://console.test', 'institution_ref' => '11111111-2222-4333-8444-555555555555', 'key_id' => 'etp_test']);
        $setting->secret_ciphertext = str_repeat('s', 40);
        $setting->save();
    }

    public function session(string $title, string $from, string $to): int
    {
        return $this->row('sessions', ['title' => $title, 'start_date' => $from, 'end_date' => $to]);
    }

    /**
     * An entry in the ledger: account => amount, a debit above zero, a credit below.
     *
     * @param  array<string, float|int>  $lines
     */
    public function entry(string $date, array $lines, ?string $type = null, ?int $id = null, array $more = []): int
    {
        $total = array_sum(array_filter($lines, fn ($amount) => $amount > 0));
        $entry = $this->row('journal_entries', $more + ['entry_number' => 'ETPT-' . ++$this->number, 'entry_date' => $date, 'fiscal_year_id' => $this->year,
            'description' => 'Test entry ' . $this->number, 'reference_type' => $type, 'reference_id' => $id, 'is_posted' => 1,
            'total_debit' => $total, 'total_credit' => $total, 'created_at' => $date . ' 10:00:00']);
        $n = 0;

        foreach ($lines as $account => $amount) {
            $this->row('journal_entry_lines', ['journal_entry_id' => $entry, 'account_id' => $this->accounts[$account], 'line_number' => ++$n,
                'debit' => max(0, $amount), 'credit' => max(0, -$amount)]);
        }

        return $entry;
    }

    /** Takes an entry back on another day, the way the system does it. */
    public function reverse(int $entry, string $date): int
    {
        $original = DB::table('journal_entries')->find($entry);
        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $entry)->get()
            ->mapWithKeys(fn ($l) => [array_search((int) $l->account_id, $this->accounts, true) => (float) $l->credit - (float) $l->debit])->all();
        DB::table('journal_entries')->where('id', $entry)->update(['is_reversed' => 1]);

        return $this->entry($date, $lines, $original->reference_type . '_reversal', $original->reference_id, ['reversed_entry_id' => $entry]);
    }

    public function student(?int $session = null): int
    {
        $n = ++$this->number;
        $student = $this->row('students', ['student_id' => 'ETPT' . $n, 'first_name' => 'Student', 'last_name' => 'Number ' . $n]);

        return $this->row('student_enrolls', ['student_id' => $student, 'program_id' => $this->programme, 'session_id' => $session ?? $this->session, 'status' => 1]);
    }

    /** A fee billed to 411, as the system posts it since billing is posted. */
    public function fee(int $enrolment, float $amount, string $assigned, ?string $due = null, array $more = []): int
    {
        $fee = $this->row('fees', $more + ['student_enroll_id' => $enrolment, 'category_id' => $this->category, 'fee_amount' => $amount, 'paid_amount' => 0,
            'assign_date' => $assigned, 'due_date' => $due ?? $assigned]);
        $this->entry($assigned, ['students' => $amount - ($more['discount_amount'] ?? 0), 'fees' => -$amount + ($more['discount_amount'] ?? 0)], 'fee_billing', $fee);

        return $fee;
    }

    /** Money received on a fee, with its receipt and its entry in the ledger. */
    public function pay(int $fee, float $amount, string $date, ?int $method, string $into = 'cash'): void
    {
        DB::table('fees')->where('id', $fee)->update(['paid_amount' => DB::raw("paid_amount + $amount"), 'pay_date' => $date, 'payment_method' => $method, 'status' => 1]);
        $this->row('payment_receipts', ['fee_id' => $fee, 'payment_date' => $date, 'amount' => $amount, 'payment_method' => $method, 'verification_status' => 'approved']);
        $this->entry($date, [$into => $amount, 'students' => -$amount], 'fee', $fee);
    }

    public function booked(string $table, float $amount, string $date, ?int $method, bool $posted = true, ?int $line = null, string $account = ''): int
    {
        [$categories, $type, $in] = $table === 'incomes' ? ['income_categories', 'income', true] : ['expense_categories', 'expense', false];
        $category = DB::table($categories)->where('slug', 'etp-test-' . $type)->value('id')
            ?? $this->row($categories, ['title' => ucfirst($type) . ' (test)', 'slug' => 'etp-test-' . $type]);
        $this->number++;
        $id = $this->row($table, ['category_id' => $category, 'title' => ucfirst($type) . ' number ' . $this->number, 'amount' => $amount, 'date' => $date,
            'payment_method' => $method, 'budget_line_id' => $line]);

        if ($posted) {
            $account = $account ?: ($in ? 'sales' : 'supplies');
            $this->entry($date, $in ? ['cash' => $amount, $account => -$amount] : [$account => $amount, 'cash' => -$amount], $type, $id);
        }

        return $id;
    }

    /**
     * A salary paid: net to the person, tax and social insurance kept back, and
     * a loan repayment if there is one.
     *
     * @return array{id: int, entry: int}
     */
    public function salary(float $gross, float $tax, float $social, float $employer, float $repaid, string $month, string $paid): array
    {
        $staff = (int) DB::table('users')->min('id') ?: $this->row('users', ['staff_id' => 'ETPT', 'first_name' => 'Staff', 'last_name' => 'Member', 'email' => 'staff@school.test']);
        $net = $gross - $tax - $social - $repaid;
        $id = $this->row('payrolls', ['user_id' => $staff, 'basic_salary' => $gross, 'total_earning' => $gross, 'gross_salary' => $gross, 'tax' => $tax + $social,
            'employer_tax' => $employer, 'total_deduction' => $repaid, 'net_salary' => $net, 'total_cost' => $gross - $repaid + $employer, 'salary_month' => $month . '-01', 'pay_date' => $paid,
            'payment_method' => 4, 'status' => 1]);

        foreach (['tax' => [$tax, 0], 'social' => [$social, $employer]] as $account => [$employee, $share]) {
            $this->row('payroll_tax_lines', ['payroll_id' => $id, 'salary_month' => $month . '-01', 'label' => $account, 'employee_amount' => $employee,
                'employer_amount' => $share, 'liability_account_id' => $this->accounts[$account]]);
        }

        if ($repaid > 0) {
            $loan = $this->row('staff_loans', ['user_id' => $staff, 'title' => 'Loan (test)', 'amount' => $repaid, 'instalment' => $repaid, 'start_month' => $month . '-01', 'given_on' => '2010-01-01']);
            $this->row('payroll_details', ['payroll_id' => $id, 'staff_loan_id' => $loan, 'title' => 'Loan repayment', 'amount' => $repaid, 'status' => 0]);
        }

        $entry = $this->entry($paid, array_filter(['wages' => $gross + $employer, 'bank' => -$net, 'tax' => -$tax, 'social' => -$social - $employer, 'staff' => -$repaid]), 'payroll', $id);

        return ['id' => $id, 'entry' => $entry];
    }

    public function close(string $month): void
    {
        DB::table('accounting_periods')->where('fiscal_year_id', $this->year)->where('start_date', $month . '-01')->update(['is_closed' => 1]);
    }

    /** What the console answers from now on: it takes everything unless told otherwise. */
    public function console(?Closure $answer = null): void
    {
        Http::swap(new Illuminate\Http\Client\Factory());
        Http::fake(fn ($request) => $answer ? $answer($request)
            : (str_ends_with($request->url(), '/heartbeat') ? Http::response(['status' => 'ok']) : Http::response(['status' => 'accepted'], 202)));
    }

    /** The last document of a kind delivered for a month. */
    public function sent(string $kind, string $month): ?array
    {
        $item = EdutrustPayOutbox::where(['kind' => $kind, 'period' => $month, 'status' => EdutrustPayOutbox::DELIVERED])->orderByDesc('sequence')->first();

        return $item ? Canonical::decode($item->payload) : null;
    }

    /** Inserts a row, with something harmless in every column that must have a value. */
    public function row(string $table, array $values): int
    {
        static $needed = [];

        $needed[$table] ??= DB::select("SELECT column_name AS name, data_type AS type, column_type AS full FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = ? AND is_nullable = 'NO' AND column_default IS NULL AND extra NOT LIKE '%auto_increment%'", [$table]);

        foreach ($needed[$table] as $column) {
            $values += [$column->name => match (true) {
                in_array($column->type, ['varchar', 'char', 'text', 'longtext', 'mediumtext'], true) => 'x' . ++$this->number,
                in_array($column->type, ['date', 'datetime', 'timestamp'], true) => '2018-01-01',
                $column->type === 'enum' => explode("'", $column->full)[1],
                default => 0,
            }];
        }

        return (int) DB::table($table)->insertGetId($values);
    }
}
