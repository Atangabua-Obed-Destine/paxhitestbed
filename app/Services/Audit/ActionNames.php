<?php

namespace App\Services\Audit;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * What a person did, in words, from the page's internal name: "Fees: payment
 * received". The commonest actions have a sentence of their own; the others are
 * put together from the name of the screen and what was done there, so a new
 * page reads well without being listed here.
 */
class ActionNames
{
    private const SENTENCES = [
        'admin.fees-student.pay' => 'Fee payment received',
        'admin.fees-student.unpay' => 'Fee payment undone',
        'admin.fees-student.cancel' => 'Fee cancelled',
        'admin.fees-student.quick.assign.store' => 'Fee charged to one student',
        'admin.fees-student.quick.received.store' => 'Fee payment received (Quick Received)',
        'admin.fees-master.store' => 'Fee charged to a group',
        'admin.payment-verification.approve' => 'Uploaded receipt approved',
        'admin.payment-verification.reject' => 'Uploaded receipt refused',
        'admin.payment-verification.reverse' => 'Approved receipt taken back',
        'admin.activity.task.receipt.approve' => 'Uploaded receipt approved',
        'admin.activity.task.receipt.reject' => 'Uploaded receipt refused',
        'admin.activity.task.payment.save' => 'Fee payment received (from the bubble)',
        'admin.payment-plan.process-payment' => 'Instalment received',
        'admin.payment-plan.reverse' => 'Instalment payment taken back',
        'admin.payroll.pay' => 'Salary paid',
        'admin.payroll.unpay' => 'Salary payment undone',
        'admin.payroll.approve' => 'Payroll approved',
        'admin.payroll.bulk' => 'Payroll: several at once',
        'admin.payroll.store' => 'Payroll saved',
        'admin.payroll.email' => 'Payslip sent by e-mail',
        'admin.journal-entries.post' => 'Journal entry posted',
        'admin.journal-entries.unpost' => 'Journal entry unposted',
        'admin.journal-entries.reverse' => 'Journal entry reversed',
        'admin.journal-entries.force-delete' => 'Journal entry removed for good',
        'admin.journal-entries.restore' => 'Journal entry brought back',
        'admin.exam-marking.store' => 'Marks saved',
        'admin.exam-marking.unlock' => 'Marks unlocked',
        'admin.exam-marking.bulk-unlock' => 'Marks unlocked for several students',
        'admin.subject-marking.direct-edit' => 'Result corrected by hand',
        'admin.subject-marking.unpublish' => 'Result taken back from the student',
        'admin.subject-marking.bulk-unpublish' => 'Results taken back from students',
        'admin.subject-marking.republish' => 'Result published again',
        'admin.exam-publishing.transition' => 'Results of a course moved on',
        'admin.exam-publishing.bulk-transition' => 'Results of several courses moved on',
        'admin.exam-publishing.bulk-transition-multi' => 'Results of several courses moved on',
        'admin.application.store' => 'Applicant admitted as a student',
        'admin.application.status-update' => 'Application moved on',
        'admin.application.update' => 'Application changed',
        'admin.student.store' => 'Student added',
        'admin.student.update' => 'Student record changed',
        'admin.student.destroy' => 'Student deleted',
        'admin.student.unconvert' => 'Student turned back into an applicant',
        'admin.student.toggle-enroll-status' => 'Enrolment switched on or off',
        'admin.student-password-change' => 'Student’s password changed by staff',
        'admin.user-password-change' => 'Staff member’s password changed by an administrator',
        'admin.applicant.password' => 'Applicant’s password changed by staff',
        'admin.user.store' => 'Staff member added',
        'admin.user.update' => 'Staff record changed',
        'admin.user.destroy' => 'Staff member deleted',
        'admin.user.status' => 'Staff account switched on or off',
        'admin.role.store' => 'Role added',
        'admin.role.update' => 'Rights of a role changed',
        'admin.role.destroy' => 'Role deleted',
        'admin.security.users.block' => 'Account blocked',
        'admin.security.users.unblock' => 'Account unblocked',
        'admin.security.logs.clear' => 'Failed sign-ins cleared',
        'admin.profile.changepass' => 'Own password changed',
        'admin.profile.changemail' => 'Own e-mail address changed',
        'student.profile.changepass' => 'Own password changed',
        'student.profile.changemail' => 'Own e-mail address changed',
        'student.first-password.store' => 'First password chosen',
        'student.password.update' => 'Password reset by e-mail',
        'application.password.update' => 'Password reset by e-mail',
        'password.update' => 'Password reset by e-mail',
        'student.password.email' => 'Asked for a password reset',
        'application.password.email' => 'Asked for a password reset',
        'password.email' => 'Asked for a password reset',
        'admin.student.impersonate' => 'Signed in as a student',
        'student.impersonate.enter' => 'Signed in as a student',
        'student.leave-impersonation' => 'Stopped being signed in as a student',
        'admin.applicant.impersonate' => 'Signed in as an applicant',
        'application.leave-impersonation' => 'Stopped being signed in as an applicant',
        'admin.single-enroll.programme-change' => 'Student moved to another programme',
        'admin.fee-assignments-history.transfer' => 'Fee moved to another student',
        'admin.audit-log.export' => 'Audit trail exported',
        'admin.audit-log.print' => 'Audit trail printed',
        'admin.audit-log.check' => 'Audit trail checked',
        'admin.year-end-closing.approve' => 'Year-end closing approved',
        'admin.year-end-closing.reverse' => 'Year-end closing taken back',
        'admin.accounting-periods.close' => 'Accounting month closed',
        'admin.accounting-periods.reopen' => 'Accounting month opened again',
        'admin.fiscal-years.close' => 'Financial year closed',
        'admin.fiscal-years.reopen' => 'Financial year opened again',
        'application.store' => 'Application sent',
        'application.save-draft' => 'Application form filled in',
        'application.register.store' => 'Applicant account opened',
        'application.document.upload' => 'Application document sent',
        'application.admission-fee.upload' => 'Application fee receipt sent',
        'student.course-registration.drop' => 'Course dropped',
        'student.multi-payment.store' => 'Payment receipt sent',
        'student.manual-payment.store' => 'Payment receipt sent',
        'student.installment-payment.store' => 'Instalment receipt sent',
        'student.mailbox.store' => 'Message sent',
        'admin.mailbox.store' => 'Message sent',
        'admin.mailbox.reply' => 'Message answered',
        'student.mailbox.reply' => 'Message answered',
        'payment.fapshi.webhook' => 'Payment company reported a payment',
        'payment.fapshi.return' => 'Came back from the payment page',
        'payment.fapshi.initiate' => 'Mobile payment started',
        'payment.momo.mtn.webhook' => 'Payment company reported a payment',
        'payment.momo.orange.webhook' => 'Payment company reported a payment',
        'migrate' => 'System update installed',
        'permissions:sync' => 'Rights brought up to date by a system update',
    ];

    private const DONE = [
        'store' => 'added', 'update' => 'changed', 'destroy' => 'deleted', 'delete' => 'deleted', 'force-delete' => 'removed for good', 'bulk-delete' => 'several deleted',
        'approve' => 'approved', 'reject' => 'refused', 'cancel' => 'cancelled', 'status' => 'status changed', 'toggle' => 'switched on or off', 'toggle-status' => 'switched on or off',
        'upload' => 'file sent', 'import' => 'imported', 'process' => 'processed', 'scan' => 'card scanned', 'submit' => 'submitted', 'close' => 'closed', 'reopen' => 'opened again',
        'save' => 'saved', 'test' => 'tested', 'reverse' => 'reversed', 'bulk' => 'several at once', 'email' => 'sent by e-mail', 'activate' => 'activated', 'remove' => 'removed',
        'transition' => 'moved on', 'bulk-transition' => 'several moved on', 'post' => 'posted', 'unpost' => 'unposted', 'reply' => 'answered', 'drop' => 'dropped', 'void' => 'voided',
        'recalculate' => 'recalculated', 'link' => 'linked', 'start' => 'started', 'end' => 'ended', 'clear' => 'cleared', 'unlock' => 'unlocked', 'bulk-unlock' => 'several unlocked',
        'apply' => 'applied', 'pay' => 'paid', 'unpay' => 'payment undone', 'duplicate' => 'copied', 'archive' => 'archived', 'block' => 'blocked', 'unblock' => 'unblocked',
        'send' => 'sent', 'send-password' => 'password sent', 'generate-id' => 'number given', 'issue' => 'given out', 'return' => 'returned', 'lend' => 'lent', 'lost' => 'marked as lost',
        'extend' => 'extra time given', 'assign' => 'assigned', 'remind' => 'reminder sent', 'undo' => 'undone', 'add' => 'added', 'restore' => 'brought back', 'pause' => 'paused', 'resume' => 'resumed',
        'dispose' => 'disposed of', 'transfer' => 'transferred', 'figures' => 'figures saved', 'reset' => 'reset', 'reset-attempts' => 'failed attempts cleared', 'signoff' => 'signed off',
        'register' => 'registered', 'connect' => 'connected', 'disconnect' => 'disconnected', 'complete' => 'completed', 'revise' => 'revised', 'reorder' => 'order changed',
        'export' => 'exported', 'excel' => 'exported to Excel', 'pdf' => 'PDF made', 'print' => 'printed', 'multiprint' => 'several printed', 'download' => 'downloaded', 'download-zip' => 'downloaded',
        'student-decisions' => 'decisions on students saved', 'program-decision' => 'decision on a programme saved', 'classify' => 'standings worked out', 'texts' => 'texts sent for approval',
    ];

    /** route part | name of the screen | area */
    private const SCREENS = <<<'TXT'
        fees-student|Fees|money
        fees-master|Fees charged to groups|money
        fees-category|Fee types|money
        fees-discount|Discounts|money
        fees-fine|Fines|money
        fees-credit-audit|Credit audit|money
        fees-receipt|Receipt design|money
        fee-assignments-history|Fees charged|money
        program-semester-fee|Programme fees|money
        payment-plan|Payment plans|money
        payment-plan.agreement|Payment plan agreements|money
        payment-verification|Receipts sent by students|money
        installment-payment-verification|Instalment receipts|money
        partial-payment-report|Part payments report|money
        second-instalment-catchup|Second instalment catch-up|money
        student-credits|Student credits|money
        admission-fees-report|Application fees|money
        platform-fee|Platform fee|money
        income|Income|money
        income-category|Income categories|money
        expense|Expenses|money
        expense-category|Expense categories|money
        outcome|Income and expenses|money
        daybook|Daybook|money
        supplier-bill|Supplier bills|money
        supplier-payment|Supplier payments|money
        payment-account|Cash and bank accounts|money
        payment-account-transfer|Transfers between accounts|money
        payment-account-report|Cash and bank reports|money
        bank-reconciliation|Bank reconciliation|money
        budget|Budgets|money
        budget-line|Budget lines|money
        budget-sheet|Budget sheet|money
        journal-entries|Journal entries|money
        recurring-entries|Recurring entries|money
        chart-of-accounts|Chart of accounts|money
        accounting|Accounting links|money
        accounting-periods|Accounting months|money
        accounting-reports|Accounting reports|money
        general-ledger|General ledger|money
        fiscal-years|Financial years|money
        year-end-closing|Year-end closing|money
        fixed-assets|Assets|money
        fixed-asset-categories|Asset categories|money
        mobile-money-config|Mobile money setting|money
        payment-setting|Payment setting|money
        edutrustpay|EdutrustPay|money
        payroll|Payroll|pay
        payroll-setting|Payroll setting|pay
        pay-slip-setting|Payslip design|pay
        my-payslips|Own payslips|pay
        hourly-rate|Hourly rates|pay
        staff-loan|Staff loans and advances|pay
        tax-remittance|Tax payments|pay
        tax-setting|Tax settings|pay
        tax-group|Tax groups|pay
        tax-exemptions|Tax exemptions|pay
        staff-tax-report|Staff tax report|pay
        allowance-type|Allowance types|pay
        deduction-type|Deduction types|pay
        exam-marking|Marks entry|marks
        exam-attendance|Exam attendance|marks
        exam-attendance-settings|Exam attendance setting|marks
        exam-publishing|Results publishing|marks
        subject-marking|Course results|marks
        results-summary|Results summary|marks
        result-contribution|Mark distribution|marks
        exam-type|Exam types|marks
        grade|Grades|marks
        marks-deadline|Marks deadlines|marks
        resit-requests|Resit requests|marks
        resit-enrolment|Resit enrolment|marks
        resit-settings|Resit setting|marks
        resit|Resits|marks
        senate-deliberation|Senate deliberation|marks
        marksheet|Transcripts|marks
        marksheet-setting|Transcript setting|marks
        transcript|Transcript|marks
        exam-results|Exam results|marks
        student-exam-codes|Student exam codes|marks
        student-exam-config|Exam code setting|marks
        course-complete|Course completion|marks
        student|Students|students
        applicant|Applicants’ accounts|students
        application|Applications|students
        application-setting|Application setting|students
        admission-date|Admission dates|students
        admission-fee-config|Application fee setting|students
        degree-type|Degree types|students
        single-enroll|Enrolment|students
        group-enroll|Group enrolment|students
        subject-adddrop|Add or drop courses|students
        course-registration|Course registration|students
        student-archive|Student archive|students
        student-alumni|Alumni|students
        student-transfer-in|Transfers in|students
        student-transfer-out|Transfers out|students
        student-note|Notes on students|students
        student-leave-manage|Student leave|students
        student-form-a2|Form A2|students
        student-form-a3|Form A3|students
        form-a2|Form A2|students
        form-a3|Form A3|students
        catholic-student|Catholic students|students
        certificate|Certificates|students
        certificate-template|Certificate designs|students
        id-card|Student ID cards|students
        id-card-setting|ID card design|students
        admit-card|Admit cards|students
        admit-setting|Admit card design|students
        data-migration|Data import|students
        progression|Move to the next level|students
        status-type|Student status types|students
        user|Staff|staff
        staff-id-card|Staff ID cards|staff
        staff-assignment|Staff assignment|staff
        staff-duty|Staff duties|staff
        staff-daily-attendance|Staff attendance|staff
        staff-hourly-attendance|Hourly attendance|staff
        staff-leave|Own leave|staff
        leave-manage|Staff leave|staff
        leave-type|Leave types|staff
        staff-note|Notes on staff|staff
        department|Departments|staff
        designation|Designations|staff
        work-shift-type|Work shifts|staff
        meeting|Meetings|staff
        student-attendance|Student attendance|teaching
        class-session|Class sessions|teaching
        class-hub|Class hub|teaching
        class-hub-reports|Class hub report|teaching
        class-routine|Class timetable|teaching
        exam-routine|Exam timetable|teaching
        course-class-list|Class list|teaching
        subject|Courses|teaching
        course-group|Course groups|teaching
        enroll-subject|Courses per semester|teaching
        program|Programmes|teaching
        session|Academic years|teaching
        semester|Semesters|teaching
        section|Sections|teaching
        faculty|Faculties|teaching
        batch|Batches|teaching
        room|Rooms|teaching
        assignment|Assignments|teaching
        content|Study materials|teaching
        role|Roles and permissions|access
        security|Security|access
        2fa|Sign-in code|access
        password|Password|access
        first-password|First password|access
        profile|Own profile|staff
        audit-log|Audit trail|access
        setting|School setting|settings
        mail-setting|E-mail setting|settings
        sms-setting|SMS setting|settings
        sms-notify|SMS to many|settings
        email-notify|E-mail to many|settings
        letterhead|Letterhead|settings
        language|Languages|settings
        translations|Translations|settings
        mailbox|Mailbox|settings
        whatsapp-office|WhatsApp|settings
        whatsapp|WhatsApp|settings
        activity-setting|Assistant setting|settings
        editor|Picture for a text|settings
        notice|Notices|website
        equipment|Stores and property|other
        library|Library desk|other
        book-list|Books|other
        issue-return|Book loans|other
        e-library|E-library|other
        visitor|Visitors|other
        TXT;

    private static ?array $screens = null;
    private static array $matched = [];

    public static function of(?string $route, ?string $kind = null): ?string
    {
        if (!$route) {
            return null;
        }
        if (isset(self::SENTENCES[$route])) {
            return __(self::SENTENCES[$route]);
        }
        if (str_contains($route, ':')) {
            return __('Automatic task: :name', ['name' => str_replace([':', '-'], ' ', $route)]);
        }

        $parts = explode('.', preg_replace('/^(admin|student|application)\./', '', $route));
        $last = count($parts) > 1 ? array_pop($parts) : '';
        [$screen] = self::screen($route);

        if ($kind === 'refused') {
            return __(':screen: not allowed to open it', ['screen' => __($screen)]);
        }

        // one record of a list: "Expense added"
        if (in_array($last, ['store', 'update', 'destroy', 'delete'], true) && ($one = self::one($screen)) && __($screen) === $screen) {
            return $one . ' ' . self::DONE[$last];
        }

        return $last === '' || in_array($last, ['index', 'show'], true) ? __($screen) : __($screen) . ': ' . __(self::DONE[$last] ?? str_replace(['-', '_'], ' ', $last));
    }

    /** "Expense" for "Expenses"; null for a screen that is not simply a list of them. */
    private static function one(string $screen): ?string
    {
        return preg_match('/^[A-Z][A-Za-z\- ]*[a-z]s$/', $screen) && !preg_match('/( of | and | or | for | to | by | on | between |settings$|results$|marks$|news$|statistics$|fees$)/i', $screen)
            && ($one = Str::singular($screen)) !== $screen ? $one : null;
    }

    public static function area(?string $route): ?string
    {
        return $route ? self::screen($route)[1] : null;
    }

    /** @return array{0:string, 1:?string} */
    private static function screen(string $route): array
    {
        if (self::$screens === null) {
            self::$screens = [];
            foreach (explode("\n", self::SCREENS) as $line) {
                [$part, $name, $area] = explode('|', trim($line));
                self::$screens[$part] = [$name, $area];
            }
        }

        $parts = explode('.', preg_replace('/^(admin|student|application)\./', '', $route));
        if (count($parts) > 1) {
            array_pop($parts);
        }
        for ($i = count($parts); $i > 0; $i--) {
            if ($found = self::$screens[implode('.', array_slice($parts, 0, $i))] ?? null) {
                return $found;
            }
        }
        if (str_starts_with($route, 'application.')) {
            return self::$screens['application'];
        }

        return [Str::headline(str_replace('.', ' ', $parts[0] ?? $route)), null];
    }

    /** The page behind an address, for lines written before the page's name was kept. */
    public static function routeOf(?string $url, string $event): ?string
    {
        $path = $url ? trim((string) parse_url($url, PHP_URL_PATH), '/') : '';
        if ($path === '') {
            return null;
        }
        // older addresses had the school's folder in front
        $path = preg_replace('#^.*?(?=(admin|student|application|payment|password)(/|$))#', '', $path);
        $shape = $event . '|' . preg_replace('#/\d+#', '/1', $path);
        if (array_key_exists($shape, self::$matched)) {
            return self::$matched[$shape];
        }

        $methods = ['created' => ['POST', 'PUT', 'GET'], 'updated' => ['PUT', 'POST', 'PATCH', 'GET'], 'deleted' => ['DELETE', 'POST', 'GET']][$event] ?? ['POST', 'GET'];
        foreach ($methods as $method) {
            try {
                $name = app('router')->getRoutes()->match(Request::create('/' . preg_replace('#/\d+#', '/1', $path), $method))->getName();
                if ($name) {
                    return self::$matched[$shape] = Str::limit($name, 117);
                }
            } catch (\Throwable $e) {
                // not this one
            }
        }

        return self::$matched[$shape] = null;
    }
}
