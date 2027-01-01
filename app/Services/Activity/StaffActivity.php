<?php

namespace App\Services\Activity;

use App\Models\Application;
use App\Models\BookRequest;
use App\Models\ClassRoutine;
use App\Models\ClassSession;
use App\Models\Equipment\Loan;
use App\Models\ExamType;
use App\Models\IssueReturn;
use App\Models\JournalEntry;
use App\Models\Leave;
use App\Models\MarksDeadline;
use App\Models\MigrationBatch;
use App\Models\PaymentPlanAgreement;
use App\Models\PerformanceFollowUp;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\PlatformFeePayment;
use App\Models\ResitRequest;
use App\Models\Session;
use App\Models\StaffAttendance;
use App\Models\StudentLeave;
use App\Models\SupplierBill;
use App\Models\Supply\Ask;
use App\Models\Supply\Count;
use App\Models\Supply\Stock;
use App\Models\Supply\Supply;
use App\Services\Academic\MarksDeadlines;
use App\Services\Academic\MarksProgress;
use App\Services\Academic\MarksReturn;
use App\Services\Academic\ResultsWaiting;
use App\Services\Mailbox\Mailbox;
use App\Support\PendingVerifications;
use App\User;
use Carbon\Carbon;

/**
 * What a member of staff has waiting, for the activity bubble: the queues their
 * role lets them act on (each gated by the permission that screen's action
 * needs, so nobody is shown work they cannot do), their classes and their own
 * unfinished things. Every source is one cheap count; a failing one is skipped
 * rather than losing the whole list.
 */
class StaffActivity
{
    public function items(User $user): array
    {
        $items = [];

        foreach ([
            'mail', 'marksDue', 'marksDeadlines', 'markDistribution', 'applications', 'results', 'followUps', 'migration', 'resits', 'receipts', 'platformFees',
            'auditSeals', 'whatsapp', 'paymentPlans', 'leave', 'payroll', 'journal', 'supplierBills', 'equipment', 'supplies', 'shop', 'library',
            'teaching', 'clockIn',
        ] as $source) {
            try {
                $items = array_merge($items, $this->{$source}($user));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Activity: staff source failed', ['source' => $source, 'error' => $e->getMessage()]);
            }
        }

        return $items;
    }

    /** Shortcuts in the bubble's footer: the person's own screens. */
    public function links(User $user): array
    {
        return [
            [route('admin.dashboard.index'), 'fa-home', __('Dashboard')],
            [route('admin.mailbox.index'), 'fa-envelope', __('Mailbox')],
            [route('admin.staff-daily-attendance.my-attendance'), 'fa-clock', __('My attendance')],
        ];
    }

    protected function mail(User $user): array
    {
        $n = app(Mailbox::class)->unreadCount(['staff', (int) $user->id]);

        return $n ? [Activity::item('mail', 'now', 'fa-envelope', '#2563eb',
            trans_choice('{1} 1 unread message|[2,*] :count unread messages', $n, ['count' => $n]),
            __('In your mailbox'), __('Read'), route('admin.mailbox.index'), $n,
            __('New message'))] : [];
    }

    /** The lecturer's own courses with marks not submitted, against each marks deadline. */
    protected function marksDue(User $user): array
    {
        $session = Session::where('status', '1')->where('current', '1')->first();
        if (!$session || !$user->can('exam-marking')) {
            return [];
        }

        $items = [];
        foreach (app(MarksProgress::class)->owedBy($user, (int) $session->id) as $owed) {
            $deadline = $owed['deadline'];
            $open = $owed['left']->where('closed', false);

            if ($open->isEmpty()) {
                // over for them: said for two weeks, then left to the office
                if ($deadline->closes_at->gt(now()->subDays(14))) {
                    $n = $owed['left']->count();
                    $items[] = Activity::item('marks_closed_' . $deadline->id, 'now', 'fa-calendar-times', '#d92d20',
                        trans_choice('{1} :title marks closed: 1 course not submitted|[2,*] :title marks closed: :count courses not submitted', $n, ['count' => $n, 'title' => $deadline->title()]),
                        $owed['left']->pluck('codes')->take(3)->implode(', ') . ' · ' . __('ask Academic Affairs for extra time'),
                        __('See'), $owed['left']->first()['url'] ?? route('admin.exam-marking.index'), $n);
                }
                continue;
            }

            $n = $open->count();
            // the soonest date among their open courses (an extension moves one course only)
            $due = new MarksDeadline(['closes_at' => $open->min('closes')]);
            if ($due->closes_at->lt(now()->subDays(14))) {
                continue; // still open to whoever manages the deadlines, but old news
            }
            $near = $due->urgency() !== 'open';
            $drafts = $open->sum('draft');
            $items[] = Activity::item('marks_due_' . $deadline->id, $near ? 'now' : 'remind', 'fa-pen-square',
                $due->urgency() === 'imminent' ? '#d92d20' : '#b54708',
                trans_choice('{1} :title marks: 1 course to submit|[2,*] :title marks: :count courses to submit', $n, ['count' => $n, 'title' => $deadline->title()]),
                __('Due :when, :left', ['when' => $due->closes_at->format('d/m H:i'), 'left' => $due->countdown()]) . ' · '
                    . ($drafts ? __(':n marks still in draft', ['n' => $drafts]) : $open->pluck('codes')->take(3)->implode(', ') . ($n > 3 ? '…' : '')),
                __('Enter marks'), $open->first()['url'] ?? route('admin.exam-marking.index'), $n, $near ? __('Marks due soon') : null, !$near);
        }

        return $items;
    }

    /** For whoever manages the marks deadlines: how many courses are in, as a date comes near and just after. */
    protected function marksDeadlines(User $user): array
    {
        if (!$user->can(MarksDeadlines::PERMISSION)) {
            return [];
        }
        $items = [];
        $progress = app(MarksProgress::class);

        // Courses with students and nobody to enter their marks. Told before any
        // date is set: the lecturer has to be found first, and by the date it is late.
        $next = MarksDeadline::with('examType')->whereHas('session', fn ($q) => $q->where('current', '1'))->where('closes_at', '>', now())->orderBy('closes_at')->first();
        if ($next && $next->examType) {
            $none = $progress->summary($progress->courses((int) $next->session_id, (int) $next->semester_type, $next->examType))['unassigned'];
            if ($none) {
                $items[] = Activity::item('marks_no_lecturer', 'progress', 'fa-user-plus', '#b45309',
                    trans_choice('{1} 1 course has no lecturer|[2,*] :count courses have no lecturer', $none, ['count' => $none]),
                    __('Nobody can enter their :title marks, due :when', ['title' => $next->title(), 'when' => $next->closesAtLabel()]),
                    __('Add lecturers'), route('admin.marks-deadline.index', ['session' => $next->session_id, 'semester_type' => $next->semester_type, 'type' => $next->exam_type_id]) . '#no-lecturer');
            }
        } elseif (($session = Session::where('current', '1')->first()) && ($type = ExamType::where('status', '1')->orderBy('is_final')->orderBy('title')->first())) {
            foreach ([1, 2] as $semesterType) {
                $none = $progress->summary($progress->courses((int) $session->id, $semesterType, $type))['unassigned'];
                if ($none) {
                    $items[] = Activity::item('marks_no_lecturer_' . $semesterType, 'progress', 'fa-user-plus', '#b45309',
                        trans_choice('{1} 1 course has no lecturer|[2,*] :count courses have no lecturer', $none, ['count' => $none]),
                        __(':semester: students are registered, but nobody can enter their marks', ['semester' => \App\Models\CourseRegistrationDeadline::typeLabel($semesterType)]),
                        __('Add lecturers'), route('admin.marks-deadline.index', ['session' => $session->id, 'semester_type' => $semesterType, 'type' => $type->id]) . '#no-lecturer');
                }
            }
        }

        $near = MarksDeadline::with('examType')->whereHas('session', fn ($q) => $q->where('current', '1'))
            ->whereBetween('closes_at', [now()->subDays(14), now()->addDays(MarksDeadline::SOON_DAYS)])->orderBy('closes_at')->get();
        foreach ($near as $deadline) {
            $sum = $progress->summary($progress->courses((int) $deadline->session_id, (int) $deadline->semester_type, $deadline->examType));
            if ($sum['done'] >= $sum['courses']) {
                continue;
            }
            $items[] = Activity::item('marks_deadline_' . $deadline->id, 'progress', 'fa-calendar-check', '#0e7490',
                __(':title marks: :done of :total courses in', ['title' => $deadline->title(), 'done' => $sum['done'], 'total' => $sum['courses']]),
                trans_choice('{0} :when|{1} :when · 1 lecturer not finished|[2,*] :when · :count lecturers not finished', $sum['waiting'], ['count' => $sum['waiting'], 'when' => ucfirst($deadline->countdown())]),
                __('See who'), route('admin.marks-deadline.index', ['session' => $deadline->session_id, 'semester_type' => $deadline->semester_type, 'type' => $deadline->exam_type_id]));
        }

        return $items;
    }

    /** Courses with students this year and no mark distribution: their lecturers cannot submit marks. */
    protected function markDistribution(User $user): array
    {
        $session = Session::where('current', '1')->first();
        if (!$session || !$user->can('result-contribution-view')) {
            return [];
        }
        $programs = \App\Services\StaffAssignmentService::filterPrograms(\App\Models\Program::query(), $user->id)->pluck('id')->all();
        $missing = \App\Services\ResultContributionService::missing((int) $session->id, $programs);
        $n = $missing->count();
        if (!$n) {
            return [];
        }

        return [Activity::item('mark_distribution', 'progress', 'fa-percentage', '#b45309',
            trans_choice('{1} 1 course has no mark distribution|[2,*] :count courses have no mark distribution', $n, ['count' => $n]),
            __('Lecturers cannot submit their marks until it is set') . ' · ' . $missing->pluck('code')->take(3)->implode(', ') . ($n > 3 ? '…' : ''),
            __('Set it up'), route('admin.result-contribution.index') . '#missing', $n)];
    }

    /** Applications waiting at an approval step this person signs. */
    protected function applications(User $user): array
    {
        $steps = array_filter(Application::approvalStepMap(), fn ($s) => $user->can($s['permission']));
        if (!$steps) {
            return [];
        }

        $waiting = [];
        Application::where('status', '1')->where('stage', '!=', 'draft')
            ->with('approvals')->select('id', 'status', 'stage', 'apply_date', 'created_at')
            ->chunk(200, function ($apps) use (&$waiting, $steps) {
                foreach ($apps as $app) {
                    $step = $app->currentApprovalStep();
                    if ($step && isset($steps[$step])) {
                        $waiting[$step][$app->id] = substr((string) ($app->apply_date ?: $app->created_at), 0, 10);
                    }
                }
            });

        $items = [];
        foreach ($waiting as $step => $apps) {
            $n = count($apps);
            // one: straight to it; several: the list, from the oldest of them (it opens on the last year)
            $url = $n === 1 ? route('admin.application.show', array_key_first($apps))
                : route('admin.application.index', ['status' => 1, 'start_date' => min($apps)]);
            $items[] = Activity::item('app_' . $step, 'now', 'fa-user-graduate', '#7c3aed',
                trans_choice('{1} 1 application waiting for you|[2,*] :count applications waiting for you', $n, ['count' => $n]),
                __('Step: :step', ['step' => Application::approvalStepTitle($step)]),
                __('Review'), $url, $n, __('Application to review'));
        }

        return $items;
    }

    /** Course results waiting at the publishing step this person may take. */
    protected function results(User $user): array
    {
        $items = [];
        foreach (app(ResultsWaiting::class)->forUser($user)->groupBy('step') as $step => $classes) {
            $n = $classes->sum(fn ($c) => $c->courses->count());
            $first = $classes->first();
            $none = $classes->flatMap->unfilled->unique('enrol')->count();
            // one class: straight to it, its courses ticked; several: the list of them
            $items[] = Activity::item('results_' . $step, 'now', 'fa-file-signature', '#0e7490',
                trans_choice('{1} 1 course result|[2,*] :count course results', $n, ['count' => $n]) . ' ' . ResultsWaiting::label($step),
                ($none ? trans_choice('{1} 1 student has no mark|[2,*] :count students have no mark', $none, ['count' => $none]) . ' · ' : '') . ($classes->count() === 1
                    ? $first->program->title . ' · ' . $first->semester->title . ' · ' . $first->type->title
                    : __('In :count classes', ['count' => $classes->count()])),
                __('Open'), $classes->count() === 1 ? $first->url : route('admin.exam-publishing.index') . '#waiting', $n, __('Results to sign'));
        }
        // the lecturers have finished: the marks can go to the check
        $ready = app(ResultsWaiting::class)->toSubmit($user);
        if ($n = $ready->sum(fn ($c) => $c->courses->count())) {
            $first = $ready->first();
            $items[] = Activity::item('results_ready', 'now', 'fa-paper-plane', '#0e7490',
                trans_choice('{1} 1 course has all its marks in|[2,*] :count courses have all their marks in', $n, ['count' => $n]),
                __('Look at them, then submit them for the check') . ' · ' . $first->program->title . ($ready->count() > 1 ? '…' : ''),
                __('Open'), $first->url, $n, __('Marks ready to submit'));
        }

        return $items;
    }

    /** Marks sent back to this person, and what they were asked to do about a student, a course or a lecturer. */
    protected function followUps(User $user): array
    {
        $items = [];
        $mine = PerformanceFollowUp::with('subject')->where('assigned_to', $user->id)->where('status', PerformanceFollowUp::OPEN)->orderBy('due_on')->get();
        [$returned, $other] = $mine->partition(fn ($f) => $f->action === PerformanceFollowUp::RETURNED);
        if ($n = $returned->count()) {
            $items[] = Activity::item('marks_returned', 'now', 'fa-undo', '#d92d20',
                trans_choice('{1} Marks sent back to you|[2,*] :count courses with marks sent back to you', $n, ['count' => $n]),
                $returned->map(fn ($f) => $f->subject?->code)->filter()->take(3)->implode(', ') . ($n === 1 ? ' · ' . \Illuminate\Support\Str::limit((string) $returned->first()->reason, 80) : ''),
                __('Open'), $n === 1 ? (MarksReturn::sheetFor($returned->first(), $user) ?? route('admin.performance.follow-ups')) : route('admin.performance.follow-ups'), $n, __('Marks sent back'));
        }
        if ($n = $other->count()) {
            $late = $other->filter->isLate()->count();
            $items[] = Activity::item('performance_follow_ups', $late ? 'now' : 'remind', 'fa-user-check', '#0e7490',
                trans_choice('{1} 1 follow-up to do|[2,*] :count follow-ups to do', $n, ['count' => $n]),
                $late ? trans_choice('{1} 1 is late|[2,*] :count are late', $late, ['count' => $late]) : $other->map(fn ($f) => $f->subjectLine())->unique()->take(2)->implode(', ') . ($n > 2 ? '…' : ''),
                __('Open'), route('admin.performance.follow-ups', ['whose' => 'mine']), $n);
        }

        return $items;
    }

    /** Old results uploaded by someone else, waiting for a second person to verify them. */
    protected function migration(User $user): array
    {
        if (!$user->can('data-migration-verify') || !\Illuminate\Support\Facades\Schema::hasTable('migration_batches')) {
            return [];
        }
        $n = MigrationBatch::where('status', 'imported')->where('created_by', '!=', $user->id)->count();

        return $n ? [Activity::item('migration', 'now', 'fa-file-import', '#7c3aed',
            trans_choice('{1} 1 migrated sheet to verify|[2,*] :count migrated sheets to verify', $n, ['count' => $n]),
            __('Uploaded by a colleague; a second person must check them'), __('Verify'),
            route('admin.data-migration.index'), $n)] : [];
    }

    protected function resits(User $user): array
    {
        $states = [];
        if ($user->can('resit-request-approve') || $user->can('resit-request-finance')) {
            $states[] = ResitRequest::STATE_REQUESTED;
        }
        if ($user->can('resit-request-approve')) {
            $states[] = ResitRequest::STATE_AWAITING_PAYMENT;
        }
        if ($user->can('resit-request-finance')) {
            $states[] = ResitRequest::STATE_FINANCE_REVIEW;
        }
        if (!$states) {
            return [];
        }
        $about = [
            ResitRequest::STATE_REQUESTED => __('Waiting for a decision'),
            ResitRequest::STATE_AWAITING_PAYMENT => __('Waiting for the resit fee: approve once paid, or refuse'),
            ResitRequest::STATE_FINANCE_REVIEW => __('Waiting for the finance check'),
        ];
        $counts = ResitRequest::whereIn('workflow_state', $states)
            ->selectRaw('workflow_state, count(*) as n')->groupBy('workflow_state')->pluck('n', 'workflow_state');

        $items = [];
        foreach ($counts as $state => $n) {
            // every session: the page opens on the current one, older requests would be out of sight
            $items[] = Activity::item('resits_' . $state, 'now', 'fa-redo', '#b54708',
                trans_choice('{1} 1 resit request|[2,*] :count resit requests', $n, ['count' => $n]),
                $about[$state], __('Review'), route('admin.resit-requests.index') . '?session_id=&state=' . $state, (int) $n, __('Resit request'));
        }

        return $items;
    }

    protected function receipts(User $user): array
    {
        if (!$user->can('payment-receipt-verify')) {
            return [];
        }
        $n = PendingVerifications::count();
        if (!$n) {
            return [];
        }
        $days = PendingVerifications::oldestWaitingDays();

        return [Activity::item('receipts', 'now', 'fa-receipt', '#15803d',
            trans_choice('{1} 1 payment to verify|[2,*] :count payments to verify', $n, ['count' => $n]),
            $days ? trans_choice('{1} Oldest waiting 1 day|[2,*] Oldest waiting :count days', $days, ['count' => $days]) : __('Receipts sent by students'),
            __('Check'), route('admin.payment-verification.index'), $n, __('Payment to verify'), false, 'receipts')];
    }

    protected function platformFees(User $user): array
    {
        if (!$user->can('platform-fee-action')) {
            return [];
        }
        $n = PlatformFeePayment::where('status', 'pending')->count();

        return $n ? [Activity::item('platform', 'now', 'fa-id-card', '#15803d',
            trans_choice('{1} 1 portal fee payment to verify|[2,*] :count portal fee payments to verify', $n, ['count' => $n]),
            __('Students wait for this to use the portal'), __('Verify'), route('admin.platform-fee.verifications'), $n,
            __('Portal fee to verify'))] : [];
    }

    protected function paymentPlans(User $user): array
    {
        if (!$user->can('payment-plan.approve')) {
            return [];
        }
        $pending = PaymentPlanAgreement::where('status', 'pending')->orderBy('id')->limit(2)->pluck('id');
        $n = $pending->count() < 2 ? $pending->count() : PaymentPlanAgreement::where('status', 'pending')->count();
        if (!$n) {
            return [];
        }
        // one waiting: straight to it; several: the payment plans list
        $url = $n === 1 ? route('admin.payment-plan.agreement.show', $pending->first()) : route('admin.payment-plan.index');

        return [Activity::item('plans', 'now', 'fa-handshake', '#15803d',
            trans_choice('{1} 1 payment plan to approve|[2,*] :count payment plans to approve', $n, ['count' => $n]),
            __('Instalment agreements asked for by students'), __('Review'), $url, $n)];
    }

    protected function leave(User $user): array
    {
        $items = [];
        if ($user->can('staff-leave-manage-edit')) {
            $n = Leave::where('status', 0)->count();
            if ($n) {
                $items[] = Activity::item('leave_staff', 'now', 'fa-plane-departure', '#b54708',
                    trans_choice('{1} 1 staff leave request|[2,*] :count staff leave requests', $n, ['count' => $n]),
                    __('Waiting for a decision'), __('Review'), route('admin.leave-manage.index'), $n);
            }
        }
        if ($user->can('student-leave-manage-edit')) {
            $n = StudentLeave::where('status', 0)->count();
            if ($n) {
                $items[] = Activity::item('leave_student', 'now', 'fa-user-clock', '#b54708',
                    trans_choice('{1} 1 student leave request|[2,*] :count student leave requests', $n, ['count' => $n]),
                    __('Waiting for a decision'), __('Review'), route('admin.student-leave-manage.index'), $n);
            }
        }

        return $items;
    }

    /** Only where the school approves payslips before paying them; otherwise there is nothing to approve. */
    protected function payroll(User $user): array
    {
        if (!$user->can(['payroll-approve', 'payroll-action', 'payroll-view']) || !PayrollSetting::current()->require_approval) {
            return [];
        }
        // as the payroll page lists them: one month and salary type at a time
        $groups = Payroll::where('status', '0')->whereNull('approved_at')
            ->whereHas('user', fn ($q) => $q->where('status', '1')->whereDoesntHave('roles', fn ($r) => $r->whereIn('name', ['Super Admin', 'Admin'])))
            ->selectRaw('salary_month, salary_type, count(*) as n')->groupBy('salary_month', 'salary_type')
            ->orderByDesc('salary_month')->limit(6)->get();

        return $groups->map(function ($g) {
            $month = Carbon::parse($g->salary_month);

            return Activity::item('payroll_' . $month->format('Ym') . '_' . $g->salary_type, 'now', 'fa-money-check-alt', '#15803d',
                trans_choice('{1} 1 payslip to approve|[2,*] :count payslips to approve', (int) $g->n, ['count' => (int) $g->n]),
                __('Payroll') . ' · ' . $month->format('F Y'), __('Open'),
                route('admin.payroll.index', ['salary_type' => $g->salary_type, 'month' => $month->month, 'year' => $month->year]), (int) $g->n);
        })->all();
    }

    protected function journal(User $user): array
    {
        if (!$user->can('journal-entry-post')) {
            return [];
        }
        $n = JournalEntry::where('is_posted', false)->count();

        return $n ? [Activity::item('journal', 'unfinished', 'fa-book', '#475467',
            trans_choice('{1} 1 journal entry not posted|[2,*] :count journal entries not posted', $n, ['count' => $n]),
            __('Not in the books until posted'), __('Open'), route('admin.journal-entries.index', ['is_posted' => 0]), $n)] : [];
    }

    protected function supplierBills(User $user): array
    {
        if (!$user->can('supplier-bill-approve')) {
            return [];
        }
        $n = SupplierBill::where('status', 'draft')->count();

        return $n ? [Activity::item('bills', 'now', 'fa-file-invoice', '#15803d',
            trans_choice('{1} 1 supplier bill to approve|[2,*] :count supplier bills to approve', $n, ['count' => $n]),
            __('Supplier bills'), __('Review'), route('admin.supplier-bill.index', ['status' => 'draft']), $n)] : [];
    }

    protected function equipment(User $user): array
    {
        if (!$user->canAny(['equipment-desk', 'equipment-manage']) || !\Illuminate\Support\Facades\Schema::hasTable('equipment_loans')) {
            return [];
        }
        $items = [];
        if ($user->can('equipment-manage') && \Illuminate\Support\Facades\Schema::hasTable('equipment_checks')) {
            // Their own is somebody else's to approve.
            $n = \App\Models\Equipment\Check::where('state', 'waiting')->where('counted_by', '<>', $user->id)->count();
            $n && $items[] = Activity::item('room_check', 'now', 'fa-clipboard-check', '#9a5b00', trans_choice('{1} 1 room check to approve|[2,*] :count room checks to approve', $n, ['count' => $n]), __('Say what happens to missing items'), __('Look'), route('admin.equipment.checks.index'), $n);
        }
        $n = $user->can('equipment-desk') ? Loan::overdue()->count() : 0;

        return array_merge($items, $n ? [Activity::item('equipment', 'now', 'fa-laptop', '#d92d20',
            trans_choice('{1} 1 item lent is overdue|[2,*] :count items lent are overdue', $n, ['count' => $n]),
            __('Not back by the time agreed'), __('See'), route('admin.equipment.board'), $n)] : []);
    }

    /** A till left open, closed tills whose money waits, and shop items nearly finished. */
    protected function shop(User $user): array
    {
        if (!$user->canAny(['shop-sell', 'shop-cash', 'shop-manage']) || !\Illuminate\Support\Facades\Schema::hasTable('shop_tills')) {
            return [];
        }
        $items = [];
        if ($user->can('shop-sell') && ($till = \App\Models\Shop\Till::openOf($user->id)) && $till->isStale()) {
            $items[] = Activity::item('shop_open', 'now', 'fa-cash-register', '#b3261e', __('Your till is still open from :day', ['day' => $till->opened_at->format('d/m')]), __('Count it and close it before you sell again'), __('Close it'), route('admin.equipment.shop.tills.close'));
        }
        if ($user->can('shop-cash')) {
            $n = \App\Models\Shop\Till::where('state', \App\Models\Shop\Till::CLOSED)->where('seller_id', '<>', $user->id)->count();
            $n && $items[] = Activity::item('shop_money', 'now', 'fa-cash-register', '#0f7a3d', trans_choice('{1} 1 shop till to receive|[2,*] :count shop tills to receive', $n, ['count' => $n]), __('Count the money with the seller'), __('Receive'), route('admin.equipment.shop.tills.index', ['state' => 'closed']), $n);
        }
        // The store keeper is already told, with the other supplies.
        if ($user->canAny(['shop-sell', 'shop-manage']) && \Illuminate\Support\Facades\Schema::hasTable('shop_sheets')) {
            $n = \App\Models\Shop\Sheet::late()->count();
            $n && $items[] = Activity::item('shop_events', 'now', 'fa-hand-holding', '#9a5b00', trans_choice('{1} 1 person has not brought back items or money from an event|[2,*] :count people have not brought back items or money from an event', $n, ['count' => $n]), __('The day to bring them back has passed'), __('See who'), route('admin.equipment.shop.given.index', ['state' => 'late']), $n);
        }
        if ($user->can('shop-manage') && !$user->can('supply-store')) {
            $n = Supply::low()->where('for_sale', true)->count();
            $n && $items[] = Activity::item('shop_low', 'remind', 'fa-box-open', '#9a5b00', trans_choice('{1} 1 shop item is nearly finished|[2,*] :count shop items are nearly finished', $n, ['count' => $n]), __('Ask the store for more'), __('See'), route('admin.equipment.shop.items.index'), $n);
        }

        return $items;
    }

    /** Requests to answer, to give or to collect, counts to approve, and what runs out or expires. */
    protected function supplies(User $user): array
    {
        $approve = $user->can('supply-approve');
        $store = $user->can('supply-store');
        if ((!$approve && !$store && !$user->can('supply-request')) || !\Illuminate\Support\Facades\Schema::hasTable('supply_requests')) {
            return [];
        }
        $items = [];
        $requests = fn (string $state) => route('admin.equipment.supplies.requests.index', ['state' => $state]);
        if ($approve) {
            // Their own is somebody else's to answer.
            $n = Ask::where('state', Ask::WAITING)->where('asked_by', '<>', $user->id)->count();
            $n && $items[] = Activity::item('supply_ask', 'now', 'fa-clipboard-list', '#1f5fa8', trans_choice('{1} 1 request for supplies|[2,*] :count requests for supplies', $n, ['count' => $n]), __('Waiting for your answer'), __('Answer'), $requests(Ask::WAITING), $n);
            $n = Count::where('state', Count::WAITING)->where('counted_by', '<>', $user->id)->count();
            $n && $items[] = Activity::item('supply_count', 'now', 'fa-tasks', '#9a5b00', trans_choice('{1} 1 stock count to approve|[2,*] :count stock counts to approve', $n, ['count' => $n]), __('The stock changes when you approve'), __('Look'), route('admin.equipment.supplies.counts.index'), $n);
        }
        if ($store) {
            $n = Ask::where('state', Ask::APPROVED)->count();
            $n && $items[] = Activity::item('supply_give', 'now', 'fa-hand-holding', '#0f7a3d', trans_choice('{1} 1 approved request to give|[2,*] :count approved requests to give', $n, ['count' => $n]), __('Supplies people will collect'), __('Give'), $requests(Ask::APPROVED), $n);
            $n = Supply::low()->count();
            $n && $items[] = Activity::item('supply_low', 'remind', 'fa-box-open', '#9a5b00', trans_choice('{1} 1 supply is nearly finished|[2,*] :count supplies are nearly finished', $n, ['count' => $n]), __('Time to buy'), __('See'), route('admin.equipment.supplies.index', ['show' => 'low']), $n);
            $n = Stock::expired()->distinct()->count('supply_item_id');
            $n && $items[] = Activity::item('supply_expired', 'remind', 'fa-calendar-times', '#b3261e', trans_choice('{1} 1 supply has expired|[2,*] :count supplies have expired', $n, ['count' => $n]), __('Still on the shelf'), __('See'), route('admin.equipment.supplies.index', ['show' => 'expired']), $n);
        } else {
            $n = Ask::where('state', Ask::APPROVED)->where('asked_by', $user->id)->count();
            $n && $items[] = Activity::item('supply_mine', 'now', 'fa-box-open', '#0f7a3d', __('Your supplies are approved'), __('Collect them at the store'), __('See'), route('admin.equipment.supplies.requests.index', ['state' => Ask::APPROVED, 'mine' => 1]), $n);
        }

        return $items;
    }

    /** Somebody changed or removed lines of the audit trail from outside the pages. */
    protected function auditSeals(User $user): array
    {
        if (!$user->can('audit-log-view') || !\Illuminate\Support\Facades\Schema::hasTable('audit_seals')) {
            return [];
        }
        $n = \Illuminate\Support\Facades\DB::table('audit_seals')->where('intact', false)->count();

        return $n ? [Activity::item('audit_seals', 'now', 'fa-shield-alt', '#b42318',
            __('The audit trail was touched'),
            trans_choice('{1} One day no longer agrees with its seal|[2,*] :count days no longer agree with their seal', $n, ['count' => $n]), __('See'), route('admin.audit-log.index'), $n)] : [];
    }

    /** Lists of messages nobody has let go yet, and what people wrote back. */
    protected function whatsapp(User $user): array
    {
        $items = [];
        // A lecturer who has not said yet whether the school may write to them.
        if (\App\Models\WhatsAppAccount::asks() && \App\Models\WhatsAppAccount::current()->mode('deadline') !== \App\Models\WhatsAppAccount::OFF
            && \App\Support\WhatsAppNumber::all($user->phone) && !\App\Models\WhatsAppConsent::of($user)
            && ClassRoutine::where('teacher_id', $user->id)->where('status', '1')->exists()) {
            $items[] = Activity::item('whatsapp_ask', 'remind', 'fa-comment-dots', '#0f7a3d', __('May the school write to you on WhatsApp?'),
                __('Short reminders when a marks deadline is near'), __('Answer'), route('admin.profile.whatsapp.mine'), null, null, true);
        }
        if (!$user->can('whatsapp-send') || !$user->can('whatsapp-view') || !\Illuminate\Support\Facades\Schema::hasTable('whatsapp_batches')) {
            return $items;
        }
        $lists = \App\Models\WhatsAppBatch::toCheck()->count();
        if ($lists) {
            $items[] = Activity::item('whatsapp_lists', 'now', 'fa-list-ul', '#0f7a3d',
                trans_choice('{1} 1 WhatsApp list to check|[2,*] :count WhatsApp lists to check', $lists, ['count' => $lists]),
                __('Nothing goes before you let it go'), __('Check'), route('admin.whatsapp-office.index'), $lists);
        }
        $replies = \App\Models\WhatsAppMessage::where('direction', 'in')->where('kind', 'reply')->whereNull('seen_at')->count();
        if ($replies) {
            $items[] = Activity::item('whatsapp_replies', 'now', 'fa-comment-dots', '#0f7a3d',
                trans_choice('{1} 1 WhatsApp reply|[2,*] :count WhatsApp replies', $replies, ['count' => $replies]),
                __('Somebody wrote back to the school\'s number'), __('Read'), route('admin.whatsapp-office.index') . '#replies', $replies);
        }

        return $items;
    }

    protected function library(User $user): array
    {
        $items = [];
        if ($user->can('book-request-edit')) {
            $n = BookRequest::where('status', 1)->count();
            if ($n) {
                $items[] = Activity::item('book_requests', 'now', 'fa-book-reader', '#0e7490',
                    trans_choice('{1} 1 book request|[2,*] :count book requests', $n, ['count' => $n]),
                    __('Library'), __('Review'), route('admin.book-request.index'), $n);
            }
        }
        if ($user->can('book-issue-action')) {
            $n = IssueReturn::where('status', 1)->whereNotNull('due_date')->where('due_date', '<', today())->count();
            if ($n) {
                $items[] = Activity::item('books_overdue', 'remind', 'fa-book', '#b54708',
                    trans_choice('{1} 1 library book overdue|[2,*] :count library books overdue', $n, ['count' => $n]),
                    __('Borrowed and not returned in time'), __('See'), route('admin.issue-return.index'), $n, null, true);
            }
        }

        return $items;
    }

    /** A lecturer's day: a class left open, the class running now, the next one. */
    protected function teaching(User $user): array
    {
        $items = [];

        $open = ClassSession::where('teacher_id', $user->id)->where('status', 'in_progress')
            ->with('subject:id,code,title')->orderBy('date')->limit(3)->get();
        foreach ($open as $s) {
            $code = optional($s->subject)->code ?: optional($s->subject)->title;
            $today = Carbon::parse($s->date)->isToday();
            $items[] = Activity::item('session_' . $s->id, $today ? 'progress' : 'unfinished', 'fa-chalkboard-teacher', $today ? '#0e7490' : '#d92d20',
                $today ? __('Class in progress: :course', ['course' => $code]) : __('Close your class of :date: :course', ['date' => Carbon::parse($s->date)->format('d/m'), 'course' => $code]),
                $today ? __('Started :time', ['time' => substr((string) $s->actual_start_time, 0, 5)]) : __('Still open: its attendance and logbook are not final'),
                __('Open'), route('admin.class-session.index'));
        }

        $session = Session::where('status', '1')->where('current', '1')->first();
        if (!$session) {
            return $items;
        }
        // the timetable numbers days 1 = Saturday … 7 = Friday
        $day = [1 => 3, 2 => 4, 3 => 5, 4 => 6, 5 => 7, 6 => 1, 7 => 2][(int) date('N')];
        $classes = ClassRoutine::where('teacher_id', $user->id)->where('session_id', $session->id)
            ->where('day', $day)->where('status', '1')->with(['subject:id,code,title', 'room:id,title'])
            ->orderBy('start_time')->get();
        if ($classes->isEmpty()) {
            return $items;
        }
        $now = date('H:i:s');
        $next = $classes->first(fn ($c) => (string) $c->start_time > $now);
        $items[] = Activity::item('today', 'progress', 'fa-calendar-day', '#0e7490',
            trans_choice('{1} 1 class today|[2,*] :count classes today', $classes->count(), ['count' => $classes->count()]),
            $next ? __('Next: :course at :time:room', [
                'course' => optional($next->subject)->code ?: optional($next->subject)->title,
                'time' => substr((string) $next->start_time, 0, 5),
                'room' => $next->room ? ' · ' . $next->room->title : '',
            ]) : __('No more classes today'),
            __('Open'), route('admin.class-session.index'));

        return $items;
    }

    /** Not clocked in yet on a working day: a reminder that can be put off. */
    protected function clockIn(User $user): array
    {
        if ((int) date('N') > 5 || (int) date('G') < 6) {
            return [];
        }
        $today = StaffAttendance::where('user_id', $user->id)->where('date', date('Y-m-d'))->first();
        if ($today && $today->start_time) {
            return [];
        }

        return [Activity::item('clockin', 'remind', 'fa-clock', '#b54708', __('You have not clocked in today'),
            __('Clock in when you arrive'), __('Clock in'), route('admin.staff-daily-attendance.my-attendance'), null, null, true)];
    }
}
