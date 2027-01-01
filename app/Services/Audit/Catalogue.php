<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What each table is called in the audit trail, which part of the school it
 * belongs to, and which of them are not worth a line.
 *
 * A new table that has no place here is still recorded, under "Other" and with
 * its own name; scripts/audit_trail_test.php names it so that somebody gives it
 * a place.
 */
class Catalogue
{
    /** In the order they weigh when one action touches several. */
    public const AREAS = [
        'access' => 'Sign-in and rights',
        'pay' => 'Staff pay',
        'money' => 'Fees and money',
        'marks' => 'Marks and results',
        'students' => 'Students and admissions',
        'staff' => 'Staff',
        'teaching' => 'Courses, timetable and attendance',
        'settings' => 'Settings',
        'website' => 'Website and notices',
        'other' => 'Library, stores and others',
    ];

    public const KINDS = [
        'created' => 'Added',
        'updated' => 'Changed',
        'deleted' => 'Deleted',
        'signed_in' => 'Signed in or out',
        'failed_login' => 'Failed sign-in',
        'signed_as' => 'Signed in as somebody else',
        'downloaded' => 'Downloaded or printed',
        'refused' => 'Refused',
    ];

    /** What is worth a look, in plain words. */
    public const FLAGS = [
        'deleted' => 'Deleted',
        'money_changed' => 'Money changed after it was entered',
        'mark_changed' => 'Marks changed after they were entered',
        'mark_after_publish' => 'Results changed after publishing',
        'backdated' => 'Dated more than 30 days back',
        'rights_changed' => 'Rights and accounts changed',
        'password_set_by_other' => 'Password set by somebody else',
        'as_other' => 'Done while signed in as somebody else',
        'by_hand' => 'Done on the server, outside the pages',
        'refused' => 'Tried to open what they may not',
        'failed' => 'The system stopped with an error',
    ];

    /** Never recorded: the machinery, and what is private between people. */
    private const IGNORED = [
        'audit_logs', 'audit_seals', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'job_batches', 'migrations', 'notifications',
        'password_resets', 'password_reset_tokens', 'two_factor_codes', 'permission_sync_memory',
        'failed_login_attempts', // each one already has its own line; clearing them is recorded
        'mailbox_messages', 'mailbox_threads', 'mailbox_participants', 'mailbox_attachments', 'mailbox_broadcasts',
        'exam_mark_drafts', 'e_book_readings', 'e_book_favorites', 'student_class_notes',
        'class_session_messages', 'class_session_alert_upvotes', 'marks_reminders',
    ];

    /** Deleting from these is recorded all the same. */
    private const DELETES_COUNT = ['failed_login_attempts'];

    /** Changed by the system all the time, and by nobody in particular. */
    private const NOISE = [
        'updated_at', 'created_at', 'remember_token', 'last_seen_at', 'portal_last_login_at', 'draft_last_saved_at',
        'failed_login_attempts', 'raw_request', 'raw_response',
    ];

    /**
     * table | what one of its records is called | area | r: kept, but only
     * shown when everything is asked for; l: a link between two records.
     */
    private const TABLES = <<<'TXT'
        users|staff account|staff
        roles|role|access
        permissions|right|access|r
        role_has_permissions|right of a role|access|l
        model_has_roles|role of a person|access|l
        model_has_permissions|right of a person|access|l
        security_settings|security setting|access
        ip_whitelists|trusted internet address|access
        personal_access_tokens|access key|access
        failed_login_attempts|failed sign-ins|access

        payrolls|payroll|pay
        payroll_details|payroll line|pay
        payroll_hour_lines|hours paid|pay
        payroll_tax_lines|payroll tax|pay
        payroll_settings|payroll setting|pay
        hourly_rates|hourly rate|pay
        staff_loans|staff loan or advance|pay
        staff_bank_accounts|staff bank account|pay
        staff_tax_exemptions|tax exemption|pay
        tax_remittances|tax payment|pay
        tax_settings|tax setting|pay
        tax_groups|tax group|pay
        allowance_types|allowance type|pay
        deduction_types|deduction type|pay

        fees|fee|money
        fees_categories|fee type|money
        fees_discounts|fee discount|money
        fees_fines|fee fine|money
        fees_masters|fee charged to a group|money
        fees_master_student_enroll|student in a group fee|money|l
        fees_category_fees_discount|fee type of a discount|money|l
        fees_category_fees_fine|fee type of a fine|money|l
        fees_discount_status_type|student type of a discount|money|l
        fee_billing_postings|fee posting|money|r
        fee_cash_parts|cash part of a fee|money|r
        program_semester_fees|programme fee|money
        program_semester_fee_breakdowns|programme fee line|money
        payment_receipts|receipt|money
        installment_payment_receipts|instalment receipt|money
        payment_plans|payment plan|money
        payment_plan_installments|instalment|money
        payment_plan_payments|instalment payment|money
        payment_plan_agreements|payment plan agreement|money
        payment_plan_agreement_events|payment plan agreement step|money|r
        multi_payments|payment for several fees|money
        multi_payment_distributions|share of a payment|money
        student_credits|student credit|money
        student_credit_postings|student credit posting|money|r
        credit_applications|credit used on a fee|money
        fapshi_transactions|mobile payment|money
        momo_transactions|mobile payment|money
        platform_fee_payments|platform fee payment|money
        platform_fee_exemptions|platform fee exemption|money
        platform_fee_settings|platform fee setting|money
        edutrustpay_outbox|EdutrustPay report|money|r
        edutrustpay_settings|EdutrustPay setting|money
        transactions|money movement|money
        transaction_mappings|link to the ledger|money|r
        incomes|income|money
        income_categories|income category|money
        expenses|expense|money
        expense_categories|expense category|money
        supplier_bills|supplier bill|money
        supplier_bill_lines|supplier bill line|money
        supplier_payments|supplier payment|money
        supplier_payment_allocations|share of a supplier payment|money
        payment_accounts|cash or bank account|money
        payment_account_types|account type|money
        payment_account_transactions|cash or bank movement|money
        payment_account_transfers|transfer between accounts|money
        bank_reconciliations|bank reconciliation|money
        bank_reconciliation_items|bank reconciliation line|money|r
        budgets|budget|money
        budget_allocations|budget amount|money
        budget_lines|budget line|money
        budget_line_forecasts|budget forecast|money
        budget_revisions|budget revision|money
        journal_entries|journal entry|money
        journal_entry_lines|journal line|money
        recurring_journal_entries|recurring entry|money
        recurring_journal_entry_lines|recurring entry line|money
        chart_of_accounts|ledger account|money
        default_account_mappings|default ledger account|money
        ledger_cash_settings|cash account setting|money
        accounting_settings|accounting setting|money
        accounting_periods|accounting month|money
        fiscal_years|financial year|money
        year_end_closings|year-end closing|money
        fixed_assets|asset|money
        fixed_asset_categories|asset category|money
        depreciation_schedules|depreciation|money

        exams|exam mark|marks
        subject_markings|course result|marks
        subject_marking_exam_states|course result step|marks|r
        subject_marking_workflow_logs|course result step|marks|r
        subject_marking_publish_logs|publishing of a result|marks
        exam_publishing_states|results of a course|marks
        exam_publishing_workflow_logs|results step|marks|r
        exam_script_codes|exam script code|marks
        student_exam_codes|student exam code|marks
        exam_types|exam type|marks
        exam_type_contributions|weight of an exam|marks
        exam_attendance_settings|exam attendance setting|marks
        program_assessment_configs|mark distribution|marks
        result_contributions|mark distribution|marks
        result_access_blocks|result held back|marks
        resit_requests|resit request|marks
        resit_request_windows|resit period|marks
        resit_request_workflow_logs|resit step|marks|r
        senate_deliberations|senate deliberation|marks
        senate_deliberation_programs|senate decision|marks
        senate_deliberation_logs|senate step|marks|r
        senate_signatures|senate signature|marks
        senate_student_decisions|senate decision on a student|marks
        academic_standings|academic standing|marks
        grades|grade|marks
        marks_deadlines|marks deadline|marks
        marks_deadline_extensions|extra time for marks|marks
        performance_follow_ups|follow-up after the marks|marks
        transcript_records|transcript|marks|r
        marksheet_settings|transcript setting|marks
        transfer_creadits|transferred credit|marks
        transfer_credits|transferred credit|marks

        students|student|students
        student_enrolls|enrolment|students
        student_enroll_subject|registered course|students|l
        student_relatives|student relative|students
        student_graduations|graduation|students
        student_transfers|student transfer|students
        student_leaves|student leave|students
        status_type_student|student status|students|l
        applicants|applicant account|students
        applications|application|students
        application_academic_histories|applicant school history|students
        application_approvals|application approval|students
        application_board_reviews|admissions board review|students
        application_board_signatures|admissions board signature|students
        application_documents|application document|students
        application_guardians|applicant guardian|students
        application_languages|applicant language|students
        application_status_updates|application step|students|r
        application_settings|application setting|students
        admission_dates|admission date|students
        degree_types|degree type|students
        degree_type_application_settings|degree type setting|students
        degree_type_documents|document asked for|students
        degree_type_field_settings|form field|students
        degree_type_qualifications|qualification asked for|students
        certificates|certificate|students
        certificate_templates|certificate design|students
        form_a2_settings|Form A2 setting|students
        form_a3_settings|Form A3 setting|students
        form_a3_records|Form A3|students|r
        id_card_settings|ID card setting|students
        migration_batches|data import|students
        migration_activations|data import activation|students
        migration_checks|data import check|students
        migration_signoffs|data import sign-off|students
        documents|document|students
        docables|document of a person|students|l
        notes|note|students
        noticeables|person of a notice|website|l
        status_types|student status type|students

        staff_attendances|staff attendance|staff
        staff_hourly_attendances|hourly attendance|staff
        staff_assignments|staff assignment|staff
        staff_duties|staff duty|staff
        leaves|staff leave|staff
        leave_types|leave type|staff
        departments|department|staff
        designations|designation|staff
        work_shift_types|work shift|staff
        user_program|programme of a staff member|staff|l
        meeting_schedules|meeting|staff
        meeting_types|meeting type|staff

        student_attendances|student attendance|teaching
        student_class_attendances|class attendance|teaching
        class_sessions|class session|teaching
        class_session_alerts|class alert|teaching
        class_session_questions|class question|teaching
        class_logbooks|logbook|teaching
        class_routines|timetable slot|teaching
        class_rooms|room|teaching
        exam_routines|exam timetable slot|teaching
        exam_routine_room|room of an exam|teaching|l
        exam_routine_user|invigilator of an exam|teaching|l
        timetable_breaks|timetable break|teaching
        attendance_settings|attendance setting|teaching
        subjects|course|teaching
        course_groups|course group|teaching
        course_registration_deadlines|course registration deadline|teaching
        enroll_subjects|courses of a semester|teaching
        enroll_subject_subject|course of a semester|teaching|l
        programs|programme|teaching
        program_subject|course of a programme|teaching|l
        program_semester|semester of a programme|teaching|l
        program_session|year of a programme|teaching|l
        program_class_room|room of a programme|teaching|l
        batch_program|batch of a programme|teaching|l
        program_semester_sections|section of a semester|teaching
        program_session_max_credits|credit limit|teaching
        faculties|faculty|teaching
        academic_departments|academic department|teaching
        batches|batch|teaching
        sections|section|teaching
        sessions|academic year|teaching
        semesters|semester|teaching
        assignments|assignment|teaching
        student_assignments|assignment of a student|teaching
        contents|study material|teaching
        content_types|study material type|teaching
        contentables|class of a study material|teaching|l

        settings|school setting|settings
        mail_settings|e-mail setting|settings
        s_m_s_settings|SMS setting|settings
        s_m_s_notifies|SMS|settings
        email_notifies|e-mail to many|settings
        schedule_settings|scheduled task setting|settings
        activity_settings|assistant setting|settings
        print_settings|print setting|settings
        letterhead_settings|letterhead|settings
        languages|language|settings
        fields|form field|settings
        provinces|region|settings
        districts|division|settings
        religions|religion|settings
        mailbox_offices|mailbox office|settings
        mailbox_office_members|member of a mailbox office|settings|l
        whatsapp_accounts|WhatsApp setting|settings
        whatsapp_batches|WhatsApp list|settings
        whatsapp_consents|WhatsApp answer|settings
        whatsapp_messages|WhatsApp message|settings|r

        notices|notice|website
        notice_categories|notice category|website
        events|event|website
        dynamic_popups|pop-up|website
        about_us|About us page|website
        accreditations|accreditation|website
        announcements|announcement|website
        ask_questions|question|website
        call_to_actions|call to action|website
        courses|website course|website
        faqs|FAQ|website
        features|feature|website
        galleries|gallery picture|website
        history_timeline|history line|website
        leadership_team|leader|website
        news|news|website
        pages|page|website
        projects|project|website
        resources|resource|website
        sectors|sector|website
        sliders|slider|website
        social_settings|social media setting|website
        support_services|support service|website
        testimonials|testimonial|website
        topbar_settings|top bar setting|website
        web_admissions_pages|admissions page|website
        web_campus_life_sections|campus life section|website
        web_events|website event|website
        welcome_messages|welcome message|website

        books|book|other
        book_categories|book category|other
        book_requests|book request|other
        issue_returns|book loan|other
        library_members|library member|other
        outside_users|outside library member|other
        e_books|e-book|other
        e_book_categories|e-book category|other
        e_book_reviews|e-book review|other|r
        equipment_items|property item|other
        equipment_places|room or lab|other
        equipment_moves|property move|other
        equipment_repairs|repair|other
        equipment_loans|equipment loan|other
        equipment_desks|lending desk|other
        equipment_checks|room check|other
        equipment_check_lines|item in a room check|other
        clearances|clearance|other
        supply_items|supply|other
        supply_stocks|supply in stock|other|r
        supply_movements|supply movement|other
        supply_requests|request for supplies|other
        supply_request_lines|line of a supplies request|other
        supply_deliveries|supplies delivery|other
        supply_delivery_lines|line of a delivery|other
        supply_counts|stock count|other
        supply_count_lines|line of a stock count|other
        shop_products|shop item|other
        shop_settings|shop settings|money|r
        shop_tills|shop till|money
        shop_till_money|money of a shop till|money
        shop_sales|shop sale|money
        shop_sale_lines|line of a shop sale|money
        shop_returns|shop return|money
        shop_events|event where the shop sells|other
        shop_sheets|sheet of items given out to sell|money
        shop_sheet_lines|item on a sheet given out to sell|money
        shop_sheet_backs|count of items brought back from an event|money
        loan_desk_settings|lending desk setting|other
        items|store item|other
        item_categories|store category|other
        item_issues|item given out|other
        item_stocks|stock|other
        item_stores|store|other
        item_suppliers|supplier|other
        hostels|hostel|other
        hostel_rooms|hostel room|other
        hostel_room_types|hostel room type|other
        hostel_members|hostel member|other
        transport_routes|transport route|other
        transport_vehicles|vehicle|other
        transport_route_transport_vehicle|vehicle of a route|other|l
        transport_members|transport member|other
        visitors|visitor|other
        visit_purposes|visit purpose|other
        phone_logs|phone call|other
        postal_exchanges|letter or parcel|other
        postal_exchange_types|letter type|other
        complains|complaint|other
        complain_sources|complaint source|other
        complain_types|complaint type|other
        enquiries|enquiry|other
        enquiry_references|enquiry reference|other
        enquiry_sources|enquiry source|other
        TXT;

    private static ?array $tables = null;
    private static array $tableOf = [];
    private static array $classOf = [];

    /** @return array<string, array{label:string, area:string, routine:bool, link:bool}> */
    public static function tables(): array
    {
        if (self::$tables === null) {
            self::$tables = [];
            foreach (explode("\n", self::TABLES) as $line) {
                $p = explode('|', trim($line));
                if (count($p) >= 3) {
                    self::$tables[$p[0]] = ['label' => $p[1], 'area' => $p[2], 'routine' => ($p[3] ?? '') === 'r', 'link' => ($p[3] ?? '') === 'l'];
                }
            }
        }

        return self::$tables;
    }

    public static function ignored(): array
    {
        return self::IGNORED;
    }

    public static function watches(string $table, string $op = 'update'): bool
    {
        return !in_array($table, self::IGNORED, true) || ($op === 'delete' && in_array($table, self::DELETES_COUNT, true));
    }

    public static function label(?string $table): string
    {
        return self::tables()[$table]['label'] ?? strtolower(Str::headline(Str::singular((string) ($table ?: 'record'))));
    }

    public static function area(?string $table): string
    {
        return self::tables()[$table]['area'] ?? 'other';
    }

    public static function isRoutine(?string $table): bool
    {
        return self::tables()[$table]['routine'] ?? false;
    }

    public static function isLink(?string $table): bool
    {
        return self::tables()[$table]['link'] ?? false;
    }

    public static function isNoise(string $field): bool
    {
        return in_array($field, self::NOISE, true);
    }

    /** The table behind the class name an older line carries. */
    public static function tableOf(?string $type): ?string
    {
        if (!$type) {
            return null;
        }
        if (str_starts_with($type, 'table:')) {
            return substr($type, 6);
        }
        if (array_key_exists($type, self::$tableOf)) {
            return self::$tableOf[$type];
        }

        $table = null;
        try {
            if (in_array($type, ['App\User', 'App\Models\User'], true)) {
                $table = 'users';
            } elseif (class_exists($type) && is_subclass_of($type, Model::class)) {
                $table = (new $type)->getTable();
            } else {
                $table = Str::snake(Str::pluralStudly(class_basename($type)));
            }
        } catch (\Throwable $e) {
            // a class that no longer loads: the line stays, without its table
        }

        return self::$tableOf[$type] = $table;
    }

    /** The model a table belongs to, so that a change made without it is found with the others. */
    public static function typeOf(string $table): string
    {
        if (isset(self::$classOf[$table])) {
            return self::$classOf[$table];
        }

        $type = 'table:' . $table;
        if ($table === 'users') {
            $type = \App\User::class;
        } elseif ($table === 'roles' || $table === 'permissions') {
            $type = $table === 'roles' ? \Spatie\Permission\Models\Role::class : \Spatie\Permission\Models\Permission::class;
        } elseif (!self::isLink($table)) {
            $class = 'App\\Models\\' . Str::studly(Str::singular($table));
            try {
                if (is_file(app_path('Models/' . class_basename($class) . '.php')) && class_exists($class) && (new $class)->getTable() === $table) {
                    $type = $class;
                }
            } catch (\Throwable $e) {
                // keep the table's own name
            }
        }

        return self::$classOf[$table] = $type;
    }

    /** Where the record itself can be opened. */
    public static function link(?string $table, $id): ?string
    {
        $route = [
            'students' => 'admin.student.show', 'users' => 'admin.user.show', 'applications' => 'admin.application.show',
            'journal_entries' => 'admin.journal-entries.show', 'supplier_bills' => 'admin.supplier-bill.show', 'payment_plans' => 'admin.payment-plan.show',
            'budgets' => 'admin.budget.show', 'roles' => 'admin.role.edit', 'fixed_assets' => 'admin.fixed-assets.show',
        ][$table] ?? null;

        try {
            return $route && $id && \Route::has($route) ? route($route, $id) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
