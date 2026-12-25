<?php

namespace App\Services\Audit;

use App\Support\FeesPaymentMethod;
use App\Support\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Turns recorded lines into what a person reads: names for numbers, words for codes, money written as money. */
class Narrator
{
    private const FIELDS = [
        'paid_amount' => 'Paid', 'fee_amount' => 'Fee', 'fine_amount' => 'Fine', 'discount_amount' => 'Discount', 'pay_date' => 'Paid on', 'payment_date' => 'Paid on', 'assign_date' => 'Charged on',
        'due_date' => 'Due on', 'category_id' => 'Type', 'student_enroll_id' => 'Student', 'student_id' => 'Student', 'user_id' => 'Staff member', 'teacher_id' => 'Lecturer', 'subject_id' => 'Course',
        'program_id' => 'Programme', 'session_id' => 'Academic year', 'semester_id' => 'Semester', 'section_id' => 'Section', 'room_id' => 'Room', 'exam_type_id' => 'Exam', 'achieve_marks' => 'Mark',
        'exam_marks' => 'Exam mark', 'total_marks' => 'Total', 'attendances' => 'Attendance mark', 'assignments' => 'Assignment mark', 'activities' => 'Activity mark', 'marks_locked' => 'Locked',
        'workflow_state' => 'Step', 'is_posted' => 'Posted', 'is_reversed' => 'Reversed', 'entry_date' => 'Date', 'entry_number' => 'Number', 'account_id' => 'Ledger account', 'net_salary' => 'Net pay',
        'gross_salary' => 'Gross pay', 'basic_salary' => 'Basic salary', 'salary_month' => 'Month', 'total_allowance' => 'Allowances', 'total_deduction' => 'Deductions', 'employer_tax' => 'Employer’s share',
        'payment_account_id' => 'Cash or bank account', 'blocked_at' => 'Blocked on', 'block_reason' => 'Why blocked', 'is_admin' => 'Full rights', 'login' => 'May sign in', 'dob' => 'Date of birth',
        'password' => 'Password', 'password_text' => 'Password (kept copy)', 'two_factor_enabled' => 'Sign-in code by e-mail', 'registration_no' => 'Registration number', 'model_id' => 'Person',
        'current_balance' => 'Balance', 'transactionable_id' => 'Record number', 'created_by' => 'Added by', 'updated_by' => 'Changed by', 'credit_hour' => 'Credits', 'invoice_id' => 'Invoice number',
        'staff_id' => 'Staff number', 'matricule' => 'Matricule', 'level' => 'Level', 'attach' => 'Attached file', 'verification_status' => 'Decision', 'verification_note' => 'Reason', 'deleted_at' => 'Deleted on',
    ];

    /** table.field => what the codes mean; the field alone when it means the same everywhere. */
    private const CODES = [
        'fees.status' => ['0' => 'Unpaid', '1' => 'Paid', '2' => 'Cancelled'],
        'payrolls.status' => ['0' => 'Unpaid', '1' => 'Paid'],
        'payrolls.salary_type' => ['1' => 'Monthly', '2' => 'By the hour'], 'users.salary_type' => ['1' => 'Monthly', '2' => 'By the hour'],
        'applications.status' => ['0' => 'Rejected', '1' => 'Pending', '2' => 'Approved'],
        'leaves.status' => ['0' => 'Pending', '1' => 'Approved', '2' => 'Rejected'], 'student_leaves.status' => ['0' => 'Pending', '1' => 'Approved', '2' => 'Rejected'],
        'fees_masters.type' => ['1' => 'Fixed', '2' => 'Per credit'],
        'student_attendances.attendance' => ['1' => 'Present', '2' => 'Absent', '3' => 'Leave', '4' => 'Holiday'],
        'staff_attendances.attendance' => ['1' => 'Present', '2' => 'Absent', '3' => 'Leave', '4' => 'Holiday'],
        'exams.attendance' => ['1' => 'Present', '2' => 'Absent'],
        'gender' => ['1' => 'Male', '2' => 'Female', '3' => 'Other'],
        'day' => ['1' => 'Saturday', '2' => 'Sunday', '3' => 'Monday', '4' => 'Tuesday', '5' => 'Wednesday', '6' => 'Thursday', '7' => 'Friday'],
    ];

    private const MONEY = '/(amount|salary|allowance|deduction|debit|credit$|balance|^net_|^gross_|^total_(cost|debit|credit|earning)|^bonus$|^tax$|^employer_tax$|^penalty$|^late_fee$|revenue|^rate$|^instalment$|^total$)/';
    private const YES_NO = '/^(is_|has_|must_|login$|current$|validated$|needs_|enabled$|two_factor_enabled$|marks_locked$|attendance_locked$|.*_(open|enabled|locked)$)/';

    /** On a sign-in these repeat what the line itself says. */
    private const SIGNING = ['login_time', 'logout_time', 'attempt_time', 'ip_address', 'user_agent', 'email', 'login', 'guard'];

    /** Left to the end of a list, and out of the short version. */
    private const MINOR = '/^(id|created_by|updated_by|state_changed_at|state_changed_by|slug|note|.*_at|.*_type|sort_order|uuid|guard_name|trans_id|external_id|payment_link|is_system_generated|line_number|status_code|version)$/';

    /** What tells most about a new or deleted record. */
    private const FIRST = [
        'title', 'name', 'first_name', 'last_name', 'category_id', 'amount', 'fee_amount', 'paid_amount', 'net_salary', 'achieve_marks', 'debit', 'credit', 'total', 'date', 'entry_date', 'payment_date',
        'salary_month', 'due_date', 'payment_method', 'account_id', 'subject_id', 'program_id', 'room_id', 'day', 'start_time', 'status',
    ];

    private Names $names;
    private array $said = [];
    private array $labels = [];
    private array $tableLabels = [];
    private array $headlines = [];

    public function __construct()
    {
        $this->names = new Names();
    }

    /** Everything these lines name, fetched together. */
    public function prepare(iterable $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            $table = $row->table_name ?: Catalogue::tableOf($row->getRawOriginal('auditable_type'));
            foreach ([$row->old_values, $row->new_values] as $values) {
                foreach (Values::decode($values) as $field => $value) {
                    if (is_numeric($value) && ($target = Names::target((string) $table, (string) $field))) {
                        $ids[$target][] = $value;
                    }
                }
            }
            if ($row->acting_admin_id) {
                $ids['users'][] = $row->acting_admin_id;
            }
        }
        foreach ($ids as $table => $some) {
            $this->names->load($table, $some);
        }
    }

    /** __(), kept: a long list says "Changed :what" thousands of times. */
    private function t(string $key, array $replace = []): string
    {
        $said = $this->said[$key] ??= (string) __($key);
        foreach ($replace as $name => $value) {
            $said = str_replace(':' . $name, (string) $value, $said);
        }

        return $said;
    }

    public function names(): Names
    {
        return $this->names;
    }

    // ── One line ─────────────────────────────────────────────────────────

    /** "Changed fee", "Deleted expense", "Signed in". */
    public function what($row): string
    {
        $table = $row->table_name ?: Catalogue::tableOf($row->getRawOriginal('auditable_type'));
        $label = $this->labelOf($table);
        $new = Values::decode($row->new_values);
        $old = Values::decode($row->old_values);

        if ($row->event === 'updated' && array_key_exists('deleted_at', $new) && empty($new['deleted_at']) && !empty($old['deleted_at'])) {
            return $this->t('Brought back :what', ['what' => $label]);
        }

        return match ($row->event) {
            'created' => $this->t('Added :what', ['what' => $label]),
            'updated' => $this->t('Changed :what', ['what' => $label]),
            'deleted' => Catalogue::isLink($table) ? $this->t('Removed :what', ['what' => $label]) : $this->t('Deleted :what', ['what' => $label]),
            'logged_in' => $this->t('Signed in'),
            'logged_out' => $this->t('Signed out'),
            'failed_login' => $this->t('Failed sign-in'),
            'login_blocked' => $this->t('Sign-in refused'),
            'impersonated' => $table === 'applicants' ? $this->t('Signed in as this applicant') : $this->t('Signed in as this student'),
            'impersonation_ended' => $this->t('Stopped being signed in as them'),
            'password_changed' => $this->t('Changed the password'),
            'downloaded' => $this->t('Downloaded'),
            'refused' => $this->t('Refused'),
            default => Str::ucfirst(str_replace('_', ' ', (string) $row->event)),
        };
    }

    /** "student" in the middle of a sentence, also where the translation is a title. */
    private function labelOf(?string $table): string
    {
        if (isset($this->tableLabels[$table])) {
            return $this->tableLabels[$table];
        }
        $label = Catalogue::label($table);
        $said = $this->t($label);

        return $this->tableLabels[$table] = ctype_lower($label[0] ?? '') && !preg_match('/^\p{Lu}{2}/u', $said) ? Str::lcfirst($said) : $said;
    }

    /** What a person did, for the first line of an action. */
    public function headline($row): string
    {
        if (in_array($row->event, ['action', 'downloaded', 'refused'], true)) {
            $said = $this->headlines[$row->route . '|' . $row->event] ??= ActionNames::of($row->route, $row->event);

            return $said ?? ($row->source === 'server' ? $this->t('Work on the server') : $this->t('Something on the page :page', ['page' => parse_url((string) $row->url, PHP_URL_PATH) ?: '?']));
        }

        return in_array($row->event, ['created', 'updated', 'deleted'], true) && $row->changes > 1 && ($said = ActionNames::of($row->route)) ? $said : $this->what($row);
    }

    /** @return array<int, array{field:string, label:string, old:?string, new:?string, minor:bool, changed:bool}> */
    public function fields($row): array
    {
        $table = (string) ($row->table_name ?: Catalogue::tableOf($row->getRawOriginal('auditable_type')));
        $old = $this->opened(Values::decode($row->old_values));
        $new = Values::decode($row->new_values);
        unset($new['typed']);
        $new = $this->opened($new);
        $signing = in_array($row->event, ['logged_in', 'logged_out', 'failed_login', 'login_blocked'], true);

        $out = [];
        foreach (array_keys($old + $new) as $field) {
            $field = (string) $field;
            $own = last(explode('.', $field)); // "settings.sunday" is judged as "sunday"
            $before = $old[$field] ?? null;
            $after = $new[$field] ?? null;
            if (Catalogue::isNoise($field) || ($signing && in_array($field, self::SIGNING, true)) || (Values::same($before, null) && Values::same($after, null))) {
                continue;
            }
            $hidden = Secrets::is($own);
            // an older line can say that a password changed without having the new side
            $after = $hidden && $row->event === 'updated' && !array_key_exists($field, $new) ? true : $after;
            $same = !$hidden && $row->event === 'updated' && Values::same($before, $after);
            $out[] = [
                'field' => $field, 'label' => $this->label($field),
                'old' => $row->event === 'created' ? null : ($hidden ? ($before ? $this->t('(hidden)') : '') : $this->show($table, $own, $before)),
                'new' => $row->event === 'deleted' ? null : ($hidden ? ($after ? ($row->event === 'updated' ? $this->t('a new one (hidden)') : $this->t('(hidden)')) : '') : $this->show($table, $own, $after)),
                'minor' => $same || preg_match(self::MINOR, $field) === 1, 'changed' => !$same,
            ];
        }

        if ($row->event !== 'updated') {
            $order = array_flip(self::FIRST);
            usort($out, fn ($a, $b) => [$a['minor'], $order[$a['field']] ?? 99] <=> [$b['minor'], $order[$b['field']] ?? 99]);
        } else {
            usort($out, fn ($a, $b) => $a['minor'] <=> $b['minor']);
        }

        return $out;
    }

    /** Settings kept together in one field, each as a field of its own. */
    private function opened(array $values): array
    {
        $out = [];
        foreach ($values as $field => $value) {
            $inside = is_string($value) && ($value[0] ?? '') === '{' ? json_decode($value, true) : $value;
            if (is_array($inside) && $inside && !array_is_list($inside) && count($inside) <= 60) {
                foreach ($inside as $k => $v) {
                    $out[$field . '.' . $k] = $v;
                }
            } else {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /** The heart of it in one line: "Paid 0 → 50,000; Status Unpaid → Paid". */
    public function brief($row, int $most = 3): string
    {
        $fields = array_values(array_filter($this->fields($row), fn ($f) => !$f['minor']));
        if (!$fields) {
            return '';
        }
        $said = array_map(function ($f) use ($row) {
            if ($row->event === 'updated') {
                return $f['old'] === '' || $f['old'] === null ? $f['label'] . ': ' . Str::limit((string) $f['new'], 60)
                    : $f['label'] . ': ' . Str::limit($f['old'], 60) . ' → ' . ($f['new'] === '' ? $this->t('nothing') : Str::limit((string) $f['new'], 60));
            }

            return $f['label'] . ' ' . Str::limit((string) ($row->event === 'deleted' ? $f['old'] : $f['new']), 60);
        }, array_slice($fields, 0, $most));

        $more = $row->event === 'updated' ? count($fields) - $most : 0;

        return implode('; ', $said) . ($more > 0 ? ' ' . trans_choice('{1} and 1 more|[2,*] and :count more', $more, ['count' => $more]) : '');
    }

    public function label(string $field): string
    {
        return $this->labels[$field] ??= $this->labelFor($field);
    }

    private function labelFor(string $field): string
    {
        if (str_contains($field, '.')) {
            [$first, $second] = explode('.', $field, 2);

            return $this->label($first) . ', ' . Str::lcfirst($this->label(str_replace('.', '_', $second)));
        }

        return $this->t(self::FIELDS[$field] ?? Str::ucfirst(strtolower(Str::headline(preg_replace('/^is_|_id$/', '', $field) ?: $field))));
    }

    public function show(string $table, string $field, $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_array($value)) {
            $flat = array_filter($value, 'is_scalar');

            return count($flat) === count($value) && array_is_list($value) ? implode(', ', $value) : Str::limit(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 600);
        }
        $codes = self::CODES["$table.$field"] ?? self::CODES[$field] ?? null;
        if ($codes && isset($codes[(string) (int) $value]) && is_numeric($value)) {
            return $this->t($codes[(string) (int) $value]);
        }
        if (is_bool($value) || (preg_match(self::YES_NO, $field) && in_array((string) $value, ['0', '1'], true))) {
            return $value ? $this->t('Yes') : $this->t('No');
        }
        if ($field === 'status' && in_array((string) $value, ['0', '1'], true)) {
            return $value ? $this->t('Active') : $this->t('Not active');
        }
        if ($field === 'payment_method' && is_numeric($value)) {
            return in_array($table, ['expenses', 'incomes'], true) ? (string) PaymentMethod::label($value) : (string) FeesPaymentMethod::label($value);
        }
        if (is_numeric($value) && ($target = Names::target($table, $field))) {
            $name = $this->names->of($target, $value);

            return $name ?? $this->t('number :n, no longer there', ['n' => $value]);
        }
        if (is_numeric($value) && preg_match(self::MONEY, $field) && !str_ends_with($field, '_hour')) {
            return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $value)) {
            try {
                $date = Carbon::parse($value);
                if (str_contains($value, 'T') && str_ends_with($value, 'Z')) {
                    $date->setTimezone(config('app.timezone'));
                }

                return $field === 'salary_month' ? $date->format('F Y') : $date->format($date->format('H:i:s') === '00:00:00' ? 'd M Y' : 'd M Y, H:i');
            } catch (\Throwable $e) {
                return $value;
            }
        }
        if (is_numeric($value) && str_contains((string) $value, '.')) {
            return rtrim(rtrim((string) $value, '0'), '.');
        }
        $text = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", (string) $value)));

        return preg_match('/^[a-z]+(_[a-z]+)+$/', $text) ? Str::ucfirst(str_replace('_', ' ', $text)) : $text;
    }

    // ── Who, and from what ───────────────────────────────────────────────

    /** @return array{name:string, kind:string, as:?string} */
    public function who($row): array
    {
        $type = $row->getRawOriginal('user_type');
        $table = $type ? Catalogue::tableOf($type) : null;
        $kind = ['users' => $this->t('Staff'), 'students' => $this->t('Student'), 'applicants' => $this->t('Applicant')][$table] ?? null;

        if ($row->acting_admin_id) {
            return [
                'name' => ($by = $this->names->row('users', $row->acting_admin_id)) ? trim($by['first_name'] . ' ' . $by['last_name']) : $this->t('A member of staff'), 'kind' => $this->t('Staff'),
                'as' => $this->t('signed in as :name', ['name' => $row->who ?: $this->t('somebody else')]),
            ];
        }
        if ($row->user_id) {
            return ['name' => $row->who ?: $this->t('An account that no longer exists'), 'kind' => $kind ?? '', 'as' => null];
        }

        return match (true) {
            (bool) $row->who => ['name' => $row->who, 'kind' => '', 'as' => null],
            in_array($row->event, ['failed_login', 'login_blocked'], true) => ['name' => $this->t('Not signed in'), 'kind' => '', 'as' => null],
            $row->source === 'provider' => ['name' => $this->t('Payment company'), 'kind' => $this->t('Automatic'), 'as' => null],
            $row->source === 'server' => ['name' => $this->t('Technician'), 'kind' => $this->t('On the server'), 'as' => null],
            $row->source === 'task' => ['name' => $this->t('The system'), 'kind' => $this->t('Automatic'), 'as' => null],
            default => ['name' => $this->t('Not signed in'), 'kind' => '', 'as' => null],
        };
    }

    public static function device(?string $agent): string
    {
        if (!$agent || $agent === 'Symfony') {
            return '';
        }
        $has = fn (string $s) => stripos($agent, $s) !== false;
        $browser = match (true) {
            $has('FBAN') || $has('FBAV') => 'Facebook', $has('Edg') => 'Edge', $has('OPR') || $has('Opera') => 'Opera', $has('SamsungBrowser') => 'Samsung Internet',
            $has('Firefox') || $has('FxiOS') => 'Firefox', $has('Chrome') || $has('CriOS') => 'Chrome', $has('Safari') => 'Safari', default => '',
        };
        $on = match (true) {
            $has('Android') => 'Android', $has('iPhone') => 'iPhone', $has('iPad') => 'iPad', $has('Windows') => 'Windows', $has('Mac OS') => 'Mac', $has('Linux') => 'Linux', default => '',
        };

        return trim($browser . ($on ? ($browser ? ', ' : '') . $on : '')) ?: Str::limit($agent, 40);
    }
}
