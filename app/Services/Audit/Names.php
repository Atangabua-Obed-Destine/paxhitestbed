<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a record is called, and which person it is about. Loaded many at a time:
 * a page of the audit trail, or an action on two hundred students, asks once
 * for each table and not once for each line.
 */
class Names
{
    /** Columns whose name does not say which table they point at. */
    private const POINTS_AT = [
        'teacher_id' => 'users', 'lecturer_id' => 'users', 'hod_user_id' => 'users', 'lent_by' => 'users', 'received_by' => 'users', 'issued_by' => 'users',
        'review_by' => 'users', 'marked_by' => 'users', 'account_id' => 'chart_of_accounts', 'debit_account_id' => 'chart_of_accounts', 'credit_account_id' => 'chart_of_accounts',
        'payable_account_id' => 'chart_of_accounts', 'cash_account_id' => 'chart_of_accounts', 'liability_account_id' => 'chart_of_accounts', 'source_account_id' => 'chart_of_accounts',
        'installment_id' => 'payment_plan_installments', 'plan_id' => 'payment_plans', 'resit_session_id' => 'sessions', 'resit_semester_id' => 'semesters', 'entry_semester_id' => 'semesters',
        'first_program_choice_id' => 'programs', 'second_program_choice_id' => 'programs', 'third_program_choice_id' => 'programs', 'previous_program_id' => 'programs',
        'admission_fee_id' => 'fees', 'room_id' => 'class_rooms', 'permission_id' => 'permissions', 'role_id' => 'roles', 'supplier_id' => 'item_suppliers',
        'supply_item_id' => 'supply_items', 'place_id' => 'equipment_places', 'to_place_id' => 'equipment_places', 'from_place_id' => 'equipment_places', 'asked_by' => 'users', 'equipment_check_id' => 'equipment_checks', 'seen_by' => 'users', 'decided_by' => 'users', 'counted_by' => 'users', 'done_by' => 'users', 'undone_by' => 'users',
        'shop_product_id' => 'shop_products', 'seller_id' => 'users', 'open_for' => 'users', 'sold_by' => 'users', 'charged_by' => 'users', 'sale_id' => 'shop_sales', 'event_id' => 'shop_events', 'sheet_id' => 'shop_sheets', 'sheet_line_id' => 'shop_sheet_lines', 'given_by' => 'users', 'waived_by' => 'users', 'undone_by' => 'users', 'charge_sale_id' => 'shop_sales', 'income_category_id' => 'income_categories',
        'reversal_entry_id' => 'journal_entries', 'reversed_entry_id' => 'journal_entries', 'void_journal_entry_id' => 'journal_entries',
        'student_id' => 'students', 'student_enroll_id' => 'student_enrolls', 'enroll_id' => 'student_enrolls', 'resit_enroll_id' => 'student_enrolls',
        'source_fee_id' => 'fees', 'refund_requested_by' => 'users', 'refund_approved_by' => 'users', 'refund_processed_by' => 'users', 'refund_rejected_by' => 'users',
    ];

    private const CATEGORY_OF = [
        'fees' => 'fees_categories', 'fees_masters' => 'fees_categories', 'expenses' => 'expense_categories', 'incomes' => 'income_categories',
        'books' => 'book_categories', 'items' => 'item_categories', 'notices' => 'notice_categories', 'e_books' => 'e_book_categories', 'fixed_assets' => 'fixed_asset_categories',
    ];

    /** Parents a name is made from. */
    private const NEEDS = [
        'student_enrolls' => ['student_id'], 'fees' => ['student_enroll_id', 'category_id'], 'payment_plans' => ['student_id'], 'payment_plan_installments' => ['payment_plan_id'],
        'payment_plan_payments' => ['installment_id'], 'payment_receipts' => ['student_id', 'fee_id'], 'exams' => ['student_enroll_id', 'subject_id', 'exam_type_id'],
        'subject_markings' => ['student_enroll_id', 'subject_id'], 'student_attendances' => ['student_enroll_id', 'subject_id'], 'payrolls' => ['user_id'], 'payroll_details' => ['payroll_id'],
        'staff_loans' => ['user_id'], 'staff_attendances' => ['user_id'], 'staff_hourly_attendances' => ['user_id'], 'journal_entry_lines' => ['journal_entry_id', 'account_id'],
        'class_routines' => ['subject_id', 'teacher_id'], 'exam_routines' => ['subject_id'], 'class_sessions' => ['subject_id', 'teacher_id'],
    ];

    private array $rows = [];
    private static ?array $tables = null;
    private static array $targets = [];

    /** The table a column points at, if it points at one. */
    public static function target(string $table, string $column): ?string
    {
        // the same few hundred columns, asked for on every line of a long list
        return array_key_exists($key = $table . '.' . $column, self::$targets) ? self::$targets[$key] : self::$targets[$key] = self::targetOf($table, $column);
    }

    private static function targetOf(string $table, string $column): ?string
    {
        if ($table === 'students' && $column === 'student_id') {
            return null; // the matricule itself
        }
        if ($column === 'category_id') {
            return self::CATEGORY_OF[$table] ?? null;
        }
        if (isset(self::POINTS_AT[$column])) {
            return self::POINTS_AT[$column];
        }
        if (str_ends_with($column, '_by')) {
            return 'users';
        }
        if (str_ends_with($column, '_id')) {
            $guess = Str::plural(substr($column, 0, -3));

            return in_array($guess, self::known(), true) ? $guess : null;
        }

        return null;
    }

    private static function known(): array
    {
        return self::$tables ??= Cache::remember('audit.tables', 3600, fn () => array_map(
            fn ($r) => array_values((array) $r)[0],
            DB::select('select table_name from information_schema.tables where table_schema = database()')
        ));
    }

    /** Load these rows, and the rows their names are made from. */
    public function load(string $table, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $missing = array_values(array_filter($ids, fn ($id) => !array_key_exists($id, $this->rows[$table] ?? [])));
        if (!$missing || !in_array($table, self::known(), true)) {
            return;
        }

        foreach ($missing as $id) {
            $this->rows[$table][$id] = null;
        }
        $found = [];
        foreach (array_chunk($missing, 500) as $some) {
            foreach (DB::table($table)->whereIn('id', $some)->get() as $row) {
                $this->rows[$table][$row->id] = $found[] = (array) $row;
            }
        }
        $this->loadParents($table, $found);
    }

    /** The same for rows that are only known from a line of the audit trail. */
    public function loadParents(string $table, array $rows): void
    {
        foreach (self::NEEDS[$table] ?? [] as $column) {
            if ($target = self::target($table, $column)) {
                $this->load($target, array_column($rows, $column));
            }
        }
    }

    public function row(string $table, $id): ?array
    {
        if (!$id || !is_numeric($id)) {
            return null;
        }
        $this->load($table, [$id]);

        return $this->rows[$table][(int) $id] ?? null;
    }

    public function of(?string $table, $id): ?string
    {
        return $table && ($row = $this->row($table, $id)) ? $this->call($table, $row) : null;
    }

    /** What this record is called, from its own values. */
    public function call(string $table, array $r): ?string
    {
        $join = fn (string $with, ...$parts) => implode($with, array_filter($parts, fn ($p) => $p !== null && trim((string) $p) !== '')) ?: null;
        $person = fn (array $r, $number) => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) . ($number ? " ($number)" : '');
        $month = fn ($d) => $d ? date('M Y', strtotime($d)) : null;
        $day = fn ($d) => $d ? date('d M Y', strtotime($d)) : null;

        $name = match ($table) {
            'students' => $person($r, $r['student_id'] ?? null),
            'users' => $person($r, $r['staff_id'] ?? null),
            'applicants' => trim($person($r, null)) ?: ($r['email'] ?? null),
            'applications' => $person($r, $r['registration_no'] ?? null),
            'student_enrolls' => $this->of('students', $r['student_id'] ?? null),
            'fees' => $join(', ', $this->of('fees_categories', $r['category_id'] ?? null), $this->of('student_enrolls', $r['student_enroll_id'] ?? null) ?? $this->of('applicants', $r['applicant_id'] ?? null)),
            'payment_receipts' => $join(', ', $r['payment_reference'] ?? null, $this->of('students', $r['student_id'] ?? null) ?? $this->of('fees', $r['fee_id'] ?? null) ?? $this->of('applicants', $r['applicant_id'] ?? null)),
            'payment_plan_installments' => $join(', ', isset($r['installment_number']) ? __('instalment :n', ['n' => $r['installment_number']]) : null, $this->of('payment_plans', $r['payment_plan_id'] ?? null)),
            'payment_plan_payments', 'installment_payment_receipts' => $this->of('payment_plan_installments', $r['installment_id'] ?? null),
            'exams' => $join(', ', $this->of('exam_types', $r['exam_type_id'] ?? null), $this->of('subjects', $r['subject_id'] ?? null), $this->of('student_enrolls', $r['student_enroll_id'] ?? null)),
            'subject_markings', 'student_attendances', 'resit_requests' => $join(', ', $this->of('subjects', $r['subject_id'] ?? null), $this->of('student_enrolls', $r['student_enroll_id'] ?? null), $day($r['date'] ?? null)),
            'subject_marking_exam_states' => $this->of('subject_markings', $r['subject_marking_id'] ?? null),
            'exam_publishing_states' => $join(', ', $this->of('subjects', $r['subject_id'] ?? null), $this->of('exam_types', $r['exam_type_id'] ?? null), $this->of('programs', $r['program_id'] ?? null)),
            'subjects' => $join(' ', $r['code'] ?? null, $r['title'] ?? null),
            'payrolls' => $join(', ', $this->of('users', $r['user_id'] ?? null), $month($r['salary_month'] ?? null)),
            'payroll_details' => $join(', ', $r['title'] ?? null, $this->of('payrolls', $r['payroll_id'] ?? null)),
            'journal_entries' => $join(', ', $r['entry_number'] ?? null, Str::limit((string) ($r['description'] ?? ''), 90)),
            'journal_entry_lines' => $join(', ', $this->of('chart_of_accounts', $r['account_id'] ?? null), $this->row('journal_entries', $r['journal_entry_id'] ?? null)['entry_number'] ?? null),
            'chart_of_accounts' => $join(' ', $r['account_code'] ?? null, $r['account_name'] ?? null),
            'transactions' => $r['transaction_id'] ?? null,
            'fees_masters' => $join(', ', $this->of('fees_categories', $r['category_id'] ?? null), $this->of('programs', $r['program_id'] ?? null)),
            'class_routines', 'exam_routines', 'class_sessions' => $join(', ', $this->of('subjects', $r['subject_id'] ?? null), $this->of('users', $r['teacher_id'] ?? null), $day($r['date'] ?? null)),
            'application_documents' => $join(', ', Str::headline((string) ($r['document_type'] ?? '')), $this->of('applications', $r['application_id'] ?? null)),
            'role_has_permissions' => $join(': ', $this->of('roles', $r['role_id'] ?? null), $this->of('permissions', $r['permission_id'] ?? null)),
            'model_has_roles' => $join(': ', $this->of('users', $r['model_id'] ?? null), $this->of('roles', $r['role_id'] ?? null)),
            'permissions' => $join(', ', $r['title'] ?? null, $r['name'] ?? null),
            'security_settings' => Str::headline((string) ($r['key'] ?? '')),
            'budget_lines' => $join(' ', $r['code'] ?? null, $r['name'] ?? null),
            'student_enroll_subject' => $join(', ', $this->of('subjects', $r['subject_id'] ?? null), $this->of('student_enrolls', $r['student_enroll_id'] ?? null)),
            'enroll_subject_subject' => $this->of('subjects', $r['subject_id'] ?? null),
            'fees_master_student_enroll' => $join(', ', $this->of('fees_masters', $r['fees_master_id'] ?? null), $this->of('student_enrolls', $r['student_enroll_id'] ?? null)),
            default => null,
        };

        if (!$name || trim($name) === '') {
            foreach (['title', 'name', 'account_name', 'number', 'entry_number', 'reference', 'invoice_id', 'code', 'trans_id', 'ip_address', 'version', 'subject', 'label', 'slug'] as $f) {
                if (!empty($r[$f]) && is_scalar($r[$f])) {
                    $name = (string) $r[$f];
                    break;
                }
            }
            $who = $table === 'subject_marking_exam_states' ? null : $this->person($table, $r);
            $name = $join(', ', $name ? Str::limit($name, 110) : null, $who ? $this->of($who[0] === 'student' ? 'students' : ($who[0] === 'staff' ? 'users' : 'applications'), $who[1]) : null);
        }

        return $name ? Str::limit(trim(preg_replace('/\s+/', ' ', $name)), 185) : null;
    }

    /**
     * The student, member of staff or application a record is about.
     *
     * @return array{0:string, 1:int}|null
     */
    public function person(string $table, array $r): ?array
    {
        $id = $r['id'] ?? null;
        if ($table === 'students') {
            return $id ? ['student', (int) $id] : null;
        }
        if ($table === 'users') {
            return $id ? ['staff', (int) $id] : null;
        }
        if ($table === 'applications') {
            return !empty($r['student_id']) ? ['student', (int) $r['student_id']] : ($id ? ['application', (int) $id] : null);
        }
        if ($table === 'model_has_roles' || $table === 'model_has_permissions') {
            return !empty($r['model_id']) && str_ends_with((string) ($r['model_type'] ?? 'User'), 'User') ? ['staff', (int) $r['model_id']] : null;
        }

        if (!empty($r['student_enroll_id']) && ($e = $this->row('student_enrolls', $r['student_enroll_id']))) {
            return ['student', (int) $e['student_id']];
        }
        if (!empty($r['student_id']) && is_numeric($r['student_id'])) {
            return ['student', (int) $r['student_id']];
        }
        foreach (['fee_id' => 'fees', 'payment_plan_id' => 'payment_plans', 'installment_id' => 'payment_plan_installments', 'subject_marking_id' => 'subject_markings', 'exam_id' => 'exams',
            'student_credit_id' => 'student_credits', 'payroll_id' => 'payrolls', 'multi_payment_id' => 'multi_payments', 'resit_request_id' => 'resit_requests'] as $column => $parent) {
            if (!empty($r[$column]) && ($p = $this->row($parent, $r[$column])) && ($who = $this->person($parent, $p))) {
                return $who;
            }
        }
        if (in_array($table, ['class_routines', 'class_sessions'], true) && !empty($r['teacher_id'])) {
            return ['staff', (int) $r['teacher_id']];
        }
        if (!empty($r['user_id']) && in_array(Catalogue::area($table), ['pay', 'staff'], true)) {
            return ['staff', (int) $r['user_id']];
        }
        if (!empty($r['application_id'])) {
            $a = $this->row('applications', $r['application_id']);

            return $a && !empty($a['student_id']) ? ['student', (int) $a['student_id']] : ['application', (int) $r['application_id']];
        }

        return null;
    }
}
