<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Flasher\Laravel\Facade\Flasher;
use App\Models\ResultContribution;
use App\Models\ExamTypeContribution;
use App\Models\Exam;
use App\Models\Session;
use Illuminate\Http\Request;
use App\Models\ExamType;
use App\Models\Subject;
use App\Models\Faculty;
use App\Models\Program;
use App\Services\ResultContributionService as Rules;
use App\Services\StaffAssignmentService;
use Illuminate\Support\Facades\DB;

/**
 * Mark distribution: how a course's final mark is made up.
 *
 * A rule is for all the programmes that take a course, or for one of them
 * (a shared course weighed differently by one school), and holds from an
 * academic year on. Saving starts the rule in the current year; the years
 * before keep the rule they were marked under, so a change never rewrites
 * past results.
 */
class ResultContributionController extends Controller
{
    protected $title, $route, $view, $path, $access;

    public function __construct()
    {
        $this->title = trans_choice('module_result_contribution', 1);
        $this->route = 'admin.result-contribution';
        $this->view = 'admin.result-contribution';
        $this->access = 'result-contribution';

        $this->middleware('permission:'.$this->access.'-view');
    }

    public function index(Request $request)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        // Filter setup
        $data['selected_faculty'] = $faculty = $request->faculty ?? '0';
        $data['selected_program'] = $program = $request->program ?? '0';
        $data['selected_subject'] = $subject = $request->subject ?? '0';

        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['programs'] = collect();
        $data['subjects'] = collect();

        $current = Session::where('current', 1)->first();
        $currentId = $current ? (int) $current->id : null;
        $data['session_title'] = $current->title ?? '';

        if ($faculty !== '0') {
            $data['programs'] = Program::where('faculty_id', $faculty)->where('status', '1')->orderBy('title', 'asc')->get();
        }

        if ($program !== '0') {
            $data['subjects'] = Subject::where('status', '1')->whereHas('programs', fn ($q) => $q->where('program_id', $program))->orderBy('code', 'asc')->get();

            // Configuration status of this programme's courses: its own rule, this year
            $configStatus = [];
            foreach ($data['subjects'] as $subj) {
                $configStatus[] = [
                    'id' => $subj->id,
                    'code' => $subj->code,
                    'title' => $subj->title,
                    'configured' => Rules::isConfigured($subj->id, (int) $program, $currentId),
                ];
            }
            $data['subject_config_status'] = $configStatus;
            $data['unconfigured_count'] = collect($configStatus)->where('configured', false)->count();
            $data['configured_count'] = collect($configStatus)->where('configured', true)->count();
        }

        // Courses with students this year and no distribution for their programme,
        // within the faculty or programme chosen above
        $data['missing'] = collect();
        if ($currentId) {
            $scope = $this->scopePrograms($faculty, $program);
            $names = Program::whereIn('id', $scope)->pluck('title', 'id');
            $filtered = $faculty !== '0' || $program !== '0';
            $data['missing'] = Rules::missing($currentId, $scope)->map(function ($c) use ($names, $scope, $filtered) {
                $c->program_names = collect($c->programs)->map(fn ($id) => $names[$id] ?? null)->filter()->values()->all();
                $c->first_program = Program::find($c->programs[0]);
                // taken by programmes outside the chosen faculty or programme: set for these only
                $c->shared = $filtered && (bool) array_diff(DB::table('program_subject')->where('subject_id', $c->subject_id)->pluck('program_id')->map(fn ($p) => (int) $p)->all(), $scope);

                return $c;
            });
            $data['scope_label'] = $program !== '0' ? optional(Program::find($program))->title
                : ($faculty !== '0' ? optional(Faculty::find($faculty))->title : null);
            $data['active_exams'] = ExamType::where('status', '1')->orderBy('id', 'asc')->get();
            $scopeCourses = DB::table('program_subject')->whereIn('program_id', $scope)->distinct()->pluck('subject_id')->all();
            $data['suggested'] = Rules::mostUsed($scopeCourses, $scope) ?? Rules::mostUsed();
        }

        if ($subject !== '0') {
            $data['exams'] = ExamType::orderBy('id', 'asc')->get();
            $data['subject_model'] = Subject::find($subject);

            // the programmes that take this course and that this person may see
            $visible = StaffAssignmentService::filterPrograms(Program::query())->pluck('id')->all();
            $data['course_programs'] = Program::whereIn('id', DB::table('program_subject')->where('subject_id', $subject)->pluck('program_id'))
                ->whereIn('id', $visible)->orderBy('title')->get(['id', 'title']);
            $versions = Rules::versions((int) $subject);

            // which programmes the form is for: chosen, or the filter's programme when it has its own rule
            $scopeId = (int) $request->input('scope', 0);
            if (!$request->has('scope') && $program !== '0' && $versions->contains('program_id', (int) $program)) {
                $scopeId = (int) $program;
            }
            if ($scopeId && !$data['course_programs']->contains('id', $scopeId)) {
                $scopeId = 0;
            }
            $data['scope'] = $scopeId;

            // the rule that applies now to the chosen programmes: their own, or the one for all
            $now = Rules::resolve((int) $subject, $scopeId ?: null, $currentId);
            $own = $now && ($now['program_id'] ?? null) === ($scopeId ?: null);
            $data['form'] = [
                'attendances' => $now && $now['rc'] ? (float) $now['rc']->attendances : null,
                'assignments' => $now && $now['rc'] ? (float) $now['rc']->assignments : null,
                'activities' => $now && $now['rc'] ? (float) $now['rc']->activities : null,
                'exams' => $now ? $now['exams']->map(fn ($e) => (float) $e->contribution)->all() : [],
            ];
            $data['form_inherited'] = $now && !$own; // the programme has none of its own yet
            $data['configured_now'] = (bool) $now;

            // every rule of the course, newest first, for the list under the form
            $programNames = Program::pluck('title', 'id');
            $sessionNames = Session::pluck('title', 'id');
            $data['rules'] = $versions->sortBy([
                fn ($a, $b) => ($a['program_id'] === null) <=> ($b['program_id'] === null),
                fn ($a, $b) => Rules::sessionKey($b['from_session_id']) <=> Rules::sessionKey($a['from_session_id']),
            ])->map(fn ($v) => [
                'program_id' => $v['program_id'],
                'from_session_id' => $v['from_session_id'],
                'who' => $v['program_id'] ? ($programNames[$v['program_id']] ?? '#' . $v['program_id']) : __('All programmes'),
                'from' => $v['from_session_id'] ? __('from :year', ['year' => $sessionNames[$v['from_session_id']] ?? '']) : __('since the start'),
                'parts' => $this->describe($v),
                'removable' => $v['from_session_id'] !== null && $v['from_session_id'] === $currentId,
            ])->values();

            // The same course in other programmes (its course group), each with
            // its own distribution: shown so the user can copy this one to them
            // when, and only when, they should match.
            $siblings = array_values(array_diff(\App\Services\Academic\CourseGroups::memberIds((int) $subject), [(int) $subject]));
            $data['group_siblings'] = $siblings ? Subject::whereIn('id', $siblings)->orderBy('code')->get(['id', 'code', 'title']) : collect();
        }

        return view($this->view.'.index', $data);
    }

    public function store(Request $request)
    {
        $request->validate([
            'subject' => 'required|exists:subjects,id',
            'scope' => 'nullable|integer',
            'attendances' => 'required|numeric|min:0|max:100',
            'assignments' => 'required|numeric|min:0|max:100',
            'activities' => 'required|numeric|min:0|max:100',
            'contributions' => 'required|array',
            'contributions.*' => 'required|numeric|min:0|max:100',
            'exams' => 'required|array',
        ]);

        $total = collect($request->contributions)->sum(fn ($v) => (float) $v) + (float) $request->attendances + (float) $request->assignments + (float) $request->activities;
        if (abs($total - 100) > 0.01) {
            Flasher::addError(__('The parts add up to :total%. They must make 100%.', ['total' => round($total, 2)]), __('msg_error'));

            return redirect()->back()->withInput();
        }

        // for all programmes, or for one programme that takes the course and that this person may see
        $scope = (int) $request->scope ?: null;
        if ($scope && !in_array($scope, $this->programsOf((int) $request->subject), true)) {
            Flasher::addError(__('That programme does not take this course.'), __('msg_error'));

            return redirect()->back()->withInput();
        }

        // Programmes set their own mark distribution, even for a course they
        // share through a course group. It is copied to the group's other
        // codes only when the user ticks "apply to the other programmes".
        $courseIds = $request->boolean('apply_to_group') && !$scope
            ? \App\Services\Academic\CourseGroups::memberIds((int) $request->subject)
            : [(int) $request->subject];
        $weights = collect($request->exams)->mapWithKeys(fn ($exam, $key) => [(int) $exam => (float) ($request->contributions[$key] ?? 0)])->all();

        DB::transaction(function () use ($courseIds, $scope, $weights, $request) {
            foreach ($courseIds as $subject_id) {
                $this->saveDistribution((int) $subject_id, $scope, (float) $request->attendances, (float) $request->assignments, (float) $request->activities, $weights);
            }
        });

        if (count($courseIds) > 1) {
            Flasher::addInfo(__('Saved for the whole course group: :codes.', ['codes' => Subject::whereIn('id', $courseIds)->orderBy('code')->pluck('code')->implode(', ')]), __('msg_success'));
        }
        $year = Session::where('current', 1)->value('title');
        Flasher::addSuccess($year ? __('Saved. It applies from :year on; earlier years keep their own.', ['year' => $year]) : __('msg_updated_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * One distribution for several courses at once: the courses with students
     * this year that have none for their programme, as ticked on the list.
     */
    public function bulk(Request $request)
    {
        $request->validate([
            'courses' => 'required|array|min:1',
            'courses.*' => 'integer|exists:subjects,id',
            'weights' => 'required|array',
            'weights.*' => 'required|numeric|min:0|max:100',
            'attendances' => 'required|numeric|min:0|max:100',
            'assignments' => 'required|numeric|min:0|max:100',
            'activities' => 'required|numeric|min:0|max:100',
        ], ['courses.required' => __('Tick at least one course.')]);

        $types = ExamType::where('status', '1')->pluck('id')->map(fn ($id) => (int) $id);
        $weights = collect($request->weights)->mapWithKeys(fn ($v, $id) => [(int) $id => (float) $v])->only($types->all())->all();
        $total = array_sum($weights) + (float) $request->attendances + (float) $request->assignments + (float) $request->activities;
        if (abs($total - 100) > 0.01) {
            Flasher::addError(__('The parts add up to :total%. They must make 100%.', ['total' => round($total, 2)]), __('msg_error'));

            return redirect()->back()->withInput();
        }

        // only courses still without one in the chosen faculty or programme, that this
        // person may set up: a stale or forged list changes nothing else
        $currentId = Rules::currentSessionId();
        $scope = $this->scopePrograms((string) ($request->faculty ?? '0'), (string) ($request->program ?? '0'));
        $missing = $currentId ? Rules::missing($currentId, $scope)->keyBy('subject_id') : collect();
        $courses = collect($request->courses)->map(fn ($id) => (int) $id)->unique()->filter(fn ($id) => $missing->has($id))->values();
        if ($courses->isEmpty()) {
            Flasher::addError(__('These courses already have a mark distribution. Nothing was changed.'), __('msg_error'));

            return redirect()->back();
        }

        DB::transaction(function () use ($courses, $missing, $scope, $weights, $request) {
            foreach ($courses as $id) {
                // a course only the chosen programmes take gets one rule for all of them;
                // a course shared with others gets a rule for each chosen programme lacking one
                $takers = DB::table('program_subject')->where('subject_id', $id)->pluck('program_id')->map(fn ($p) => (int) $p)->all();
                $targets = array_diff($takers, $scope) ? $missing[$id]->programs : [null];
                foreach ($targets as $programId) {
                    $this->saveDistribution($id, $programId, (float) $request->attendances, (float) $request->assignments, (float) $request->activities, $weights);
                }
            }
        });

        $codes = Subject::whereIn('id', $courses)->orderBy('code')->pluck('code');
        Flasher::addSuccess(trans_choice('{1} Mark distribution set for :codes. Its lecturer can now submit marks.|[2,*] Mark distribution set for :count courses. Their lecturers can now submit marks.', $codes->count(), ['count' => $codes->count(), 'codes' => $codes->implode(', ')]), __('msg_success'));

        return redirect()->route($this->route.'.index', array_filter(['faculty' => $request->faculty, 'program' => $request->program]));
    }

    /**
     * Take back a rule started this year (one set by mistake). A rule older
     * than this year was used for past results and stays.
     */
    public function remove(Request $request)
    {
        $request->validate(['subject' => 'required|exists:subjects,id', 'program_id' => 'nullable|integer']);
        $subjectId = (int) $request->subject;
        $programId = (int) $request->program_id ?: null;
        $currentId = Rules::currentSessionId();
        if ($programId && !in_array($programId, $this->programsOf($subjectId), true)) {
            abort(403);
        }

        DB::transaction(function () use ($subjectId, $programId, $currentId) {
            ResultContribution::where('subject_id', $subjectId)->where('program_id', $programId)->where('from_session_id', $currentId)->delete();
            ExamTypeContribution::where('subject_id', $subjectId)->where('program_id', $programId)->where('from_session_id', $currentId)->delete();
            $this->refreshThisYear($subjectId);
        });

        Flasher::addSuccess(__('Removed. This year goes back to the rule before it.'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Save one course's distribution for all its programmes (null) or one,
     * from the current year on, and bring this year's marks in line with it.
     *
     * @param  array<int, float>  $examWeights  exam_type_id => %
     */
    protected function saveDistribution(int $subjectId, ?int $programId, float $attendances, float $assignments, float $activities, array $examWeights): void
    {
        $currentId = Rules::currentSessionId();

        // the same as the rule already in force for these programmes: nothing to start
        $now = Rules::versions($subjectId)->where('program_id', $programId)
            ->filter(fn ($v) => $v['from_session_id'] === null || Rules::sessionKey($v['from_session_id']) <= Rules::sessionKey($currentId))
            ->sortByDesc(fn ($v) => $v['from_session_id'] === null ? '' : Rules::sessionKey($v['from_session_id']))->first();
        if ($now && $now['rc'] && abs((float) $now['rc']->attendances - $attendances) < 0.01 && abs((float) $now['rc']->assignments - $assignments) < 0.01
            && abs((float) $now['rc']->activities - $activities) < 0.01
            && collect($examWeights)->every(fn ($w, $type) => abs((float) optional($now['exams']->get($type))->contribution - $w) < 0.01)) {
            return;
        }

        $contribution = ResultContribution::firstOrNew(['subject_id' => $subjectId, 'program_id' => $programId, 'from_session_id' => $currentId, 'status' => 1]);
        $contribution->attendances = $attendances;
        $contribution->assignments = $assignments;
        $contribution->activities = $activities;
        $contribution->save();

        foreach ($examWeights as $examTypeId => $weight) {
            ExamTypeContribution::updateOrCreate(
                ['subject_id' => $subjectId, 'program_id' => $programId, 'from_session_id' => $currentId, 'exam_type_id' => $examTypeId],
                ['contribution' => $weight]
            );
        }

        $this->refreshThisYear($subjectId);
    }

    /**
     * The exams table keeps a copy of each weight: bring this year's in line
     * with each student's rule, then recompute their course results. Earlier
     * years are not touched.
     */
    protected function refreshThisYear(int $subjectId): void
    {
        $currentId = Rules::currentSessionId();
        if (!$currentId) {
            return;
        }
        $rows = Exam::where('exams.subject_id', $subjectId)->join('student_enrolls as e', 'e.id', '=', 'exams.student_enroll_id')
            ->where('e.session_id', $currentId)->get(['exams.*', 'e.program_id as rule_program_id']);
        $rules = [];
        foreach ($rows as $row) {
            $rule = $rules[$row->rule_program_id] ??= Rules::resolve($subjectId, (int) $row->rule_program_id, $currentId);
            $weight = $rule ? optional($rule['exams']->get((int) $row->exam_type_id))->contribution : null;
            if ($weight !== null && (abs((float) $row->contribution - (float) $weight) > 0.001 || ((float) $weight > 0 && abs((float) $row->marks - (float) $weight) > 0.001))) {
                // saved through the model: its "out of" follows the weight and a typed mark keeps its percentage (ExamObserver::saving)
                $row->offsetUnset('rule_program_id');
                $row->contribution = (float) $weight;
                $row->save();
            }
        }
        \App\Services\ExamMarksSyncService::syncAllForSubject($subjectId, $currentId);
    }

    /** The programmes this person may see within the chosen faculty or programme. */
    protected function scopePrograms(string $faculty, string $program): array
    {
        return StaffAssignmentService::filterPrograms(Program::query())
            ->when($program !== '0', fn ($q) => $q->where('id', $program))
            ->when($program === '0' && $faculty !== '0', fn ($q) => $q->where('faculty_id', $faculty))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return int[] the programmes that take a course and that this person may see */
    protected function programsOf(int $subjectId): array
    {
        $visible = StaffAssignmentService::filterPrograms(Program::query())->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_intersect(DB::table('program_subject')->where('subject_id', $subjectId)->pluck('program_id')->map(fn ($id) => (int) $id)->all(), $visible));
    }

    /** "Final Exam 60 · CA 40 · Attendance 0" */
    protected function describe(array $v): string
    {
        static $titles = null;
        $titles ??= ExamType::pluck('title', 'id');
        $parts = $v['exams']->sortKeys()->map(fn ($e, $type) => ($titles[$type] ?? '?') . ' ' . rtrim(rtrim(number_format((float) $e->contribution, 2), '0'), '.'))->values()->all();
        if ($v['rc']) {
            foreach ([__('field_attendance') => $v['rc']->attendances, __('field_assignment') => $v['rc']->assignments, __('field_activities') => $v['rc']->activities] as $label => $w) {
                if ((float) $w > 0) {
                    $parts[] = $label . ' ' . rtrim(rtrim(number_format((float) $w, 2), '0'), '.');
                }
            }
        }

        return implode(' · ', $parts);
    }
}
