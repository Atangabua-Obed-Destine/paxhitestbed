<?php

namespace App\Http\Controllers\Admin;

use App\Exports\PerformanceExport;
use App\Http\Controllers\Controller;
use App\Models\PerformanceFollowUp;
use App\Services\Academic\FollowUps;
use App\Services\Academic\MarksReturn;
use App\Services\Academic\Performance;
use App\Services\Academic\PerformanceFindings;
use App\Services\Academic\PerformanceReport;
use App\Services\LetterheadService;
use App\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/**
 * How the students did, before and after the results are published: the best,
 * those who need help, male and female, courses and lecturers, what looks
 * wrong in the marks, and what the school does about it.
 *
 * Whoever may see results sees the school's (a programme head theirs). A
 * lecturer sees the courses they teach.
 */
class PerformanceController extends Controller
{
    public const TABS = ['overview' => 'Overview', 'students' => 'Students', 'courses' => 'Courses', 'lecturers' => 'Lecturers', 'sex' => 'Male and female'];

    public function __construct()
    {
        $this->middleware('permission:' . implode('|', Performance::SEES) . '|exam-marking')->except(['followUps', 'close']);
        $this->middleware('permission:' . implode('|', Performance::SEES))->only(['student', 'print', 'excel']);
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }

    private function page(Performance $of): array
    {
        return [
            'of' => $of, 'findings' => new PerformanceFindings($of), 'may' => FollowUps::may($this->user()), 'open' => FollowUps::openIn($of),
            'staff' => FollowUps::may($this->user()) ? User::where('status', '1')->orderBy('first_name')->get(['id', 'first_name', 'last_name']) : collect(),
        ];
    }

    public function index(Request $request)
    {
        $of = new Performance($request->query(), $this->user());
        $tab = is_string($request->tab) && isset(self::TABS[$request->tab]) ? $request->tab : 'overview';
        if ($of->mine && !in_array($tab, ['overview', 'courses'], true)) {
            $tab = 'overview';
        }
        $data = $this->page($of) + ['title' => __('Performance'), 'tab' => $tab, 'tabs' => $of->mine ? array_intersect_key(self::TABS, ['overview' => 1, 'courses' => 1]) : self::TABS];
        if ($tab === 'students') {
            $lists = $data['findings']->lists();
            $list = is_string($request->list) && isset($lists[$request->list]) ? $request->list : 'best';
            $sex = in_array($request->sex, ['m', 'f'], true) ? $request->sex : null;
            $data += ['lists' => $lists, 'list' => $list, 'sex' => $sex, 'shown' => $sex ? $lists[$list][1]->where('sex', $sex)->values() : $lists[$list][1]];
        }

        return view('admin.performance.index', $data);
    }

    public function course(Request $request, string $course)
    {
        $of = new Performance($request->query(), $this->user());
        $c = $of->courses()->firstWhere('key', $course);
        abort_if($c === null, 404);
        $rows = $of->everyRow()->where('course', $course)->sortBy(fn ($r) => sprintf('%07.2f', 1000 - ($r->mark ?? -1)) . $r->name)->values();

        return view('admin.performance.course', $this->page($of) + [
            'title' => $c->code, 'c' => $c, 'rows' => $rows,
            'lines' => (new PerformanceFindings($of))->all()->flatMap(fn ($f) => $f['lines']->where('course', $course)->map(fn ($l) => $l + ['kind' => $f['title'], 'tone' => $f['tone'], 'about' => $f['about']]))->values(),
            'returns' => $this->user()->canAny(MarksReturn::MAY) && !$of->mine && $of->period !== 'y' ? app(MarksReturn::class)->open($of, $course) : collect(),
        ]);
    }

    public function student(Request $request, int $student)
    {
        $of = new Performance($request->query(), $this->user());
        $mine = $of->everyRow()->where('student', $student);
        abort_if($mine->isEmpty(), 404);
        $programme = $mine->contains('programme', (int) $request->programme) ? (int) $request->programme : $mine->last()->programme;
        $s = $of->students()->firstWhere('key', $student . ':' . $programme)
            // the filters above may leave this student out
            ?? (new Performance(['in' => null, 'level' => null] + $of->link(), $this->user()))->students()->firstWhere('key', $student . ':' . $programme);

        return view('admin.performance.student', $this->page($of) + [
            'title' => $s->name, 's' => $s, 'rows' => $mine->where('programme', $programme)->sortBy('course_code')->values(),
            'risk' => (new PerformanceFindings($of))->atRisk()->firstWhere('key', $s->key), 'averages' => $of->courses()->keyBy('key'),
            'before' => PerformanceFollowUp::with(['assignee', 'session'])->where('student_id', $student)->orderByDesc('id')->get(),
            'semesters' => $of->available()->filter(fn ($a) => !str_starts_with($a->period, 'r'))->sortBy(fn ($a) => $a->session->start_date . $a->period)
                ->map(function ($a) use ($of, $student, $programme) {
                    $p = new Performance(['year' => $a->session_id, 'period' => $a->period, 'stage' => $of->stage], $this->user());
                    $s = $p->students()->firstWhere('key', $student . ':' . $programme);

                    return $s && $s->in ? ['label' => __(Performance::PERIODS[$a->period]) . ' ' . $a->session->title, 's' => $s] : null;
                })->filter()->values(),
        ]);
    }

    public function print(Request $request)
    {
        $of = new Performance($request->query(), $this->user());
        $letterhead = app(LetterheadService::class);

        return Pdf::loadView('admin.performance.pdf', [
            'of' => $of, 'sections' => (new PerformanceReport($of))->sections(true), 'letterhead' => $letterhead->render(true),
            'letterheadStyles' => $letterhead->styles(), 'institution' => $letterhead->institutionName(),
        ])->setPaper('a4', 'portrait')->setOption('isRemoteEnabled', true)->setOption('isHtml5ParserEnabled', true)->setOption('isFontSubsettingEnabled', true)
            ->stream($this->filename($of) . '.pdf');
    }

    public function excel(Request $request)
    {
        $of = new Performance($request->query(), $this->user());

        return Excel::download(new PerformanceExport((new PerformanceReport($of))->sections(false), app(LetterheadService::class)->institutionName(), $of->scopeLine()), $this->filename($of) . '.xlsx');
    }

    private function filename(Performance $of): string
    {
        return 'performance-' . \Illuminate\Support\Str::slug(str_replace('/', '-', $of->session?->title) . ' ' . Performance::PERIODS[$of->period] . ' ' . $of->stage) . '-' . now()->format('Y-m-d');
    }

    /* ── Acting on it ────────────────────────────────────────────── */

    public function follow(Request $request, FollowUps $followUps)
    {
        abort_unless(FollowUps::may($this->user()), 403);
        $about = $request->input('about');
        $request->validate(['about' => ['required', Rule::in(array_keys(PerformanceFollowUp::ACTIONS))]]);
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:200', 'ids.*' => 'string|max:40',
            'action' => ['required', Rule::in(array_keys(PerformanceFollowUp::ACTIONS[$about]))],
            'assigned_to' => ['required', Rule::exists('users', 'id')->where('status', '1')],
            'due_on' => 'nullable|date|after_or_equal:today', 'note' => 'nullable|string|max:2000',
            'tell' => 'nullable|boolean', 'subject' => 'required_if:tell,1|nullable|string|max:190', 'body' => 'required_if:tell,1|nullable|string|max:5000',
        ], ['ids.required' => __('Tick at least one first.'), 'due_on.after_or_equal' => __('Choose a day still to come.')]);

        $of = new Performance((array) $request->input('of', []), $this->user());
        $did = $followUps->start($of, $about, $data['ids'], ['assigned_to' => (int) $data['assigned_to']] + $data,
            $request->boolean('tell') ? ['subject' => $data['subject'], 'body' => $data['body']] : null, $this->user());

        if ($did['made']) {
            Flasher::addSuccess(trim(trans_choice('{1} 1 follow-up started.|[2,*] :count follow-ups started.', $did['made'], ['count' => $did['made']])
                . ($did['told'] ? ' ' . trans_choice('{1} The message was sent.|[2,*] The message was sent to :count people.', $did['told'], ['count' => $did['told']]) : '')), __('msg_success'));
        }
        if ($did['already']) {
            Flasher::addWarning(trans_choice('{1} 1 already had this follow-up open.|[2,*] :count already had this follow-up open.', $did['already'], ['count' => $did['already']]), __('msg_warning'));
        }
        if ($did['failed']) {
            Flasher::addError(__('The message could not be sent. The follow-up is kept.'), __('msg_error'));
        }

        return redirect()->back();
    }

    public function followUps(Request $request)
    {
        $user = $this->user();
        $all = FollowUps::may($user);
        // With no say in the results: only what they were given to do.
        abort_unless($all || PerformanceFollowUp::where('assigned_to', $user->id)->exists(), 403);
        $show = in_array($request->show, ['open', 'closed'], true) ? $request->show : 'open';
        $whose = $all && $request->whose !== 'mine' ? 'all' : 'mine';

        $rows = PerformanceFollowUp::with(['student', 'subject', 'lecturer', 'assignee', 'creator', 'closer', 'session'])
            ->when($whose === 'mine', fn ($q) => $q->where('assigned_to', $user->id))
            ->when($show === 'open', fn ($q) => $q->where('status', PerformanceFollowUp::OPEN)->orderByRaw('due_on is null, due_on'), fn ($q) => $q->where('status', '!=', PerformanceFollowUp::OPEN)->orderByDesc('closed_at'))
            ->orderBy('id')->paginate(50)->withQueryString();

        // Did it help? The student's average now against the day it was decided.
        $now = collect();
        if ($all && $rows->contains(fn ($f) => $f->about === 'student' && $f->figure !== null)) {
            $of = new Performance([], $user);
            $now = $of->students()->where('avg', '!==', null)->keyBy('key')->map(fn ($s) => ['avg' => $s->avg, 'at' => $of->session->id . ':' . $of->period, 'label' => __(Performance::PERIODS[$of->period]) . ' ' . $of->session->title]);
        }

        return view('admin.performance.follow-ups', [
            'title' => __('Follow-ups'), 'rows' => $rows, 'show' => $show, 'whose' => $whose, 'all' => $all, 'now' => $now, 'me' => $user,
            'counts' => ['mine' => PerformanceFollowUp::where('assigned_to', $user->id)->where('status', PerformanceFollowUp::OPEN)->count(), 'all' => $all ? PerformanceFollowUp::where('status', PerformanceFollowUp::OPEN)->count() : 0],
        ]);
    }

    public function close(Request $request, PerformanceFollowUp $followUp, FollowUps $followUps)
    {
        abort_unless(FollowUps::mayClose($followUp, $this->user()), 403);
        $data = $request->validate(['how' => 'required|in:done,dropped', 'outcome' => 'required|string|max:2000'], ['outcome.required' => __('Say in a few words what came of it.')]);
        if ($followUp->status !== PerformanceFollowUp::OPEN) {
            Flasher::addWarning(__('It was already closed.'), __('msg_warning'));

            return redirect()->back();
        }
        $followUps->close($followUp, $data['how'] === 'done', $data['outcome'], $this->user());
        Flasher::addSuccess(__('Follow-up closed.'), __('msg_success'));

        return redirect()->back();
    }

    public function sendBack(Request $request, string $course, MarksReturn $returns)
    {
        abort_unless($this->user()->canAny(MarksReturn::MAY), 403);
        $data = $request->validate([
            'part' => 'required|in:ca,final', 'to' => 'required|array|min:1', 'to.*' => 'integer', 'reason' => 'required|string|max:1000',
            'until' => 'nullable|date|after:now', 'which' => 'required|in:all,some', 'enrols' => 'required_if:which,some|array', 'enrols.*' => 'integer',
        ], ['reason.required' => __('Say what has to be put right.'), 'to.required' => __('Choose who has to put the marks right.'), 'enrols.required_if' => __('Tick the students whose marks go back, or choose the whole class.'), 'until.after' => __('Choose a date and time still to come.')]);
        $of = new Performance((array) $request->input('of', []), $this->user());
        abort_if($of->mine, 403);
        try {
            $did = $returns->send($of, $course, $data['part'], $data['which'] === 'some' ? array_map('intval', $data['enrols']) : null, array_map('intval', $data['to']),
                trim($data['reason']), !empty($data['until']) ? Carbon::parse($data['until']) : null, $this->user());
        } catch (\InvalidArgumentException $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->back()->withInput();
        }
        Flasher::addSuccess(trans_choice('{1} 1 mark sent back. It has to be submitted and checked again.|[2,*] :count marks sent back. They have to be submitted and checked again.', $did['marks'], ['count' => $did['marks']]), __('msg_success'));
        if ($did['message']) {
            Flasher::addWarning($did['message'], __('msg_warning'));
        }

        return redirect()->back();
    }
}
