<?php

namespace App\Testbed;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a copy of a real school's database into the training data.
 *
 * In this order: learn who the real people are, empty what a trainee has no
 * use for, replace the people themselves, then go over every text column of
 * every table for what is left, and last, look again. A copy in which the
 * last look still finds a real person is refused (`leaks`), so a table added
 * to the system later cannot quietly carry names out.
 */
class Anonymiser
{
    /** Emptied: logs, messages, secrets, pay, and outside people. */
    private const EMPTY = [
        'audit_logs', 'audit_seals', 'notifications', 'failed_login_attempts', 'two_factor_codes', 'password_resets', 'personal_access_tokens',
        'failed_jobs', 'jobs', 'ip_whitelists', 'edutrustpay_outbox', 'edutrustpay_settings', 'fapshi_transactions', 'momo_transactions',
        'mailbox_attachments', 'mailbox_broadcasts', 'mailbox_messages', 'mailbox_participants', 'mailbox_threads', 'whatsapp_messages', 'whatsapp_accounts', 'whatsapp_consents', 'whatsapp_batches',
        'email_notifies', 's_m_s_notifies', 'phone_logs', 'visitors', 'enquiries', 'complains', 'postal_exchanges', 'meeting_schedules',
        'outside_users', 'student_relatives', 'leaves', 'student_leaves', 'book_requests',
        'class_session_messages', 'class_session_alerts', 'class_session_questions',
        'student_class_notes', 'notes', 'documents', 'application_board_signatures', 'senate_signatures', 'announcements',
        'migration_batches', 'migration_checks', 'migration_signoffs', 'migration_activations', 'ask_questions',
        'payrolls', 'payroll_details', 'payroll_tax_lines', 'payroll_hour_lines', 'tax_remittances',
        'staff_loans', 'staff_tax_exemptions', 'hourly_rates',
        'student_class_attendances', 'result_access_blocks', 'performance_follow_ups',
    ];

    /** Journal entries that came from pay, removed with it. */
    private const PAY_ENTRIES = ['payroll', 'payroll_reversal', 'staff_loan', 'staff_loan_reversal', 'tax_remittance', 'tax_remittance_reversal'];

    /** Text columns of a person's record that say nothing about who they are. */
    private const KEEP = [
        'stage', 'religion', 'country', 'nationality', 'mother_tongue', 'academic_year', 'instruction_language_secondary',
        'relationship', 'type', 'qualification_key', 'certificate_obtained', 'instruction_language', 'education_level',
        'document_type', 'former_programme', 'former_last_year',
    ];

    /** Never read for names: the system's own words. */
    private const SYSTEM = [
        'migrations', 'permissions', 'roles', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'languages',
        'fields', 'chart_of_accounts', 'subjects', 'programs', 'security_settings', 'accounting_settings', 'attendance_settings',
        'grades', 'degree_type_field_settings',
    ];

    /** Columns outside the people tables that hold one person's name. */
    private const NAMED = [
        ['leadership_team', 'name'], ['faculties', 'dean_name'], ['testimonials', 'name'],
        ['form_a3_settings', 'hnd_coordinator_name'], ['form_a3_settings', 'dir_acad_name'],
        ['form_a3_records', 'hnd_coordinator_name'], ['form_a3_records', 'dir_acad_name'],
        ['form_a2_settings', 'finance_director_name'], ['form_a2_settings', 'registrar_name'],
        ['senate_deliberations', 'chairperson'], ['senate_deliberations', 'registrar'], ['application_approvals', 'signed_name'],
        ['hostels', 'warden_name'], ['transport_vehicles', 'driver_name'], ['item_suppliers', 'contact_person'],
    ];

    /** How to reach them, and what they are called elsewhere. */
    private const CONTACTS = [
        ['leadership_team', 'bio'], ['leadership_team', 'email'], ['leadership_team', 'phone'], ['leadership_team', 'photo'],
        ['faculties', 'dean_photo'], ['faculties', 'email'], ['faculties', 'phone'], ['academic_departments', 'email'], ['academic_departments', 'phone'],
        ['testimonials', 'attach'], ['hostels', 'warden_contact'], ['transport_vehicles', 'driver_contact'], ['transport_vehicles', 'driver_license'],
        ['item_suppliers', 'contact_person_email'], ['item_suppliers', 'contact_person_phone'], ['item_suppliers', 'email'], ['item_suppliers', 'phone'],
        ['support_services', 'contact_info'], ['senate_deliberations', 'conditions'], ['senate_deliberations', 'action_items'],
    ];

    /** Free text written by staff about somebody. Cleared wherever it may be empty. */
    private const REMARKS = '/(^|_)(note|notes|remark|remarks|reason|comment|comments)$/';

    private Identities $people;
    private array $matricules = [];
    private array $phones = [];
    private array $schoolContacts = [];
    private \Closure $say;

    public function __construct(private string $password, private string $adminPassword, ?callable $say = null)
    {
        $this->people = new Identities((string) config('testbed.email_domain'));
        $this->say = \Closure::fromCallable($say ?? fn () => null);
    }

    public static function refusal(): ?string
    {
        if (!config('testbed.enabled')) {
            return 'This install is not a testbed (TESTBED is not true in .env).';
        }
        $allowed = (string) config('testbed.database');
        $actual = (string) DB::selectOne('select database() as d')->d;
        if ($allowed === '' || $allowed !== $actual) {
            return "The database in use ($actual) is not the one TESTBED_DATABASE names ($allowed).";
        }

        return null;
    }

    /** @return array{people: int, matricules: int, logins: array, leaks: array} */
    public function run(): array
    {
        if ($why = self::refusal()) {
            throw new RuntimeException($why);
        }

        DB::disableQueryLog();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (['learn', 'discard', 'replacePeople', 'replaceOfficials', 'replaceReferences', 'cleanSettings', 'readEverything'] as $step) {
                ($this->say)(Str::headline($step));
                $this->{$step}();
            }
            $logins = $this->logins();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        ($this->say)('Looking again for real people');

        return ['people' => $this->people->count(), 'matricules' => count($this->matricules), 'logins' => $logins, 'leaks' => $this->leaks()];
    }

    /* ---- who is real ------------------------------------------------- */

    private function learn(): void
    {
        foreach (['applicants', 'applications', 'students', 'users'] as $table) {
            foreach (DB::table($table)->get() as $r) {
                $this->people->learn(trim("$r->first_name $r->last_name " . ($r->other_names ?? '')), $r->email);
                foreach (['father_name', 'mother_name', 'former_name', 'declaration_name', 'bank_account_name'] as $c) {
                    $this->people->learn($r->{$c} ?? null);
                }
                $this->phone($r->phone ?? null, $r->emergency_phone ?? null, $r->alternate_phone ?? null);
                $this->matricule($r->student_id ?? null);
                $this->matricule($r->registration_no ?? null);
                $this->matricule($r->former_matricule ?? null);
            }
        }
        foreach (DB::table('application_guardians')->get() as $r) {
            $this->people->learn($r->full_name, $r->email);
            $this->phone($r->phone_primary, $r->phone_secondary);
        }
        foreach (array_merge(self::NAMED, [
            ['student_relatives', 'name'], ['staff_bank_accounts', 'account_name'], ['transcript_records', 'student_name'],
            ['visitors', 'name'], ['enquiries', 'name'], ['complains', 'name'],
        ]) as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->each(fn ($n) => $this->people->learn($n));
            }
        }
        foreach ([['student_enrolls', 'matricule'], ['student_enrolls', 'previous_matricule'], ['transcript_records', 'matricule'], ['student_graduations', 'matricule']] as [$t, $c]) {
            DB::table($t)->whereNotNull($c)->distinct()->pluck($c)->each(fn ($m) => $this->matricule($m));
        }
        $this->renumber();

        // What the school publishes about itself may stay.
        foreach ([['settings', 'email'], ['settings', 'phone'], ['topbar_settings', 'email'], ['topbar_settings', 'phone']] as [$t, $c]) {
            foreach (DB::table($t)->pluck($c) as $v) {
                foreach (preg_split('/[,;\/]+/', (string) $v) as $one) {
                    if (($one = strtolower(trim($one))) !== '') {
                        $this->schoolContacts[str_contains($one, '@') ? $one : $this->digits($one)] = true;
                    }
                }
            }
        }
    }

    private function phone(?string ...$numbers): void
    {
        foreach ($numbers as $n) {
            if (strlen($d = $this->digits($n)) >= 8) {
                $this->phones[$d] ??= '6000' . str_pad((string) (count($this->phones) + 1), 5, '0', STR_PAD_LEFT);
            }
        }
    }

    private function digits(?string $number): string
    {
        return substr(preg_replace('/\D/', '', (string) $number), -9);
    }

    private function matricule(?string $m): void
    {
        $m = strtoupper(trim((string) $m));
        if ($m !== '' && preg_match('/\d/', $m)) {
            $this->matricules[$m] = null;
        }
    }

    /**
     * New matricules in the school's own format: same programme and year, the
     * number moved out of the range in use and the order shuffled, so one read
     * on the testbed cannot be looked up on the real system.
     */
    private function renumber(): void
    {
        $series = [];
        foreach (array_keys($this->matricules) as $m) {
            $m = (string) $m;
            if (!preg_match('/^(.*?)(\d{2,})(\D*)$/', $m, $p)) {
                $p = [$m, $m, '0', ''];
            }
            $series[$p[1] . '|' . $p[3]][] = [$m, $p[1], (int) $p[2], strlen($p[2]), $p[3]];
        }
        foreach ($series as $rows) {
            $start = max(500, (int) (ceil((max(array_column($rows, 2)) + 1) / 100) * 100));
            $numbers = range($start + 1, $start + count($rows));
            shuffle($numbers);
            foreach ($rows as $i => [$m, $head, , $width, $tail]) {
                $this->matricules[$m] = $head . str_pad((string) $numbers[$i], $width, '0', STR_PAD_LEFT) . $tail;
            }
        }
    }

    /* ---- what goes altogether ---------------------------------------- */

    private function discard(): void
    {
        $entries = DB::table('journal_entries')->whereIn('reference_type', self::PAY_ENTRIES)->pluck('id');
        DB::table('journal_entry_lines')->whereIn('journal_entry_id', $entries)->delete();
        DB::table('transaction_mappings')->where('transaction_type', 'payroll')->delete();
        DB::table('journal_entries')->whereIn('id', $entries)->delete();

        foreach (self::EMPTY as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }
    }

    /* ---- the people --------------------------------------------------- */

    private function replacePeople(): void
    {
        $hash = Hash::make($this->password);
        // The readable copy is what "Print password" prints.
        $text = Crypt::encryptString($this->password);
        foreach (['applicants', 'applications', 'students', 'users'] as $table) {
            $blank = $this->blankColumns($table);
            foreach (DB::table($table)->get() as $r) {
                DB::table($table)->where('id', $r->id)->update(array_intersect_key(
                    array_merge($blank, $this->person($table, $r, $hash, $text)), (array) $r));
            }
        }

        foreach (DB::table('application_guardians')->get() as $r) {
            $who = $this->people->becomes($r->full_name, $r->email);
            DB::table('application_guardians')->where('id', $r->id)->update(array_merge($this->blankColumns('application_guardians'), [
                'full_name' => $who['full'],
                'email' => $r->email ? $this->people->email($who, 'application_guardians') : null,
                'occupation' => $r->occupation ? 'Trader' : null,
                'phone_primary' => $r->phone_primary ? '+237' . $this->fakePhone($r->phone_primary) : null,
                'address_line1' => $r->address_line1 ? 'Sample address' : null,
                'city' => $r->city ? 'Bamenda' : null,
            ]));
        }
        foreach (DB::table('application_academic_histories')->get() as $r) {
            DB::table('application_academic_histories')->where('id', $r->id)->update(array_merge($this->blankColumns('application_academic_histories'), [
                'institution_name' => 'Sample School ' . ($r->id % 20 + 1),
                'awarding_body' => $r->awarding_body ? 'Sample Board' : null,
                'city' => $r->city ? 'Bamenda' : null,
            ]));
        }
        // Each document keeps a file of its own, so replacing one leaves the others.
        DB::table('application_documents')->whereNotNull('file_path')->where('file_path', '<>', '')
            ->update(['file_path' => DB::raw("concat('sample-document-', id, '.pdf')"), 'notes' => null, 'rejection_reason' => null]);
    }

    private function person(string $table, object $r, string $hash, string $text): array
    {
        $who = $this->people->becomes(trim("$r->first_name $r->last_name " . ($r->other_names ?? '')), $r->email, $r->gender ?? 0);
        $new = [
            'first_name' => $who['first'], 'last_name' => $who['last'], 'email' => $this->people->email($who, $table),
            'phone' => '+237' . $this->fakePhone($r->phone ?? null), 'password' => $hash, 'password_text' => $text,
        ];

        // Filled in only where the real record was, so half-finished
        // applications stay half finished.
        foreach ([
            'father_name' => 'Pa ' . $who['last'], 'mother_name' => 'Ma ' . $who['last'], 'father_occupation' => 'Farmer', 'mother_occupation' => 'Trader',
            'declaration_name' => $who['full'], 'present_address' => 'Sample address ' . $who['n'], 'permanent_address' => 'Sample address ' . $who['n'],
            'postal_address_line1' => 'Sample address ' . $who['n'], 'national_id' => 'TB' . str_pad((string) $who['n'], 8, '0', STR_PAD_LEFT),
            'emergency_phone' => '+237' . $this->fakePhone($r->emergency_phone ?? null),
            'school_name' => 'Sample School ' . ($who['n'] % 20 + 1), 'collage_name' => 'Sample College ' . ($who['n'] % 9 + 1),
            'previous_school' => 'Sample Institute ' . ($who['n'] % 9 + 1), 'birth_city' => 'Bamenda', 'birth_region' => 'North West', 'birth_country' => 'Cameroon',
        ] as $column => $value) {
            if (!empty($r->{$column})) {
                $new[$column] = $value;
            }
        }
        foreach (['student_id', 'registration_no', 'former_matricule'] as $c) {
            if (isset($r->{$c}) && is_string($r->{$c}) && $r->{$c} !== '') {
                $new[$c] = $this->matricules[strtoupper(trim($r->{$c}))] ?? $r->{$c};
            }
        }
        if (!empty($r->dob)) {
            $new['dob'] = date('Y-m-d', strtotime($r->dob) + random_int(-170, 170) * 86400);
        }
        foreach (['national_id_issue_date', 'national_id_expiry_date', 'passport_issue_date', 'passport_expiry_date'] as $c) {
            $new[$c] = null;
        }
        foreach (['two_factor_enabled' => 0, 'two_factor_enabled_at' => null, 'failed_login_attempts' => 0, 'blocked_at' => null, 'blocked_by' => null, 'disabled_at' => null, 'must_change_password' => 0] as $c => $v) {
            $new[$c] = $v;
        }

        if ($table === 'applications') {
            // The screens read whether the terms were agreed; the rest says who and from where.
            $meta = $r->portal_meta ? (array) json_decode($r->portal_meta, true) : null;
            $new['portal_meta'] = $meta === null ? null : json_encode(array_intersect_key($meta,
                array_flip(['agreed_to_terms', 'agreed_at', 'submitted_automatically', 'submitted_at'])));
        }
        if ($table === 'users') {
            $new['staff_id'] = 'TB-' . str_pad((string) $r->id, 4, '0', STR_PAD_LEFT);
            $new['basic_salary'] = (float) $r->basic_salary <= 0 ? 0
                : ((int) $r->salary_type === 2 ? random_int(4, 10) * 500 : random_int(16, 60) * 5000);
        }

        return $new;
    }

    /** Every text column of a person's record, emptied unless KEEP says otherwise. */
    private function blankColumns(string $table): array
    {
        $blank = [];
        foreach ($this->textColumns($table) as $c) {
            if (!in_array($c->name, self::KEEP, true)) {
                $blank[$c->name] = $c->nullable ? null : '';
            }
        }

        return $blank;
    }

    private function fakePhone(?string $real): string
    {
        return $this->phones[$this->digits($real)] ?? '6000' . random_int(90000, 99999);
    }

    /* ---- the officials ------------------------------------------------ */

    private function replaceOfficials(): void
    {
        foreach (self::NAMED as [$t, $c]) {
            if (Schema::hasColumn($t, $c)) {
                foreach (DB::table($t)->whereNotNull($c)->where($c, '<>', '')->distinct()->pluck($c) as $name) {
                    DB::table($t)->where($c, $name)->update([$c => $this->people->becomes($name)['full']]);
                }
            }
        }
        foreach (self::CONTACTS as [$t, $c]) {
            foreach ($this->textColumns($t) as $column) {
                if ($column->name === $c) {
                    DB::table($t)->update([$c => $column->nullable ? null : '']);
                }
            }
        }
        foreach (DB::table('staff_bank_accounts')->get() as $r) {
            $owner = DB::table('users')->where('id', $r->user_id)->first();
            DB::table('staff_bank_accounts')->where('id', $r->id)->update([
                'account_name' => $owner ? "$owner->first_name $owner->last_name" : 'Sample Account',
                'account_number' => '9' . str_pad((string) $r->id, 11, '0', STR_PAD_LEFT), 'branch' => null, 'ifsc_code' => null,
            ]);
        }
    }

    /* ---- codes and references ----------------------------------------- */

    private function replaceReferences(): void
    {
        foreach (DB::table('transcript_records')->get(['id', 'student_id', 'verification_code']) as $r) {
            $s = DB::table('students')->where('id', $r->student_id)->first();
            DB::table('transcript_records')->where('id', $r->id)->update([
                'student_name' => $s ? trim("$s->first_name $s->last_name") : 'Sample Student',
                // A real code would open the real transcript on the real site.
                'verification_code' => 'TB' . strtoupper(Str::random(max(8, min(30, strlen($r->verification_code)) - 2))),
            ]);
        }
        foreach (DB::table('form_a3_records')->whereNotNull('verification_code')->pluck('id') as $id) {
            DB::table('form_a3_records')->where('id', $id)->update(['verification_code' => 'TB' . Str::random(30)]);
        }
        // HND26CAE4D87C keeps its prefix and length; the rest is drawn again.
        foreach (DB::table('student_exam_codes')->get(['id', 'code']) as $r) {
            $head = preg_match('/^[A-Za-z]+\d{2}/', $r->code, $m) ? $m[0] : 'TB';
            $length = max(8, strlen($r->code) - strlen($head));
            DB::table('student_exam_codes')->where('id', $r->id)->update(['code' => $head . strtoupper(substr(bin2hex(random_bytes($length)), 0, $length))]);
        }
        // The code on an exam paper (ACC112-07) goes to another paper of the
        // same course, so a real paper cannot be looked up here.
        $papers = DB::table('exam_script_codes')->pluck('anonymous_code', 'id')
            ->groupBy(fn ($code) => preg_replace('/\d+(?=\D*$)/', '', $code), true);
        DB::table('exam_script_codes')->update(['anonymous_code' => DB::raw("concat('tmp-', id)")]);
        foreach ($papers as $codes) {
            foreach ($codes->keys()->combine($codes->values()->shuffle()) as $id => $code) {
                DB::table('exam_script_codes')->where('id', $id)->update(['anonymous_code' => $code]);
            }
        }
        DB::table('student_graduations')->whereNotNull('certificate_number')->update(['certificate_number' => DB::raw("concat('TB-', id)")]);

        foreach ([
            ['payment_receipts', 'payment_reference'], ['platform_fee_payments', 'gateway_trans_id'], ['payment_plan_payments', 'reference_no'],
            ['expenses', 'reference'], ['expenses', 'invoice_id'], ['incomes', 'reference'], ['incomes', 'invoice_id'],
            ['student_credits', 'refund_reference'], ['supplier_payments', 'reference'],
        ] as [$t, $c]) {
            if (Schema::hasColumn($t, $c)) {
                DB::table($t)->whereNotNull($c)->where($c, '<>', '')->update([$c => DB::raw("concat('TB-', id)")]);
            }
        }

        // What an expense was for often names who was paid.
        foreach ([['expenses', 'expense_categories', 'expense'], ['incomes', 'income_categories', 'income']] as [$t, $categories, $kind]) {
            $names = DB::table($categories)->pluck('title', 'id');
            foreach (DB::table($t)->get(['id', 'category_id']) as $r) {
                $title = ($names[$r->category_id] ?? 'Item') . ' ' . $r->id;
                DB::table($t)->where('id', $r->id)->update(['title' => $title, 'note' => null, 'attach' => null]);
                $entries = DB::table('journal_entries')->whereIn('reference_type', [$kind, $kind . '_reversal'])->where('reference_id', $r->id)->pluck('id');
                DB::table('journal_entries')->whereIn('id', $entries)->update(['description' => $title]);
                DB::table('journal_entry_lines')->whereIn('journal_entry_id', $entries)->update(['description' => $title]);
                DB::table('transaction_mappings')->where('transaction_type', $kind)->where('transaction_id', $r->id)->update(['description' => $title]);
            }
        }

        // Property: who sold it, who repairs it and what was noted often names a person.
        foreach ([
            'equipment_items' => ['notes', 'supplier'], 'equipment_places' => ['notes'], 'equipment_moves' => ['reason'],
            'equipment_repairs' => ['sent_to', 'result_note'], 'equipment_loans' => ['purpose_detail', 'return_note', 'follow_up_note'],
            'equipment_checks' => ['note', 'decision_note'], 'equipment_check_lines' => ['where_now'], 'clearances' => ['note', 'allowed_because', 'undo_reason'],
            'supply_items' => ['notes'], 'supply_movements' => ['collected_by', 'reason'], 'supply_requests' => ['decision_note'],
            'supply_deliveries' => ['reference', 'notes'], 'supply_counts' => ['note', 'decision_note'], 'supply_count_lines' => ['reason'],
            'shop_sales' => ['buyer_name', 'reference'], 'shop_tills' => ['close_note', 'receive_note'],
            'shop_sheets' => ['holder_name', 'holder_phone', 'note', 'waive_reason'], 'shop_sheet_backs' => ['reason'],
        ] as $t => $columns) {
            if (Schema::hasTable($t)) {
                DB::table($t)->update(array_fill_keys($columns, null));
            }
        }
        if (Schema::hasTable('equipment_repairs')) {
            DB::table('equipment_repairs')->update(['problem' => 'Does not work']);
        }
        if (Schema::hasTable('shop_returns')) {
            DB::table('shop_returns')->update(['reason' => 'Wrong size']);
        }
        if (Schema::hasTable('supply_requests')) {
            DB::table('supply_requests')->update(['purpose' => 'For a class']);
        }

        // The files themselves are never copied, so nothing may point at them.
        foreach ([
            'payment_receipts' => 'receipt_file', 'platform_fee_payments' => 'receipt_path', 'payment_plan_payments' => 'receipt_path',
            'installment_payment_receipts' => 'receipt_file', 'multi_payments' => 'receipt_path', 'notices' => 'attach',
            'contents' => 'attach', 'assignments' => 'attach', 'student_assignments' => 'attach',
        ] as $t => $c) {
            if (Schema::hasColumn($t, $c)) {
                DB::table($t)->whereNotNull($c)->update([$c => null]);
            }
        }
    }

    /* ---- settings that reach outside ---------------------------------- */

    private function cleanSettings(): void
    {
        DB::table('mail_settings')->update([
            'driver' => 'smtp', 'host' => 'testbed.invalid', 'port' => '25', 'username' => 'testbed', 'password' => 'testbed',
            'sender_email' => 'noreply@' . config('testbed.email_domain'), 'sender_name' => 'TESTBED', 'reply_email' => null]);
        DB::table('s_m_s_settings')->update([
            'nexmo_key' => null, 'nexmo_secret' => null, 'nexmo_sender_name' => null, 'twilio_sid' => null, 'twilio_auth_token' => null, 'twilio_number' => null, 'status' => 0]);
        DB::table('platform_fee_settings')->update(['online_payment_enabled' => 0, 'ussd_template' => null, 'merchant_name' => 'TESTBED', 'merchant_number' => '600000000']);
        DB::table('security_settings')->whereIn('key', ['enable_2fa_admin', 'enable_2fa_student', '2fa_mandatory_admin', '2fa_mandatory_student', 'enable_ip_whitelist'])->update(['value' => '0']);
        // Everybody in a group shares the same logins: a few typing mistakes must not lock them all out.
        DB::table('security_settings')->where('key', 'max_login_attempts')->update(['value' => '30']);
        DB::table('security_settings')->where('key', 'auto_block_threshold')->update(['value' => '100000']);
        foreach (DB::table('settings')->get(['id', 'title']) as $s) {
            DB::table('settings')->where('id', $s->id)->update(['title' => Str::limit('TESTBED ' . preg_replace('/^TESTBED /', '', (string) $s->title), 180, '')]);
        }
    }

    /* ---- everything else ----------------------------------------------- */

    private function readEverything(): void
    {
        $this->eachText(function (string $table, $id, array $row, array $nullable) {
            $new = [];
            foreach ($row as $column => $text) {
                if ($nullable[$column] && preg_match(self::REMARKS, $column)) {
                    $new[$column] = null;
                } elseif (($clean = $this->clean($text)) !== $text) {
                    $new[$column] = $clean;
                }
            }
            if ($new) {
                DB::table($table)->where('id', $id)->update($new);
            }
        });
    }

    private function clean(string $text): string
    {
        $text = preg_replace_callback('/[A-Z]{2,6}\d{2}[A-Z]{1,6}\d{2,5}[A-Z]?\b/i',
            fn ($m) => $this->matricules[strtoupper($m[0])] ?? $m[0], $text) ?? $text;

        $text = preg_replace_callback('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', function ($m) {
            $ours = '@' . config('testbed.email_domain');
            $email = strtolower($m[0]);

            return str_ends_with($email, $ours) || isset($this->schoolContacts[$email]) ? $m[0] : 'someone' . $ours;
        }, $text) ?? $text;

        $text = preg_replace_callback('/(?<![\w.\-])\+?\d[\d \-]{6,15}\d(?![\w.])/', function ($m) {
            $d = $this->digits($m[0]);

            return isset($this->phones[$d]) && !isset($this->schoolContacts[$d]) ? $this->phones[$d] : $m[0];
        }, $text) ?? $text;

        for ($i = 0; $i < 3 && ($next = $this->people->rewrite($text)) !== $text; $i++) {
            $text = $next;
        }

        return $text;
    }

    /** What still points at a real person. Says where, never who. */
    private function leaks(): array
    {
        $found = [];
        $this->eachText(function (string $table, $id, array $row) use (&$found) {
            // The columns of a name are read together as well as one by one.
            $row['(whole name)'] = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
            foreach ($row as $column => $text) {
                if ($text !== '' && $this->clean($text) !== $text) {
                    $found["$table.$column"] = ($found["$table.$column"] ?? 0) + 1;
                }
            }
        });

        return $found;
    }

    /** @param callable(string, mixed, array<string, string>, array<string, bool>): void $do */
    private function eachText(callable $do): void
    {
        foreach (DB::select("select table_name as t from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'") as $row) {
            $table = $row->t;
            $nullable = [];
            foreach ($this->textColumns($table) as $c) {
                $nullable[$c->name] = $c->nullable;
            }
            if (in_array($table, self::SYSTEM, true) || !$nullable || !Schema::hasColumn($table, 'id')) {
                continue;
            }
            DB::table($table)->select(array_merge(['id'], array_keys($nullable)))->orderBy('id')->chunkById(1000, function ($rows) use ($do, $table, $nullable) {
                foreach ($rows as $r) {
                    $r = (array) $r;
                    $id = $r['id'];
                    unset($r['id']);
                    if ($r = array_filter($r, fn ($v) => is_string($v) && $v !== '')) {
                        $do($table, $id, $r, $nullable);
                    }
                }
            });
        }
    }

    private array $columns = [];

    /** @return array<int, object{name: string, nullable: bool}> */
    private function textColumns(string $table): array
    {
        return $this->columns[$table] ??= array_map(fn ($c) => (object) ['name' => $c->n, 'nullable' => $c->y === 'YES'], DB::select(
            "select column_name as n, is_nullable as y from information_schema.columns where table_schema = database() and table_name = ?
             and data_type in ('varchar','char','text','tinytext','mediumtext','longtext','json') and column_name not in ('password', 'id')
             order by ordinal_position", [$table]));
    }

    /* ---- how trainees get in ------------------------------------------- */

    private function logins(): array
    {
        $domain = config('testbed.email_domain');
        $logins = [];
        $taken = [];
        foreach (config('testbed.logins') as $name => $role) {
            // Whoever in the role has the most to show: classes first, then the most recent visit.
            $user = DB::table('users')->join('model_has_roles as m', 'm.model_id', '=', 'users.id')->join('roles as r', 'r.id', '=', 'm.role_id')
                ->where('r.name', $role)->where('users.status', 1)->whereNotIn('users.id', $taken)
                ->orderByRaw('(select count(*) from class_routines c where c.teacher_id = users.id) desc')->orderByDesc('users.last_seen_at')
                ->select('users.id')->first();
            if (!$user) {
                continue;
            }
            $taken[] = $user->id;
            DB::table('users')->where('id', $user->id)->update(['email' => "$name@$domain", 'login' => 1]);
            $logins[] = ['role' => $role, 'email' => "$name@$domain"];
        }

        // The whole system is open to a Super Admin, so those have a password of their own.
        $supers = DB::table('users')->where('is_admin', 1)->pluck('id')->merge(
            DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')->where('r.name', 'Super Admin')->pluck('m.model_id'))->unique();
        DB::table('users')->whereIn('id', $supers)->update(['password' => Hash::make($this->adminPassword),
            'password_text' => Crypt::encryptString('(not shown on the testbed)')]);

        $student = DB::table('students')->where('status', 1)->select('id')
            ->orderByRaw('(select count(*) from subject_markings k join student_enrolls e on e.id = k.student_enroll_id where e.student_id = students.id) desc')->first();
        if ($student) {
            DB::table('students')->where('id', $student->id)->update(['email' => "student@$domain", 'login' => 1]);
            $logins[] = ['role' => 'Student', 'email' => "student@$domain"];
        }

        return $logins;
    }
}
