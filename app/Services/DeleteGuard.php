<?php

namespace App\Services;

use App\Models;
use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Nothing that holds the school's records may be deleted.
 *
 * Most of these tables are tied to their parent with ON DELETE CASCADE, so
 * deleting a course, a faculty or an expense category erased the marks, the
 * programmes or the money rows under it - inside MySQL, so nothing was loaded
 * and the history showed only that the course had gone. Other parents (a fee
 * category, a designation) have no foreign key and left rows pointing at
 * nothing.
 *
 * Every delete action asks here first. What is listed is what people entered:
 * marks, money, bookings, loans. Plain set-up that means nothing without its
 * parent (which programmes offer a course, which rooms a programme uses) is
 * listed in SETUP and goes with it. scripts/delete_guard_test.php reads the
 * database's own cascades and fails when one is in neither list, so a new table
 * cannot slip past.
 *
 * Programmes, sessions, semesters and sections are AcademicDependencyGuard's.
 */
class DeleteGuard
{
    /** model => [[table, column, one, many], ...]; plain table.column counts, no conditions. */
    public const RECORDS = [
        Models\Subject::class => [
            ['subject_markings', 'subject_id', 'mark', 'marks'],
            ['exams', 'subject_id', 'exam entry', 'exam entries'],
            ['student_enroll_subject', 'subject_id', 'course registration', 'course registrations'],
            ['student_attendances', 'subject_id', 'attendance record', 'attendance records'],
            ['class_sessions', 'subject_id', 'class held', 'classes held'],
            ['staff_hourly_attendances', 'subject_id', 'lecturer hour record', 'lecturer hour records'],
            ['payroll_hour_lines', 'subject_id', 'paid hour line', 'paid hour lines'],
            ['assignments', 'subject_id', 'assignment', 'assignments'],
            ['resit_requests', 'subject_id', 'resit request', 'resit requests'],
            ['transfer_credits', 'subject_id', 'transferred credit', 'transferred credits'],
            ['transfer_creadits', 'subject_id', 'transferred credit (old)', 'transferred credits (old)'],
            ['exam_publishing_states', 'subject_id', 'result record', 'result records'],
            ['exam_routines', 'subject_id', 'exam on the timetable', 'exams on the timetable'],
            ['class_routines', 'subject_id', 'class on the timetable', 'classes on the timetable'],
        ],
        Models\Faculty::class => [
            ['programs', 'faculty_id', 'programme', 'programmes'],
            ['academic_departments', 'faculty_id', 'department', 'departments'],
        ],
        Models\Sector::class => [
            ['faculties', 'sector_id', 'faculty', 'faculties'],
        ],
        Models\ExamType::class => [
            ['exams', 'exam_type_id', 'exam entry', 'exam entries'],
            ['exam_routines', 'exam_type_id', 'exam on the timetable', 'exams on the timetable'],
            ['exam_publishing_states', 'exam_type_id', 'result record', 'result records'],
            ['subject_marking_exam_states', 'exam_type_id', 'result decision', 'result decisions'],
            ['subject_marking_workflow_logs', 'exam_type_id', 'result history line', 'result history lines'],
            ['marks_deadlines', 'exam_type_id', 'marks deadline', 'marks deadlines'],
        ],
        Models\ExamRoutine::class => [
            ['exam_script_codes', 'exam_routine_id', 'exam script code', 'exam script codes'],
        ],
        Models\ClassRoutine::class => [
            ['class_sessions', 'class_routine_id', 'class held', 'classes held'],
        ],
        Models\ClassRoom::class => [
            ['class_routines', 'room_id', 'class on the timetable', 'classes on the timetable'],
            ['exam_routine_room', 'room_id', 'exam on the timetable', 'exams on the timetable'],
        ],
        Models\Batch::class => [
            ['students', 'batch_id', 'student', 'students'],
            ['applications', 'batch_id', 'application', 'applications'],
        ],
        Models\StatusType::class => [
            ['status_type_student', 'status_type_id', 'student with this status', 'students with this status'],
        ],
        Models\Assignment::class => [
            ['student_assignments', 'assignment_id', 'piece of student work', 'pieces of student work', 'attendance = 1'],
        ],

        Models\FeesCategory::class => [
            ['fees', 'category_id', 'fee', 'fees'],
            ['fees_masters', 'category_id', 'fee assignment', 'fee assignments'],
            ['program_semester_fees', 'fees_category_id', 'programme fee setting', 'programme fee settings'],
            ['student_credit_postings', 'fee_category_id', 'ledger posting of a student credit', 'ledger postings of student credits'],
        ],
        Models\IncomeCategory::class => [
            ['incomes', 'category_id', 'income entry', 'income entries'],
            ['shop_settings', 'income_category_id', 'school shop', 'school shops'],
        ],
        Models\ExpenseCategory::class => [
            ['expenses', 'category_id', 'expense entry', 'expense entries'],
            ['supplier_bill_lines', 'expense_category_id', 'supplier bill line', 'supplier bill lines'],
            ['budget_allocations', 'expense_category_id', 'budget amount', 'budget amounts'],
        ],
        Models\TaxGroup::class => [
            ['payroll_tax_lines', 'tax_group_id', 'tax line on a payslip', 'tax lines on payslips'],
        ],
        Models\TaxSetting::class => [
            ['payroll_tax_lines', 'tax_setting_id', 'tax line on a payslip', 'tax lines on payslips'],
            ['staff_tax_exemptions', 'tax_setting_id', 'staff exemption', 'staff exemptions'],
        ],

        Models\Department::class => [
            ['users', 'department_id', 'staff member', 'staff members'],
            ['budgets', 'department_id', 'budget', 'budgets'],
            ['budget_allocations', 'department_id', 'budget amount', 'budget amounts'],
            ['fixed_assets', 'department_id', 'asset', 'assets'],
            ['visitors', 'department_id', 'visitor', 'visitors'],
        ],
        Models\Designation::class => [
            ['users', 'designation_id', 'staff member', 'staff members'],
        ],
        Models\LeaveType::class => [
            ['leaves', 'type_id', 'leave request', 'leave requests'],
        ],
        Models\WorkShiftType::class => [
            ['users', 'work_shift', 'staff member', 'staff members'],
        ],

        Models\BookCategory::class => [
            ['books', 'category_id', 'book', 'books'],
            ['book_requests', 'category_id', 'book request', 'book requests'],
        ],
        Models\Book::class => [
            ['issue_returns', 'book_id', 'loan', 'loans'],
        ],
        Models\ItemCategory::class => [
            ['items', 'category_id', 'item', 'items'],
        ],
        Models\Item::class => [
            ['item_stocks', 'item_id', 'stock entry', 'stock entries'],
            ['item_issues', 'item_id', 'item given out', 'items given out'],
        ],
        Models\ItemStore::class => [
            ['item_stocks', 'store_id', 'stock entry', 'stock entries'],
        ],
        Models\Hostel::class => [
            ['hostel_rooms', 'hostel_id', 'room', 'rooms'],
        ],
        Models\HostelRoomType::class => [
            ['hostel_rooms', 'room_type_id', 'room', 'rooms'],
        ],
        Models\HostelRoom::class => [
            ['hostel_members', 'hostel_room_id', 'resident', 'residents'],
        ],
        Models\TransportRoute::class => [
            ['transport_members', 'transport_route_id', 'passenger', 'passengers'],
        ],
        Models\TransportVehicle::class => [
            ['transport_members', 'transport_vehicle_id', 'passenger', 'passengers'],
        ],

        Models\NoticeCategory::class => [
            ['notices', 'category_id', 'notice', 'notices'],
        ],
        Models\ContentType::class => [
            ['contents', 'type_id', 'content', 'contents'],
        ],
        Models\CertificateTemplate::class => [
            ['certificates', 'template_id', 'certificate issued', 'certificates issued'],
        ],
        Models\ComplainType::class => [
            ['complains', 'type_id', 'complaint', 'complaints'],
        ],
        Models\VisitPurpose::class => [
            ['visitors', 'purpose_id', 'visitor', 'visitors'],
        ],
        Models\MeetingType::class => [
            ['meeting_schedules', 'type_id', 'meeting', 'meetings'],
        ],
        Models\PostalExchangeType::class => [
            ['postal_exchanges', 'category_id', 'letter or parcel', 'letters or parcels'],
        ],
    ];

    /** Cascades that only undo set-up: they mean nothing without their parent, so they go with it. */
    public const SETUP = [
        'program_subject', 'enroll_subject_subject', 'exam_type_contributions', 'program_assessment_configs', 'result_contributions',
        'program_session_max_credits', 'batch_program', 'program_class_room', 'marks_deadline_extensions', 'marks_reminders',
        'exam_routine_room', 'exam_routine_user', 'fees_category_fees_discount', 'fees_category_fees_fine', 'fees_discount_status_type',
        'transport_route_transport_vehicle', 'program_semester_fee_breakdowns', 'tax_settings',
    ];

    /**
     * What this record holds, as [[count, words], ...]. Empty means nothing would be lost.
     *
     * @return array<int, array{0: int, 1: string}>
     */
    public function holds(Model $record): array
    {
        if ($record instanceof Models\Student) {
            return $this->studentHolds($record);
        }
        if ($record instanceof User) {
            return $this->staffHolds($record);
        }

        $found = [];
        foreach (self::RECORDS[get_class($record)] ?? [] as $rule) {
            [$table, $column, $one, $many] = $rule;
            $query = DB::table($table)->where($column, $record->getKey());
            if (isset($rule[4])) {
                $query->whereRaw($rule[4]);
            }
            $this->add($found, $query->count(), $one, $many);
        }

        return $found;
    }

    /** Why it may not be deleted, in words the person can act on; null when it may. */
    public function refusal(Model $record): ?string
    {
        $found = $this->holds($record);
        if ($found === []) {
            return null;
        }

        $list = array_map(fn ($f) => number_format($f[0]) . ' ' . $f[1], $found);
        if (count($list) > 4) {
            $list = array_merge(array_slice($list, 0, 3), [__('more')]);
        }
        $last = array_pop($list);
        $list = $list === [] ? $last : implode(', ', $list) . ' ' . __('and') . ' ' . $last;

        return __('“:name” was not deleted: it has :list, and they would be lost with it.', [
            'name' => $this->nameOf($record),
            'list' => $list,
        ]) . ' ' . $this->instead($record);
    }

    /** What to do instead of deleting. */
    protected function instead(Model $record): string
    {
        if ($record instanceof Models\Student) {
            return __('To stop using the record, give the student a status such as Withdrawn and switch the login off. For a record made by mistake, cancel its unpaid fees first.');
        }
        if ($record instanceof User) {
            return __('Switch the account off instead: the person can no longer sign in, and the history stays.');
        }
        if (array_key_exists('status', $record->getAttributes()) && !in_array(get_class($record), [Models\Assignment::class, Models\ExamRoutine::class, Models\ClassRoutine::class, Models\Book::class, Models\Item::class], true)) {
            return __('Edit it and set it to Inactive instead: it is no longer offered, and the history stays.');
        }

        return __('Move or remove those first if it really has to go.');
    }

    protected function nameOf(Model $record): string
    {
        if ($record instanceof Models\Student || $record instanceof User) {
            return trim($record->first_name . ' ' . $record->last_name);
        }
        if ($record instanceof Models\ExamRoutine || $record instanceof Models\ClassRoutine) {
            return trim((string) optional($record->subject)->title) ?: __('This entry');
        }
        $title = trim((string) ($record->title ?? $record->name ?? ''));

        return trim(($record->code ?? '') . ' ' . $title) ?: '#' . $record->getKey();
    }

    /** A student record made by mistake can go; one with marks, money or attendance stays. */
    protected function studentHolds(Models\Student $student): array
    {
        $found = [];
        $id = $student->id;
        $enrolments = DB::table('student_enrolls')->where('student_id', $id)->pluck('id')->all();
        $in = fn (string $table) => DB::table($table)->whereIn('student_enroll_id', $enrolments);
        $own = fn (string $table) => DB::table($table)->where('student_id', $id);

        $this->add($found, $own('payment_receipts')->count() + $own('installment_payment_receipts')->count() + $own('multi_payments')->count(), 'payment receipt', 'payment receipts');
        $this->add($found, $in('fees')->where('paid_amount', '>', 0)->count(), 'fee with money paid on it', 'fees with money paid on them');
        $this->add($found, $in('fees')->whereNotIn('status', [1, 2, 3])->where('paid_amount', '<=', 0)->where('fee_amount', '>', 0)->count(), 'unpaid fee', 'unpaid fees');
        $this->add($found, $in('subject_markings')->count(), 'mark', 'marks');
        $this->add($found, $in('exams')->count(), 'exam entry', 'exam entries');
        $this->add($found, $in('student_attendances')->count() + $in('student_class_attendances')->count(), 'attendance record', 'attendance records');
        $this->add($found, $own('student_credits')->count(), 'credit', 'credits');
        $this->add($found, $own('payment_plans')->count(), 'payment plan', 'payment plans');
        $this->add($found, $in('platform_fee_payments')->count() + $own('fapshi_transactions')->count(), 'online payment', 'online payments');
        $this->add($found, $in('resit_requests')->count(), 'resit request', 'resit requests');
        $this->add($found, $own('transcript_records')->count(), 'transcript record', 'transcript records');
        $this->add($found, $own('student_graduations')->count(), 'graduation', 'graduations');
        $this->add($found, $own('certificates')->count(), 'certificate issued', 'certificates issued');
        $this->add($found, $own('transfer_credits')->count() + $own('transfer_creadits')->count(), 'transferred credit', 'transferred credits');
        $this->add($found, $own('senate_student_decisions')->count(), 'senate decision', 'senate decisions');
        $this->add($found, $this->libraryLoans(Models\Student::class, $id), 'library loan', 'library loans');
        $this->add($found, DB::table('equipment_loans')->where('borrower_type', 'student')->where('borrower_id', $id)->count(), 'equipment loan', 'equipment loans');
        $this->add($found, DB::table('supply_movements')->where('kind', 'issue')->where('to_type', 'student')->where('to_id', $id)->count(), 'supply received', 'supplies received');
        $this->add($found, DB::table('shop_sales')->where('buyer_type', 'student')->where('buyer_id', $id)->count(), 'shop receipt', 'shop receipts');
        $this->add($found, DB::table('shop_sheets')->where('holder_type', 'student')->where('holder_id', $id)->count(), 'sheet of items taken to sell', 'sheets of items taken to sell');
        $this->add($found, DB::table('clearances')->where('person_type', 'student')->where('person_id', $id)->count(), 'clearance', 'clearances');

        return $found;
    }

    /** Somebody who taught, was paid or did anything here stays on the books. */
    protected function staffHolds(User $user): array
    {
        $found = [];
        $id = $user->id;
        $rows = [
            ['payrolls', 'user_id', 'payslip', 'payslips'],
            ['staff_loans', 'user_id', 'advance or loan', 'advances or loans'],
            ['staff_hourly_attendances', 'user_id', 'hour record', 'hour records'],
            ['staff_attendances', 'user_id', 'attendance record', 'attendance records'],
            ['leaves', 'user_id', 'leave request', 'leave requests'],
            ['class_routines', 'teacher_id', 'class on the timetable', 'classes on the timetable'],
            ['class_sessions', 'teacher_id', 'class held', 'classes held'],
            ['assignments', 'assign_by', 'assignment', 'assignments'],
            ['subject_marking_publish_logs', 'performed_by', 'result publication', 'result publications'],
            ['transaction_mappings', 'mapped_by', 'ledger link', 'ledger links'],
            ['journal_entries', 'created_by', 'ledger entry', 'ledger entries'],
            ['item_issues', 'user_id', 'item given out', 'items given out'],
            ['shop_tills', 'seller_id', 'shop till', 'shop tills'],
        ];
        foreach ($rows as [$table, $column, $one, $many]) {
            $this->add($found, DB::table($table)->where($column, $id)->count(), $one, $many);
        }
        $this->add($found, $this->libraryLoans(User::class, $id), 'library loan', 'library loans');
        $this->add($found, DB::table('equipment_items')->where('keeper_id', $id)->whereNull('deleted_at')->count() + DB::table('equipment_places')->where('keeper_id', $id)->count(), 'room or item to answer for', 'rooms or items to answer for');
        $this->add($found, DB::table('equipment_loans')->where('borrower_type', 'staff')->where('borrower_id', $id)->count(), 'equipment loan', 'equipment loans');
        $this->add($found, DB::table('supply_movements')->where('to_type', 'staff')->where('to_id', $id)->count() + DB::table('supply_requests')->where('asked_by', $id)->count(), 'supplies request or issue', 'supplies requests or issues');
        $this->add($found, DB::table('shop_sales')->where('buyer_type', 'staff')->where('buyer_id', $id)->count(), 'shop receipt', 'shop receipts');
        $this->add($found, DB::table('shop_sheets')->where(fn ($q) => $q->where('given_by', $id)->orWhere(fn ($w) => $w->where('holder_type', 'staff')->where('holder_id', $id)))->count(), 'sheet of items given out to sell', 'sheets of items given out to sell');
        $this->add($found, DB::table('clearances')->where(fn ($q) => $q->where('given_by', $id)->orWhere(fn ($w) => $w->where('person_type', 'staff')->where('person_id', $id)))->count(), 'clearance', 'clearances');
        $this->add($found, DB::table('equipment_checks')->where('counted_by', $id)->orWhere('decided_by', $id)->count(), 'room check', 'room checks');
        // Everything else a person did (marks typed, receipts taken) names them here.
        $this->add($found, DB::table('audit_logs')->where('user_id', $id)->where('user_type', User::class)->count(), 'recorded action', 'recorded actions');

        return $found;
    }

    protected function libraryLoans(string $type, int $id): int
    {
        return DB::table('issue_returns')->whereIn('member_id', DB::table('library_members')
            ->where('memberable_type', $type)->where('memberable_id', $id)->select('id'))->count();
    }

    protected function add(array &$found, int $count, string $one, string $many): void
    {
        if ($count > 0) {
            // the language file has some of these words with a capital, for column headings
            $found[] = [$count, mb_strtolower(__($count === 1 ? $one : $many))];
        }
    }
}
