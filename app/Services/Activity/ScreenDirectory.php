<?php

namespace App\Services\Activity;

use App\User;

/**
 * Staff screens by what they are for, each with the permissions that open it
 * (any one is enough). "Ask" offers the ones the person may open when they ask
 * where to do something; it never names a screen their role does not open.
 */
class ScreenDirectory
{
    public static function screens(): array
    {
        return [
            // ---- teaching -------------------------------------------------
            [
                'route' => 'admin.exam-marking.index',
                'label' => 'Submit exam marks',
                'description' => 'Enter and save marks for the courses you teach.',
                'permissions' => ['exam-marking'],
                'keywords' => 'submit marks enter marks record marks exam marks marking grade grades
                               score scores upload marks my assigned courses marksheet',
            ],
            [
                'route' => 'admin.marks-deadline.index',
                'label' => 'Marks deadlines',
                'description' => 'Set by when lecturers submit CA and exam marks, see who has not, give extra time and send reminders.',
                'permissions' => ['marks-deadline-manage'],
                'keywords' => 'marks deadline ca deadline submission deadline late marks who has not submitted marks
                               extend deadline extension extra time remind lecturers outstanding marks',
            ],
            [
                'route' => 'admin.subject-marking.index',
                'label' => 'Subject marking',
                'description' => 'Continuous assessment and subject marks.',
                'permissions' => ['subject-marking'],
                'keywords' => 'subject marking continuous assessment ca marks component marks',
            ],
            [
                'route' => 'admin.exam-attendance.index',
                'label' => 'Exam attendance',
                'description' => 'Record who sat an examination.',
                'permissions' => [['exam-attendance', 'exam-import']],
                'keywords' => 'exam attendance examination attendance who sat the exam exam register',
            ],
            [
                'route' => 'admin.student-attendance.index',
                'label' => 'Class attendance',
                'description' => 'Take the register for a class.',
                'permissions' => ['student-attendance-action'],
                'keywords' => 'attendance take attendance class attendance register mark present
                               absent daily attendance student attendance submit attendance',
            ],
            [
                'route' => 'admin.student-attendance.scanner',
                'label' => 'Attendance scanner',
                'description' => 'Scan student cards to mark attendance.',
                'permissions' => ['student-attendance-action'],
                'keywords' => 'scan scanner qr code card scan attendance check in',
            ],
            [
                'route' => 'admin.class-session.index',
                'label' => 'Class sessions',
                'description' => 'Start, run and close a class session.',
                'permissions' => ['class-session-view'],
                'keywords' => 'class session start a class begin lecture run a session
                               end session close session lesson',
            ],
            [
                'route' => 'admin.class-session.kiosk',
                'label' => 'Class session kiosk',
                'description' => 'The kiosk screen students check in on.',
                'permissions' => ['class-session-create'],
                'keywords' => 'kiosk check in students sign in to class session display',
            ],

            // ---- timetables -----------------------------------------------
            [
                'route' => 'admin.class-routine.index',
                'label' => 'Class timetable',
                'description' => 'The weekly timetable for one class group.',
                'permissions' => ['class-routine-view', 'class-routine-create', 'class-routine-print'],
                'keywords' => 'timetable time table class routine schedule when do i teach
                               lecture schedule weekly schedule',
            ],
            [
                'route' => 'admin.class-routine.overview',
                'label' => 'Timetable overview',
                'description' => 'Every timetable in the session, and what is clashing.',
                'permissions' => ['class-routine-view', 'class-routine-create', 'class-routine-print'],
                'keywords' => 'all timetables timetable overview whole session clashes conflicts
                               double booked unscheduled programmes',
            ],
            [
                'route' => 'admin.exam-routine.index',
                'label' => 'Exam timetable',
                'description' => 'The examination schedule.',
                'permissions' => ['exam-routine-view', 'exam-routine-create', 'exam-routine-print'],
                'keywords' => 'exam timetable exam schedule examination routine when is the exam',
            ],

            // ---- results --------------------------------------------------
            [
                'route' => 'admin.exam-publishing.index',
                'label' => 'Publish results',
                'description' => 'Release results to students.',
                'permissions' => ['exam-publishing-view'],
                'keywords' => 'publish results release results make results available
                               publishing results approval',
            ],
            [
                'route' => 'admin.performance.index',
                'label' => 'Performance',
                'description' => 'Best students, who needs help, male and female, courses and lecturers.',
                'permissions' => ['results-summary-view', 'exam-publishing-view', 'senate-deliberation-view', 'exam-marking'],
                'keywords' => 'performance best student top students ranking position who is first
                               failing students at risk weak students male female boys girls performance
                               course performance lecturer performance pass rate average statistics of marks
                               send marks back suspicious marks analysis',
            ],
            [
                'route' => 'admin.performance.follow-ups',
                'label' => 'Follow-ups on performance',
                'description' => 'What was decided about students, courses and lecturers.',
                'permissions' => ['exam-publishing-view', 'senate-deliberation-view', 'marks-deadline-manage'],
                'keywords' => 'follow up follow-ups actions on students tutoring counselling meet student',
            ],
            [
                'route' => 'admin.results-summary.index',
                'label' => 'Results summary',
                'description' => 'Marksheets and result reports.',
                'permissions' => ['results-summary-view'],
                'keywords' => 'results summary marksheet course marksheet faculty report
                               department report student results',
            ],

            // ---- students and admissions ----------------------------------
            [
                'route' => 'admin.single-enroll.index',
                'label' => 'Enrol a student',
                'description' => 'Enrol a student, or change their programme.',
                'permissions' => ['student-enroll-single'],
                'keywords' => 'enrol enroll enrolment enrollment register a student
                               change programme programme change matricule',
            ],
            [
                'route' => 'admin.student.index',
                'label' => 'Students',
                'description' => 'The student register.',
                'permissions' => ['student-view', 'student-create', 'student-edit', 'student-delete', 'student-card'],
                'keywords' => 'students student list student record find a student student register',
            ],
            [
                'route' => 'admin.application.index',
                'label' => 'Applications',
                'description' => 'Admission applications and their stages.',
                'permissions' => ['application-view', 'application-create', 'application-edit', 'application-delete'],
                'keywords' => 'applications admission applicants apply admissions review applications',
            ],

            // ---- money ----------------------------------------------------
            [
                'route' => 'admin.fees-student.index',
                'label' => 'Collect student fees',
                'description' => 'Find a student\'s fees and record what they pay.',
                'permissions' => ['fees-student-action'],
                'keywords' => 'collect fees student payment record a payment pay fees fee balance owes',
            ],
            [
                'route' => 'admin.fees-student.quick.received',
                'label' => 'Quick fee received',
                'description' => 'Record a student\'s fee payment in one step.',
                'permissions' => ['fees-student-quick-received'],
                'keywords' => 'quick received fee payment record payment',
            ],
            [
                'route' => 'admin.payment-verification.index',
                'label' => 'Verify payments',
                'description' => 'Check the bank receipts students send and accept or refuse them.',
                'permissions' => ['payment-receipt-verify'],
                'keywords' => 'verify receipt bank slip payment proof',
            ],
            [
                'route' => 'admin.resit-requests.index',
                'label' => 'Resit requests',
                'description' => 'Students\' resit requests and their decisions.',
                'permissions' => ['resit-request-view'],
                'keywords' => 'resit retake request',
            ],
            [
                'route' => 'admin.student-transfer-in.index',
                'label' => 'Transfer students',
                'description' => 'Admit a student from another school and credit their courses.',
                'permissions' => ['student-transfer-in-view', 'student-transfer-in-create', 'student-transfer-in-edit'],
                'keywords' => 'transfer in credits another school',
            ],
            [
                'route' => 'admin.income.index',
                'label' => 'Income',
                'description' => 'Other income of the school (not student fees).',
                'permissions' => ['income-view', 'income-create', 'income-edit', 'income-delete'],
                'keywords' => 'income revenue money received record income',
            ],
            [
                'route' => 'admin.expense.index',
                'label' => 'Expenses',
                'description' => 'Record and review expenses.',
                'permissions' => ['expense-view', 'expense-create', 'expense-edit', 'expense-delete'],
                'keywords' => 'expense expenses spending payment out record an expense',
            ],
            [
                'route' => 'admin.budget-line.index',
                'label' => 'Budget lines',
                'description' => 'The Income and Expenditure sheet and its lines.',
                'permissions' => ['budget-line-view'],
                'keywords' => 'budget line budget lines income and expenditure sheet
                               chart of accounts mapping categories',
            ],
        ];
    }

    /** May this person open the screen? Any one of its permissions is enough; a list inside the list means all of those. */
    public static function permits(array $screen, User $user): bool
    {
        foreach ($screen["permissions"] as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }
}
