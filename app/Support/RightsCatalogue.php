<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/**
 * Every right in the system, arranged the way the school works.
 *
 * The permissions table grew one feature at a time: 806 rows in 177 groups,
 * several of them split across two groups, some stored twice under nearly the
 * same name, some with no title. The table is left alone, since the whole
 * program asks for those names. This only says where each one is shown and
 * what it is called on the Roles and permissions screens.
 *
 * An area holds items. An item has four columns, See, Add, Change and Delete,
 * filled from the permissions of its stems (student-view, student-create...),
 * and "also" for what does not fit a column. One tick can stand for several
 * permissions when they only make sense together.
 *
 * Adding a permission to the program: give it a place here. One that has none
 * is not lost, it is shown under "New rights" until somebody does, and
 * scripts/rights_catalogue_test.php names it.
 */
class RightsCatalogue
{
    public const COLUMNS = ['see' => 'See', 'add' => 'Add', 'change' => 'Change', 'delete' => 'Delete'];

    /** How a permission's last word decides its column. */
    private const COLUMN_OF = [
        'view' => 'see', 'index' => 'see', 'list' => 'see', 'show' => 'see',
        'create' => 'add', 'store' => 'add',
        'edit' => 'change', 'update' => 'change',
        'delete' => 'delete', 'destroy' => 'delete',
    ];

    /**
     * Rights that no page asks for. They stay on the roles that have them, and
     * are kept out of the way. The test checks that this is still true.
     */
    public const UNUSED = [
        'form-a2-setting-edit', 'form-a3-setting-edit', 'form-a2-access-edit',
        'security-users-manage', 'security-logs-export', 'security-blocked-ips-manage', 'security-whitelist-manage',
        'security-settings-edit', 'security-audit-view', 'security-audit-export', 'security-login-history-view',
        'security-active-sessions-view', 'security-active-sessions-terminate', 'security-failed-logins-view',
        'security-ip-whitelist-view', 'security-ip-whitelist-manage',
        'class-session-list', 'class-session-start', 'class-session-end', 'class-session-logbook',
        'class-session-attendance', 'class-session-messages', 'class-session-delegate',
        'attendance-setting-list', 'student-attendance-create', 'bank-reconciliation-approve', 'bank-reconciliation-view',
        // The old Inventory pages, replaced by Supplies.
        'item-view', 'item-create', 'item-edit', 'item-delete', 'item-stock-view', 'item-stock-create',
        'item-stock-edit', 'item-stock-delete', 'item-store-view', 'item-store-create', 'item-store-edit', 'item-store-delete',
        'item-category-view', 'item-category-create', 'item-category-edit', 'item-category-delete', 'item-issue-view', 'item-issue-create',
        'item-issue-edit', 'item-issue-delete', 'item-issue-action', 'report-inventory',
        'View Class Hub engagement reports and statistics', 'Export Class Hub report data to CSV/Excel',
    ];

    /**
     * area => [label, icon, items]; item => [label, stems, also].
     *
     * @return array<string, array{0: string, 1: string, 2: array<int, array>}>
     */
    private static function layout(): array
    {
        return [
            'admissions' => ['Admissions', 'fas fa-door-open', [
                ['Applications', 'application', [
                    'application-create' => 'Admit an applicant as a student',
                    'application-approve-receipt' => 'Approve: application received',
                    'application-approve-documents' => 'Approve: documents verified',
                    'application-approve-board' => 'Approve: admissions board decision',
                    'application-approve-final' => 'Approve: final approval',
                ]],
                ['Applicants’ accounts', 'applicant', [
                    'applicant-password-change' => 'Change an applicant’s password',
                    'applicant-impersonate' => 'Sign in as an applicant',
                ]],
                ['Application fees', 'admission-fees-report', [
                    'admission-fees-report-walk-in' => 'Record a walk-in payment',
                    'admission-fee-config-view' => 'Set the fee',
                ]],
                ['Online application form', '', ['application-setting-view' => 'Change its settings']],
                ['Transfers in', 'student-transfer-in', []],
                ['Transfers out', 'student-transfer-out', []],
                ['Student status types', 'status-type', []],
                ['Moving old records in', 'data-migration', [
                    'data-migration-import' => 'Import the data',
                    'data-migration-verify' => 'Verify the results',
                    'data-migration-activate' => 'Open the students’ logins',
                    'data-migration-reconcile' => 'Reconcile and sign off',
                ]],
            ]],

            'students' => ['Students', 'fas fa-user-graduate', [
                ['Student records', 'student', [
                    'student-import' => 'Import from a file',
                    'student-card' => 'Print ID cards',
                    'student-password-print' => 'Print passwords',
                    'student-password-change' => 'Change passwords',
                ]],
                ['Enrolment', '', [
                    'student-enroll-single' => 'Enrol one student',
                    'student-enroll-group' => 'Enrol a group',
                    'student-enroll-adddrop' => 'Add or drop courses',
                    'student-enroll-resit' => 'Enrol for resits',
                    'student-enroll-programme-change' => 'Change a student’s programme',
                    'student-enroll-complete' => 'Graduate students',
                    'student-enroll-alumni' => 'See the alumni list',
                    'max-credit-config-view' => 'Set the credit limit',
                ]],
                ['Student leave requests', 'student-leave-manage', []],
                ['Notes on students', 'student-note', []],
                ['Form A2', 'student-form-a2', [
                    'form-a2-setting-view' => 'Change the form',
                    'form-a2-access-view' => 'Open or close it for students',
                ]],
                ['Form A3', 'student-form-a3', ['form-a3-setting-view' => 'Change the form']],
                ['HND exam codes', 'student-exam-code', ['student-exam-code-manage' => 'Record the codes']],
                ['Catholic students', 'catholic-student', []],
                ['Student archive', 'student-archive', ['student-archive-password-change' => 'Change an archived student’s password']],
                ['Student ID card design', '', ['id-card-setting-view' => 'Change the design']],
            ]],

            'classes' => ['Classes and attendance', 'fas fa-chalkboard-teacher', [
                ['Course attendance', '', [
                    'student-attendance-action' => 'Take attendance',
                    'student-attendance-import' => 'Import from a file',
                    'student-attendance-report' => 'See the reports',
                ]],
                ['Class sessions and logbook', 'class-session', []],
                ['Class Hub reports', 'class-hub-reports', ['class-hub-reports-export' => 'Export']],
                ['Class kiosk settings', 'attendance-setting', []],
                ['Class timetable', 'class-routine', [
                    'class-routine-create' => 'Add, change and remove classes',
                    'class-routine-teacher' => 'See lecturers’ timetables',
                    'class-routine-print' => 'Print',
                ]],
                ['Exam timetable', 'exam-routine', ['exam-routine-print' => 'Print']],
                ['Printed timetables', '', [
                    'routine-setting-class' => 'Class timetable design',
                    'routine-setting-exam' => 'Exam timetable design',
                ]],
                ['Assignments', 'assignment', ['assignment-marking' => 'Enter marks']],
                ['Study materials', 'content', []],
                ['Study material types', 'content-type', []],
            ]],

            'academic' => ['Academic setup', 'fas fa-university', [
                ['Academic health report', 'academic-health', []],
                ['Sectors', 'sector', []],
                ['Faculties', 'faculty', []],
                ['Academic departments', 'academic-department', []],
                ['Degree types', 'degree-type', []],
                ['Programmes', 'program', []],
                ['Batches', 'batch', []],
                ['Academic years', 'session', []],
                ['Semesters', 'semester', []],
                ['Sections', 'section', []],
                ['Class rooms', 'class-room', []],
                ['Courses', 'subject', ['subject-import' => 'Import from a file']],
                ['Course groups', 'course-group', []],
                ['Courses of each semester', 'enroll-subject', []],
                ['Letterhead', 'letterhead', []],
            ]],

            'exams' => ['Examinations and results', 'fas fa-pen-nib', [
                ['Course marks', '', [
                    'subject-marking' => 'Enter marks',
                    'subject-marking-submit' => 'Submit for checking',
                    'subject-marking-check' => 'Check',
                    'subject-marking-approve' => 'Approve',
                    'subject-marking-publish' => 'Publish',
                    'subject-marking-unpublish' => 'Unpublish one student’s result',
                    'subject-marking-direct-edit' => 'Correct marks directly',
                    'subject-marking-unlock' => 'Unlock marks and attendance',
                    'subject-result' => 'See course results',
                ]],
                ['Exam marks', '', [
                    'exam-marking' => 'Enter marks',
                    'exam-result' => 'See exam results',
                ]],
                ['Exam attendance', '', [
                    'exam-attendance' => 'Record who wrote',
                    'exam-import' => 'Import from a file',
                    'exam-attendance-bypass' => 'Let a student write in spite of absences',
                ]],
                ['Marks deadlines', '', ['marks-deadline-manage' => 'Set dates and give extra time']],
                ['Exam publishing', 'exam-publishing', [
                    'exam-publishing-submit' => 'Submit',
                    'exam-publishing-check' => 'Check',
                    'exam-publishing-approve' => 'Approve',
                    'exam-publishing-publish' => 'Publish',
                ]],
                ['Senate deliberation', 'senate-deliberation', ['senate-deliberation-export' => 'Export']],
                ['Results summary', 'results-summary', ['results-summary-export' => 'Export']],
                ['Resit requests', 'resit-request', [
                    'resit-request-transition' => 'Move requests to the next step',
                    'resit-request-finance' => 'Finance review',
                    'resit-request-approve' => 'Academic approval',
                    'resit-request-schedule' => 'Schedule',
                    'resit-request-reject' => 'Reject',
                ]],
                ['Grading systems', 'grade', []],
                ['Exam types', 'exam-type', []],
                ['Mark distribution', '', ['result-contribution-view' => 'Change the weights']],
                ['Admit cards', 'admit-card', [
                    'admit-card-print' => 'Print',
                    'admit-card-download' => 'Download',
                    'admit-setting-view' => 'Change the design',
                ]],
                ['Transcripts', 'marksheet', [
                    'marksheet-print' => 'Print',
                    'marksheet-download' => 'Download',
                    'marksheet-setting-view' => 'Change the design',
                ]],
                ['Certificates', 'certificate', [
                    'certificate-print' => 'Print',
                    'certificate-download' => 'Download',
                ]],
                ['Certificate templates', 'certificate-template', []],
            ]],

            'fees' => ['Student fees', 'fas fa-money-bill-wave', [
                ['Fees and payments', '', [
                    'fees-student-due' => 'See fees due',
                    'fees-student-report' => 'See the fees report and student credits',
                    'fees-student-quick-received' => 'Receive a payment (Quick Received), use and refund credits',
                    'fees-student-action' => 'Receive, undo or cancel on the fees lists',
                    'fees-student-quick-assign' => 'Charge one student (Quick Assign)',
                    'fees-student-print' => 'Print receipts',
                ]],
                ['Receipts sent by students', '', ['payment-receipt-verify' => 'Check and approve']],
                ['Fees charged to groups', 'fees-master', ['fees-master-create' => 'Charge a group']],
                ['History of fees charged', 'fee-assignments-history', ['fee-assignments-history-transfer' => 'Transfer to another student']],
                ['Programme fees per semester', 'program-semester-fee', []],
                ['Payment plans', 'payment-plan', [
                    'payment-plan.approve' => 'Approve',
                    'payment-plan.pay' => 'Receive an instalment',
                    'payment-plan.reverse' => 'Reverse a payment',
                    'payment-plan.cancel' => 'Cancel a plan',
                ]],
                ['Fee types', 'fees-category', []],
                ['Discounts', 'fees-discount', []],
                ['Fines', 'fees-fine', []],
                ['Second instalment catch-up', 'second-instalment-catchup', ['second-instalment-catchup-apply' => 'Raise the missing fees']],
                ['Credit audit', 'fee-credit-audit', ['fee-credit-audit-correct' => 'Correct credits and the ledger']],
                ['Platform fee', 'platform-fee', [
                    'platform-fee-action' => 'Change settings, approve and exempt',
                    'platform-fee-delete' => 'Remove an exemption',
                ]],
                ['Receipt design', '', ['fees-receipt-view' => 'Change the design']],
            ]],

            'accounts' => ['Income, expenses and budgets', 'fas fa-wallet', [
                ['Income', 'income', []],
                ['Income categories', 'income-category', []],
                ['Expenses', 'expense', []],
                ['Expense categories', 'expense-category', []],
                ['Income and expense overview', 'outcome', []],
                ['Daybook', 'daybook', []],
                ['Supplier bills', 'supplier-bill', [
                    'supplier-bill-approve' => 'Approve',
                    'supplier-bill-void' => 'Void',
                ]],
                ['Supplier payments', 'supplier-payment', ['supplier-payment-void' => 'Void']],
                ['Cash and bank accounts', 'payment-account', [
                    'payment-account-book' => 'See an account’s book',
                    'payment-account-deposit' => 'Deposit',
                    'payment-account-withdraw' => 'Withdraw',
                ]],
                ['Cash and bank transactions', 'payment-account-transaction', []],
                ['Transfers between accounts', 'payment-account-transfer', []],
                ['Cash and bank reports', 'payment-account-report', [
                    'payment-account-report-cashflow' => 'Cash flow',
                    'payment-account-report-statement' => 'See payments not linked to an account, and link them',
                    'payment-account-report-summary' => 'Summary',
                    'payment-account-report-export' => 'Export',
                ]],
                ['Budgets', 'budget', [
                    'budget-approve' => 'Approve',
                    'budget-activate' => 'Activate',
                    'budget-close' => 'Close',
                    'budget-cancel' => 'Cancel',
                ]],
                ['Budget allocations', 'budget-allocation', []],
                ['Budget lines', 'budget-line', []],
                ['Budget reports', '', [
                    'budget-report-performance' => 'Performance',
                    'budget-report-variance' => 'Variance',
                    'budget-report-department' => 'By department',
                    'budget-report-cashflow' => 'Cash flow projection',
                ]],
            ]],

            'ledger' => ['Accounting (OHADA)', 'fas fa-book', [
                ['Chart of accounts', 'chart-of-accounts', ['chart-of-accounts-activate' => 'Switch an account on or off']],
                ['Journal entries', 'journal-entry', [
                    'journal-entry-post' => 'Post',
                    'journal-entry-unpost' => 'Unpost',
                    'journal-entry-reverse' => 'Reverse',
                ]],
                ['Recurring entries', 'recurring-entry recurring-entries', [
                    'recurring-entry-process recurring-entries-process' => 'Run them',
                ]],
                ['General ledger', 'general-ledger', ['general-ledger-export' => 'Export']],
                ['Trial balance', 'trial-balance', ['trial-balance-export' => 'Export']],
                ['Balance sheet', 'balance-sheet', ['balance-sheet-export' => 'Export']],
                ['Income statement', 'income-statement', ['income-statement-export' => 'Export']],
                ['Cash flow statement', 'cash-flow', ['cash-flow-export' => 'Export']],
                ['Other accounting reports', 'accounting-report', [
                    'accounting-report-receivables' => 'Receivables in the menu',
                    'accounting-report-payables' => 'Payables in the menu',
                    'accounting-report-student-fee' => 'Student fees in the menu',
                    'accounting-report-cashflow' => 'Cash flow in the menu',
                    'accounting-report-budget' => 'Budget against actual in the menu',
                ]],
                ['Bank reconciliation', 'bank-reconciliation', ['bank-reconciliation-complete' => 'Complete']],
                ['Fixed assets', 'fixed-asset fixed-assets', [
                    'fixed-asset-depreciation' => 'Run depreciation',
                    'fixed-asset-dispose' => 'Dispose of an asset',
                ]],
                ['Fixed asset categories', 'fixed-asset-category', []],
                ['Tax remittance', 'tax-remittance', ['tax-remittance-void' => 'Void']],
                ['Fiscal years', 'accounting-period', [
                    'accounting-period-close' => 'Close',
                    'accounting-period-reopen' => 'Reopen',
                ]],
                ['Year-end closing', 'year-end-closing', [
                    'year-end-closing-approve' => 'Approve',
                    'year-end-closing-process' => 'Carry out',
                    'year-end-closing-reverse' => 'Reverse',
                ]],
                ['Posting rules', 'transaction-mapping', [
                    'transaction-mapping-settings' => 'Change the rules',
                    'transaction-mapping-manage' => 'Change one transaction',
                    'transaction-mapping-remap' => 'Apply the rules again',
                ]],
                ['EdutrustPay', 'edutrustpay', ['edutrustpay-test' => 'Test the connection']],
            ]],

            'staff' => ['Staff and payroll', 'fas fa-users', [
                ['Staff records', 'user', [
                    'user-import' => 'Import from a file',
                    'user-password-print' => 'Print passwords',
                    'user-password-change' => 'Change passwords',
                    'staff-view' => 'ID card shortcut on the dashboard',
                ]],
                ['Courses and duties of staff', 'staff-assignment', []],
                ['Payroll', 'payroll', [
                    'payroll-action' => 'Prepare and pay',
                    'payroll-approve' => 'Approve',
                    'payroll-report' => 'See the reports',
                    'payroll-print' => 'Print pay slips',
                    'payroll-setting' => 'Change payroll settings',
                ]],
                ['Loans and advances', 'staff-loan', ['staff-loan-action' => 'Give and change loans']],
                ['Allowance types', 'allowance-type', []],
                ['Deduction types', 'deduction-type', []],
                ['Tax settings', 'tax-setting', []],
                ['Pay slip design', '', ['pay-slip-setting-view' => 'Change the design']],
                ['Daily attendance', '', [
                    'staff-daily-attendance-action' => 'Record attendance',
                    'staff-daily-attendance-report' => 'See the report',
                ]],
                ['Hourly attendance', '', [
                    'staff-hourly-attendance-action' => 'Record hours',
                    'staff-hourly-attendance-report' => 'See the report',
                ]],
                ['Own leave requests', 'staff-leave', []],
                ['Everybody’s leave requests', 'staff-leave-manage', []],
                ['Leave types', 'leave-type', []],
                ['Notes on staff', 'staff-note', []],
                ['Departments', 'department', []],
                ['Designations', 'designation', []],
                ['Work shifts', 'work-shift-type', []],
                ['Staff ID cards', 'staff-id-card', [
                    'staff-id-card-setting-view' => 'See the design',
                    'staff-id-card-setting-edit' => 'Change the design',
                ]],
            ]],

            'messages' => ['Messages and notices', 'fas fa-envelope', [
                ['Mailbox', '', [
                    'mailbox-broadcast' => 'Write to groups',
                    'mailbox-office' => 'Manage the offices',
                ]],
                ['Emails', 'email-notify', ['email-notify-create' => 'Send']],
                ['SMS', 'sms-notify', ['sms-notify-create' => 'Send']],
                ['WhatsApp', 'whatsapp', ['whatsapp-send' => 'Let lists go, answer replies', 'whatsapp-setting' => 'Connect and set up']],
                ['Notices', 'notice', []],
                ['Notice categories', 'notice-category', []],
                ['Events', 'event', ['event-calendar' => 'See the calendar']],
            ]],

            'library' => ['Library', 'fas fa-book-reader', [
                ['Lending', 'book-issue', ['book-issue-action' => 'Lend and take back']],
                ['Books', 'book', [
                    'book-import' => 'Import from a file',
                    'book-print' => 'Print labels',
                ]],
                ['Book requests', 'book-request', []],
                ['Book categories', 'book-category', []],
                ['Library members', 'library-member', ['library-member-card' => 'Print cards']],
                ['Library card design', '', ['library-card-setting-view' => 'Change the design']],
                ['E-library', 'e-library', []],
            ]],

            'campus' => ['Campus services', 'fas fa-building', [
                ['Stores and property', 'equipment', [
                    'equipment-desk' => 'Lend and take back',
                    'equipment-manage' => 'Manage property, rooms, repairs and desks',
                ]],
                ['Supplies', 'supply', [
                    'supply-request' => 'Ask for supplies',
                    'supply-store' => 'Keep the store: receive, give out, move, count',
                    'supply-approve' => 'Approve requests and counts, throw away',
                ]],
                ['School shop', 'shop', [
                    'shop-sell' => 'Sell, take money, give items out for events',
                    'shop-manage' => 'Items, prices, late returns, damaged and missing items of events, see all sales',
                    'shop-cash' => 'Receive the money of a closed till',
                ]],
                ['Clearance', 'clearance', [
                    'clearance-give' => 'Give clearance to somebody with nothing left',
                    'clearance-manage' => 'Clear somebody with things still open, cancel a clearance',
                ]],
                ['Suppliers', 'item-supplier', []],
                ['Hostels', 'hostel', []],
                ['Hostel rooms', 'hostel-room', []],
                ['Hostel room types', 'room-type', []],
                ['Hostel members', 'hostel-member', ['hostel-member-create' => 'Add, change and remove']],
                ['Vehicles', 'transport-vehicle', []],
                ['Transport routes', 'transport-route', []],
                ['Transport members', 'transport-member', ['transport-member-create' => 'Add, change and remove']],
            ]],

            'frontdesk' => ['Front desk', 'fas fa-concierge-bell', [
                ['Visitors', 'visitor', ['visitor-print' => 'Print passes']],
                ['Visit purposes', 'visit-purpose', []],
                ['Visitor pass design', '', ['visitor-token-setting-view' => 'Change the design']],
                ['Phone calls', 'phone-log', []],
                ['Enquiries', 'enquiry', []],
                ['Enquiry sources', 'enquiry-source', []],
                ['Enquiry references', 'enquiry-reference', []],
                ['Complaints', 'complain', []],
                ['Complaint types', 'complain-type', []],
                ['Complaint sources', 'complain-source', []],
                ['Post in and out', 'postal-exchange', []],
                ['Post types', 'postal-type', []],
                ['Meetings', 'meeting', []],
                ['Meeting types', 'meeting-type', []],
            ]],

            'reports' => ['Reports', 'fas fa-chart-bar', [
                ['On students', '', [
                    'report-student-progress' => 'Student progress',
                    'report-subject-students' => 'Students of a course',
                    'report-student-attendance' => 'Student attendance',
                    'report-subject-attendance' => 'Course attendance',
                ]],
                ['On money', '', [
                    'report-collected-fees' => 'Collected fees',
                    'report-student-fees' => 'Student fees',
                    'partial-payment-report-view' => 'Partial payments',
                    'report-income' => 'Total income',
                    'report-expense' => 'Total expense',
                ]],
                ['On staff', '', [
                    'report-salary-paid' => 'Salaries paid',
                    'report-staff-leaves' => 'Staff leave',
                ]],
                ['On services', '', [
                    'report-library' => 'Library history',
                    'report-book-return' => 'Books due back',
                    'report-hostel' => 'Hostel members',
                    'report-transport' => 'Transport members',
                ]],
            ]],

            'website' => ['Website', 'fas fa-globe', [
                ['Fixed parts of the site', '', [
                    'topbar-setting-view' => 'Contact details',
                    'social-setting-view' => 'Social links',
                    'about-us-view' => 'About us',
                    'call-to-action-view' => 'Call to action',
                ]],
                ['Home page slides', 'slider', []],
                ['Welcome message', 'welcome-message', []],
                ['Features', 'feature', []],
                ['Courses on the site', 'course', []],
                ['Events on the site', 'web-event', []],
                ['News', 'news', []],
                ['Announcements', 'announcement', []],
                ['Questions and answers', 'faq', []],
                ['Gallery', 'gallery', []],
                ['Testimonials', 'testimonial', []],
                ['Footer pages', 'page', []],
                ['Projects', 'project', []],
                ['Leadership team', 'leadership-team', []],
                ['Accreditation', 'accreditation', []],
                ['History', 'history-timeline', []],
                ['Support services', 'support-service', []],
                ['Admission dates', 'admission-date', []],
                ['Admissions page', 'admissions-page', []],
                ['Campus life', 'campus-life', []],
                ['Downloads', 'resource', []],
                ['Pop-up windows', 'dynamic-popup', []],
            ]],

            'settings' => ['Settings and security', 'fas fa-cog', [
                ['Own account', 'profile', ['profile-account' => 'Change own email and password']],
                ['Dashboard', '', [
                    'dashboard-view' => 'Dashboard in the menu',
                    'report-view' => 'Reports shortcut',
                    'transcript-view' => 'Transcripts shortcut',
                    'issue-return-create issue-return-view' => 'Library shortcuts',
                ]],
                ['Roles and permissions', 'role', []],
                ['School settings', '', [
                    'setting-view' => 'General',
                    'setting-mail' => 'Outgoing email',
                    'setting-sms' => 'SMS',
                    'setting-payment' => 'Card payments',
                    'payment-gateway-manage' => 'Mobile money',
                    'schedule-setting-view' => 'Automatic reminders',
                    'student-panel-view' => 'What students see in their portal',
                ]],
                ['Fields on the forms', '', [
                    'field-staff' => 'Staff form',
                    'field-student' => 'Student form',
                    'field-application' => 'Application form',
                ]],
                ['Activity bubble', 'activity-setting', []],
                ['Languages', 'language', []],
                ['Translations', 'translations', []],
                ['Regions', 'province', []],
                ['Towns', 'district', []],
                ['Religions', 'religion', []],
                ['Audit trail', 'audit-log', ['audit-log-export' => 'Export']],
                ['Security pages', 'security', ['security-manage' => 'Block and unblock people and addresses, two-step sign-in', 'security-settings' => 'Change the security settings']],
                ['Security entries in the menu', '', [
                    'security-dashboard-view' => 'Dashboard',
                    'security-users-view' => 'User management',
                    'security-logs-view' => 'Security logs',
                    'security-blocked-ips-view' => 'Blocked addresses',
                    'security-whitelist-view' => 'Allowed addresses',
                    'security-settings-view' => 'Settings',
                ]],
            ]],
        ];
    }

    /**
     * The areas with their permissions resolved.
     *
     * Each cell and each "also" holds permission ids; a tick gives them all.
     *
     * @return Collection<int, array{key: string, label: string, icon: string, items: array, ids: array<int>}>
     */
    public static function areas(): Collection
    {
        $byName = Permission::orderBy('id')->get(['id', 'name', 'title'])->keyBy('name');
        $left = $byName->all();
        $take = function (string $name) use (&$left) {
            if (!isset($left[$name])) {
                return null;
            }
            $id = (int) $left[$name]->id;
            unset($left[$name]);

            return $id;
        };

        $areas = collect();
        foreach (self::layout() as $key => [$label, $icon, $rows]) {
            $items = [];
            foreach ($rows as [$name, $stems, $also]) {
                $item = ['label' => __($name), 'cells' => [], 'also' => []];
                foreach ($also as $permissions => $what) {
                    if ($ids = array_values(array_filter(array_map($take, explode(' ', $permissions))))) {
                        $item['also'][] = ['label' => __($what), 'ids' => $ids];
                    }
                }
                foreach (array_filter(explode(' ', $stems)) as $stem) {
                    foreach (self::COLUMN_OF as $word => $column) {
                        foreach (['-', '.'] as $joint) {
                            if (in_array($stem . $joint . $word, self::UNUSED, true)) {
                                continue;
                            }
                            if ($id = $take($stem . $joint . $word)) {
                                $item['cells'][$column][] = $id;
                            }
                        }
                    }
                }
                if ($item['cells'] || $item['also']) {
                    $items[] = $item;
                }
            }
            $areas->push(['key' => $key, 'label' => __($label), 'icon' => $icon, 'items' => $items]);
        }

        $unused = array_values(array_filter(array_map($take, self::UNUSED)));

        // A right added to the program and not given a place above.
        if ($left) {
            $areas->push(['key' => 'new', 'label' => __('New rights'), 'icon' => 'fas fa-star', 'items' => [[
                'label' => __('Not placed yet'),
                'cells' => [],
                'also' => array_values(array_map(fn ($p) => ['label' => self::named($p), 'ids' => [(int) $p->id]], $left)),
            ]]]);
        }

        return $areas->filter(fn ($a) => $a['items'])->map(function ($area) {
            $area['ids'] = collect($area['items'])
                ->flatMap(fn ($i) => array_merge(...array_values($i['cells']), ...array_column($i['also'], 'ids')))
                ->values()->all();

            return $area;
        })->values();
    }

    /** Ids of the rights no page asks for. @return array<int> */
    public static function unusedIds(): array
    {
        return Permission::whereIn('name', self::UNUSED)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * What a permission is called, by its id: "Student records: Delete".
     *
     * @return array<int, array{area: string, label: string}>
     */
    public static function names(): array
    {
        $names = [];
        foreach (self::areas() as $area) {
            foreach ($area['items'] as $item) {
                foreach ($item['cells'] as $column => $ids) {
                    foreach ($ids as $id) {
                        $names[$id] = ['area' => $area['label'], 'label' => $item['label'] . ': ' . __(self::COLUMNS[$column])];
                    }
                }
                foreach ($item['also'] as $also) {
                    foreach ($also['ids'] as $id) {
                        $names[$id] = ['area' => $area['label'], 'label' => $item['label'] . ': ' . $also['label']];
                    }
                }
            }
        }

        return $names;
    }

    /** A readable name for a permission nobody named. */
    private static function named($permission): string
    {
        $words = Str::ucfirst(str_replace(['-', '.', '_'], ' ', $permission->name));

        return $permission->title && !in_array($permission->title, ['View', 'Create', 'Edit', 'Delete', 'Action', 'Manage', 'Setting'], true)
            ? $permission->title
            : $words;
    }
}
