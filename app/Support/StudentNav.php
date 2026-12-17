<?php

namespace App\Support;

use App\Models\Field;
use Illuminate\Support\Facades\Request;

/**
 * Everywhere a student can go, in one list.
 *
 * The portal has two navigations: the sidebar a laptop shows, and the tab bar
 * and More sheet a phone shows. Two hand-written lists of the same twenty-two
 * destinations drift the first time a module is added, and the drift is
 * silent — the new screen is simply unreachable from one of them.
 *
 * This is that list. The mobile navigation renders from it.
 *
 * It deliberately does NOT rewrite the sidebar. The sidebar is the desktop
 * portal's only navigation, it carries two submenus and a live-class badge,
 * and reproducing its markup byte for byte from a data source buys nothing
 * today while risking the one navigation that currently works. Instead
 * scripts/student_app_shell_test.php parses the sidebar's rendered HTML and
 * asserts its destinations and this list are the same set. Drift is caught
 * rather than prevented — with no risk to desktop — and the test says so when
 * it fails.
 *
 * Panel gating is the sidebar's own: \App\Models\Field, by slug, status 1.
 */
class StudentNav
{
    /** @var array<string, bool>|null  panel slug => allowed, for this request */
    private static ?array $gates = null;

    /** @var bool|null  memoised, because the bar renders on every page */
    private static ?bool $owes = null;

    /** @var int|null  memoised: the sidebar and the bar both ask */
    private static ?int $live = null;

    /**
     * Every destination, in the sidebar's own order.
     *
     * `patterns` are what makes an item current, in Request::is() form, and
     * they cover more than the item's own URL: a student on
     * student/class-hub/history is still under Classes.
     *
     * @return array<int, array{key:string, label:string, icon:string, route:string, patterns:array<int,string>, gate:?string, group:string}>
     */
    public static function items(): array
    {
        return [
            self::item('dashboard', trans_choice('module_dashboard', 1), 'fas fa-desktop',
                'student.dashboard.index', ['student', 'student/dashboard*'], null, 'home'),

            self::item('class-routine', trans_choice('module_class_routine', 2), 'fas fa-clock',
                'student.class-routine.index', ['student/class-routine*'], 'panel_class_routine', 'academics'),

            self::item('exam-routine', trans_choice('module_exam_routine', 2), 'fas fa-align-left',
                'student.exam-routine.index', ['student/exam-routine*'], 'panel_exam_routine', 'academics'),

            self::item('course-registration', __('Course Registration'), 'fas fa-book',
                'student.course-registration.index', ['student/course-registration*'], null, 'academics'),

            self::item('attendance', trans_choice('module_attendance', 2), 'fas fa-calendar-check',
                'student.attendance.index', ['student/attendance*'], 'panel_attendance', 'academics'),

            self::item('class-hub', 'Class Hub', 'fas fa-broadcast-tower',
                'student.class-hub.index', ['student/class-hub*'], null, 'academics'),

            self::item('assignment', trans_choice('module_assignment', 2), 'fas fa-newspaper',
                'student.assignment.index', ['student/assignment*'], 'panel_assignment', 'academics'),

            self::item('exam-results', __('Exam Results'), 'fas fa-chart-line',
                'student.exam-results.index', ['student/exam-results*'], 'panel_exam_result', 'results'),

            self::item('transcript', trans_choice('module_transcript', 1), 'fas fa-pen-square',
                'student.transcript.index', ['student/transcript*'], 'panel_transcript', 'results'),

            self::item('resit', __('Resits'), 'fas fa-redo-alt',
                'student.resit.index', ['student/resit*'], null, 'results'),

            self::item('form-a2', __('Form A2'), 'fas fa-file-alt',
                'student.form-a2.index', ['student/form-a2*'], null, 'results'),

            self::item('form-a3', __('Form A3 Docs'), 'fas fa-file-contract',
                'student.form-a3.index', ['student/form-a3*'], null, 'results'),

            self::item('fees', trans_choice('module_fees_report', 2), 'fas fa-money-bill-wave',
                'student.fees.index', ['student/fees*'], 'panel_fees_report', 'money'),

            self::item('manual-payment', trans_choice('module_manual_payment', 2), 'fas fa-receipt',
                'student.manual-payment.index', ['student/manual-payment*'], 'panel_fees_report', 'money'),

            self::item('multi-payment', 'Multi-Fee Payments', 'fas fa-layer-group',
                'student.multi-payment.index', ['student/multi-payment*'], 'panel_fees_report', 'money'),

            self::item('payment-plan', 'Payment Plans', 'fas fa-calendar-check',
                'student.payment-plan.index', ['student/payment-plan*', 'student/installment-payment*'],
                'panel_fees_report', 'money'),

            self::item('library', trans_choice('module_library', 2), 'fas fa-book-open',
                'student.library.index', ['student/library*'], 'panel_library', 'library'),

            self::item('e-library', 'E-Library', 'fas fa-book-reader',
                'student.e-library.index', ['student/e-library*'], null, 'library'),

            self::item('mailbox', __('Messages'), 'fas fa-envelope',
                'student.mailbox.index', ['student/mailbox*'], null, 'school'),

            self::item('notice', trans_choice('module_notice', 2), 'fas fa-bullhorn',
                'student.notice.index', ['student/notice*'], 'panel_notice', 'school'),

            self::item('download', trans_choice('module_download', 2), 'fas fa-download',
                'student.download.index', ['student/download*'], 'panel_download', 'school'),

            self::item('leave', trans_choice('module_apply_leave', 2), 'far fa-edit',
                'student.leave.index', ['student/leave*'], 'panel_leave', 'school'),

            self::item('profile', trans_choice('module_profile', 2), 'fas fa-id-card',
                'student.profile.index', ['student/profile*'], 'panel_profile', 'account'),
        ];
    }

    /** Only what this installation has switched on. */
    public static function available(): array
    {
        return array_values(array_filter(self::items(), fn ($i) => self::allowed($i['gate'])));
    }

    /**
     * Every screen, with the other names a student may know it by.
     *
     * The portal says "Manual Payments" where a student says "receipt", and
     * "Class Schedules" where they say "timetable". The search looks in the
     * label and in these words, English and French.
     *
     * @return array<int, array{label:string, icon:string, url:string, words:string, group:string}>
     */
    public static function searchable(): array
    {
        $words = [
            'dashboard' => 'home start accueil main',
            'class-routine' => 'timetable time table lecture lectures calendar week today emploi du temps horaire classes cours',
            'exam-routine' => 'timetable time table exams dates calendar examen examens',
            'course-registration' => 'register courses subjects add drop enrol enroll form inscription cours matieres',
            'attendance' => 'absent absence absences present presence register hours',
            'class-hub' => 'live class now join online chat questions kiosk scan',
            'assignment' => 'homework work submit devoir devoirs exercise',
            'exam-results' => 'marks mark grades grade scores ca final notes resultats resultat examen pass fail',
            'transcript' => 'marks grades gpa cgpa average credits releve de notes moyenne',
            'resit' => 'failed course retake repeat rattrapage second chance',
            'form-a2' => 'admission confirmation letter attestation',
            'form-a3' => 'registration form courses registered print',
            'fees' => 'pay payment money balance owe debt tuition school fees instalment installment receipt print frais scolarite payer solde',
            'manual-payment' => 'receipt receipts upload send proof bank mtn momo orange money mobile deposit slip recu paiement',
            'multi-payment' => 'pay several fees together at once',
            'payment-plan' => 'instalment installment instalments installments schedule spread tranche',
            'library' => 'borrowed books loan return overdue livres emprunt',
            'e-library' => 'books book read ebook pdf online livres lire bibliotheque',
            'mailbox' => 'message mail write contact lecturer office inbox messages help ask courrier',
            'notice' => 'news announcement announcements information annonce annonces communique',
            'download' => 'files documents pdf handbook telecharger fichiers',
            'leave' => 'permission absence sick request absent conge',
            'profile' => 'account password change photo picture phone email address details personal compte mot de passe',
        ];

        $labels = [
            'home' => __('nav_home'),
            'academics' => __('nav_group_academics'),
            'results' => __('nav_group_results'),
            'money' => __('nav_group_money'),
            'library' => __('nav_group_library'),
            'school' => __('nav_group_school'),
            'account' => __('nav_group_account'),
        ];

        $found = [];

        foreach (self::available() as $item) {
            $found[] = [
                'label' => $item['label'],
                'icon' => $item['icon'],
                'url' => $item['url'],
                'words' => $words[$item['key']] ?? '',
                'group' => $labels[$item['group']] ?? $item['group'],
            ];

            // The second-level screens that have a name of their own.
            $under = match ($item['key']) {
                'class-hub' => [
                    [__('Past classes'), 'fas fa-history', 'student.class-hub.history', 'topics taught logbook history lessons'],
                    [__('My notes'), 'fas fa-sticky-note', 'student.class-hub.my-notes', 'class notes written'],
                ],
                'resit' => [[__('My Resit Requests'), 'fas fa-list', 'student.resit.history', 'resits requested status rattrapage']],
                'e-library' => [
                    [__('Browse books'), 'fas fa-search', 'student.e-library.browse', 'find book library livres'],
                    [__('Favorite books'), 'fas fa-heart', 'student.e-library.favorites', 'favourites saved library'],
                    [__('Reading history'), 'fas fa-history', 'student.e-library.history', 'books read continue library'],
                ],
                'mailbox' => [[__('New message'), 'fas fa-pen', 'student.mailbox.create', 'write send lecturer office contact complain question']],
                default => [],
            };

            foreach ($under as [$label, $icon, $route, $more]) {
                $found[] = [
                    'label' => $label,
                    'icon' => $icon,
                    'url' => route($route),
                    'words' => $more,
                    'group' => $labels[$item['group']] ?? $item['group'],
                ];
            }
        }

        return $found;
    }

    /**
     * The four a student opens daily, plus More.
     *
     * Each tab reaches further than the item it links to: tapping Classes goes
     * to the timetable, but attendance, the class hub and course registration
     * are all under it, so the bar does not lose the student's place when they
     * are three screens in.
     *
     * A tab whose destination is switched off is dropped and the bar lays out
     * what remains, rather than leaving a gap or linking to a 403.
     *
     * @return array<int, array{key:string, label:string, icon:string, url:string, active:bool, badge:?string}>
     */
    public static function tabs(): array
    {
        $by = array_column(self::items(), null, 'key');

        $spec = [
            ['dashboard', __('nav_home'), 'fas fa-home', ['student', 'student/dashboard*']],
            ['class-routine', __('nav_classes'), 'fas fa-calendar-day', [
                'student/class-routine*', 'student/class-hub*', 'student/attendance*',
                'student/course-registration*', 'student/assignment*', 'student/exam-routine*',
            ]],
            ['exam-results', __('nav_results'), 'fas fa-chart-line', [
                'student/exam-results*', 'student/transcript*', 'student/resit*',
                'student/form-a2*', 'student/form-a3*',
            ]],
            ['fees', __('nav_fees'), 'fas fa-wallet', [
                'student/fees*', 'student/payment-plan*', 'student/manual-payment*',
                'student/multi-payment*', 'student/installment-payment*',
            ]],
        ];

        $tabs = [];

        foreach ($spec as [$key, $label, $icon, $patterns]) {
            if (!isset($by[$key]) || !self::allowed($by[$key]['gate'])) {
                continue;
            }

            $tabs[] = [
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'url' => $by[$key]['url'],
                'active' => self::matches($patterns),
                'badge' => match (true) {
                    $key === 'fees' && self::owesMoney() => __('nav_fees_due'),
                    $key === 'class-routine' && self::liveClasses() > 0 => __('A class is on now'),
                    default => null,
                },
            ];
        }

        return $tabs;
    }

    /**
     * Everything the bar does not already reach directly.
     *
     * Grouped as the sheet shows it. A student on Attendance sees Classes lit
     * in the bar; Attendance itself is here, which is where they go to return
     * to it.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function moreGroups(): array
    {
        $inBar = array_column(self::tabs(), 'key');

        $labels = [
            'academics' => __('nav_group_academics'),
            'results' => __('nav_group_results'),
            'money' => __('nav_group_money'),
            'library' => __('nav_group_library'),
            'school' => __('nav_group_school'),
            'account' => __('nav_group_account'),
        ];

        $groups = [];

        foreach (self::available() as $item) {
            if (in_array($item['key'], $inBar, true) || $item['group'] === 'home') {
                continue;
            }

            $item['active'] = self::matches($item['patterns']);
            $groups[$labels[$item['group']] ?? $item['group']][] = $item;
        }

        return $groups;
    }

    /**
     * The screens beside the one the student is on.
     *
     * A phone has no sidebar, so moving from the timetable to attendance meant
     * opening More and finding the line again. These are drawn as a row of
     * links at the top of every page in a section. They are the same
     * destinations as everywhere else, plus the few second-level screens (the
     * class hub's history, the e-library's shelves) only the sidebar reached.
     *
     * Empty for pages that belong to no section: home, messages, profile.
     *
     * @return array<int, array{label:string, icon:string, url:string, active:bool}>
     */
    public static function sections(): array
    {
        $by = array_column(self::available(), null, 'key');

        $pick = function (array $spec) use ($by): array {
            $out = [];

            foreach ($spec as $key => $label) {
                if (!isset($by[$key])) {
                    continue;
                }

                $out[] = [
                    'label' => $label,
                    'icon' => $by[$key]['icon'],
                    'url' => $by[$key]['url'],
                    'patterns' => $by[$key]['patterns'],
                ];
            }

            return $out;
        };

        $leaf = fn (string $label, string $icon, string $route, array $patterns): array => [
            'label' => $label, 'icon' => $icon, 'url' => route($route), 'patterns' => $patterns,
        ];

        if (self::matches(['student/e-library*', 'student/library*'])) {
            $links = array_merge([
                $leaf(__('E-Library'), 'fas fa-book-reader', 'student.e-library.index',
                    ['student/e-library', 'student/e-library/category*']),
                $leaf(__('Browse'), 'fas fa-search', 'student.e-library.browse',
                    ['student/e-library/browse*', 'student/e-library/search*']),
                $leaf(__('Favorites'), 'fas fa-heart', 'student.e-library.favorites', ['student/e-library/favorites*']),
                $leaf(__('History'), 'fas fa-history', 'student.e-library.history', ['student/e-library/history*']),
                $leaf(__('For you'), 'fas fa-magic', 'student.e-library.ai.recommendations', ['student/e-library/ai/recommendations*']),
                $leaf(__('Insights'), 'fas fa-chart-line', 'student.e-library.ai.insights', ['student/e-library/ai/insights*']),
            ], $pick(['library' => __('Borrowed books')]));
        } elseif (self::matches([
            'student/class-routine*', 'student/class-hub*', 'student/attendance*',
            'student/course-registration*', 'student/assignment*', 'student/exam-routine*',
        ])) {
            $hub = $pick(['class-hub' => __('Class Hub')]);
            $hub[0]['patterns'] = ['student/class-hub', 'student/class-hub/session*', 'student/class-hub/live*'];

            $links = array_merge(
                $pick(['class-routine' => __('Timetable')]),
                $hub,
                [
                    $leaf(__('Past classes'), 'fas fa-history', 'student.class-hub.history', ['student/class-hub/history*']),
                    $leaf(__('My notes'), 'fas fa-sticky-note', 'student.class-hub.my-notes', ['student/class-hub/my-notes*']),
                ],
                $pick([
                    'attendance' => __('Attendance'),
                    'assignment' => __('Assignments'),
                    'exam-routine' => __('Exam timetable'),
                    'course-registration' => __('Registration'),
                ])
            );
        } elseif (self::matches([
            'student/exam-results*', 'student/transcript*', 'student/resit*',
            'student/form-a2*', 'student/form-a3*',
        ])) {
            $links = $pick([
                'exam-results' => __('Exam Results'),
                'transcript' => trans_choice('module_transcript', 1),
                'resit' => __('Resits'),
                'form-a2' => __('Form A2'),
                'form-a3' => __('Form A3'),
            ]);
        } elseif (self::matches([
            'student/fees*', 'student/payment-plan*', 'student/manual-payment*',
            'student/multi-payment*', 'student/installment-payment*',
        ])) {
            $links = $pick([
                'fees' => __('My fees'),
                'manual-payment' => __('Receipts'),
                'multi-payment' => __('Pay several'),
                'payment-plan' => __('Payment Plans'),
            ]);
        } else {
            return [];
        }

        return array_map(fn (array $l) => [
            'label' => $l['label'],
            'icon' => $l['icon'],
            'url' => $l['url'],
            'active' => self::matches($l['patterns']),
        ], $links);
    }

    /**
     * Is anything still owed on the enrolment the student is looking at?
     *
     * One exists() on an indexed column, memoised, because the bar renders on
     * every page of the portal. A dot rather than a figure: the figure belongs
     * on the Fees screen, and counting rows costs more than asking whether
     * there is one.
     */
    public static function owesMoney(): bool
    {
        if (self::$owes !== null) {
            return self::$owes;
        }

        // The key SelectEnrollmentMiddleware writes. This used to read a key
        // nothing ever set, so the dot never lit for anyone.
        $enrollment = session('selected_enrollment_id');

        if (!$enrollment) {
            return self::$owes = false;
        }

        return self::$owes = \App\Models\Fee::where('student_enroll_id', $enrollment)
            ->whereIn('status', [0, 2])     // unpaid, part paid; 3 is cancelled
            ->exists();
    }

    /**
     * How many of the student's classes are on at this moment.
     *
     * The class hub's own rule: programme, semester and year of the enrolment,
     * and either the whole year group or the student's section.
     */
    public static function liveClasses(): int
    {
        if (self::$live !== null) {
            return self::$live;
        }

        $enrollment = session('selected_enrollment_id')
            ? \App\Models\StudentEnroll::find(session('selected_enrollment_id'))
            : null;

        if (!$enrollment) {
            return self::$live = 0;
        }

        return self::$live = \App\Models\ClassSession::where('status', 'in_progress')
            ->where('program_id', $enrollment->program_id)
            ->where('semester_id', $enrollment->semester_id)
            ->where('session_id', $enrollment->session_id)
            ->where(fn ($q) => $q->whereNull('section_id')->orWhere('section_id', $enrollment->section_id))
            ->count();
    }

    /** Forget what was memoised — for a test that renders twice. */
    public static function forget(): void
    {
        self::$gates = null;
        self::$owes = null;
        self::$live = null;
    }

    /**
     * Is this panel switched on?
     *
     * Read once per request rather than once per item: the sidebar's own
     * helper queries the fields table for every entry it draws.
     *
     * A gate whose row does not exist is treated as OPEN. The sidebar's
     * `panel('x')->status` would fatal on a missing row, which is not
     * behaviour worth reproducing, and `panel_exam_result` is already handled
     * that way there deliberately.
     */
    protected static function allowed(?string $slug): bool
    {
        if ($slug === null) {
            return true;
        }

        if (self::$gates === null) {
            self::$gates = Field::where('slug', 'like', 'panel_%')
                ->pluck('status', 'slug')
                ->map(fn ($status) => (int) $status === 1)
                ->all();
        }

        return self::$gates[$slug] ?? true;
    }

    /** @param array<int, string> $patterns */
    protected static function matches(array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (Request::is($pattern)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, string> $patterns */
    protected static function item(string $key, string $label, string $icon, string $route,
                                   array $patterns, ?string $gate, string $group): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'route' => $route,
            'url' => route($route),
            'patterns' => $patterns,
            'gate' => $gate,
            'group' => $group,
        ];
    }
}
