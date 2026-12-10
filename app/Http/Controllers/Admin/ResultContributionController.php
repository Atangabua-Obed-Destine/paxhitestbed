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
use App\Services\StaffAssignmentService;
use Illuminate\Support\Facades\DB;

class ResultContributionController extends Controller
{
    protected $title, $route, $view, $path, $access;
    
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title = trans_choice('module_result_contribution', 1);
        $this->route = 'admin.result-contribution';
        $this->view = 'admin.result-contribution';
        $this->access = 'result-contribution';


        $this->middleware('permission:'.$this->access.'-view');
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['access'] = $this->access;

        // Filter setup
        $data['selected_faculty'] = $faculty = $request->faculty ?? '0';
        $data['selected_program'] = $program = $request->program ?? '0';
        $data['selected_subject'] = $subject = $request->subject ?? '0';

        // Search Filter
        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();
        $data['programs'] = collect();
        $data['subjects'] = collect();

        if($faculty !== '0'){
            $data['programs'] = Program::where('faculty_id', $faculty)->where('status', '1')->orderBy('title', 'asc')->get();
        }

        if($program !== '0'){
            $subjects = Subject::where('status', '1');
            $subjects->with('programs')->whereHas('programs', function ($query) use ($program){
                $query->where('program_id', $program);
            });
            $data['subjects'] = $subjects->orderBy('code', 'asc')->get();

            // Build configuration status for all subjects in this program
            $configStatus = [];
            foreach ($data['subjects'] as $subj) {
                $isConfigured = \App\Services\ResultContributionService::isConfigured($subj->id);
                $configStatus[] = [
                    'id' => $subj->id,
                    'code' => $subj->code,
                    'title' => $subj->title,
                    'configured' => $isConfigured,
                ];
            }
            $data['subject_config_status'] = $configStatus;
            $data['unconfigured_count'] = collect($configStatus)->where('configured', false)->count();
            $data['configured_count'] = collect($configStatus)->where('configured', true)->count();
        }

        // Courses with students this year and no distribution: their lecturers cannot submit marks
        $current = Session::where('current', 1)->first();
        $data['missing'] = collect();
        if ($current) {
            $visible = StaffAssignmentService::filterPrograms(Program::query())->pluck('title', 'id');
            $data['missing'] = \App\Services\ResultContributionService::missing((int) $current->id, $visible->keys()->all())
                ->map(function ($c) use ($visible) {
                    $c->program_names = collect($c->programs)->map(fn ($id) => $visible[$id] ?? null)->filter()->values()->all();
                    $c->first_program = Program::find($c->programs[0]);

                    return $c;
                });
            $data['session_title'] = $current->title;
            $data['active_exams'] = ExamType::where('status', '1')->orderBy('id', 'asc')->get();
            $data['suggested'] = \App\Services\ResultContributionService::mostUsed();
        }

        // Get data if subject is selected
        if($subject !== '0'){
            $data['row'] = ResultContribution::where('subject_id', $subject)->where('status', '1')->first();
            $data['exams'] = ExamType::orderBy('id', 'asc')->get();
            
            // Get exam type contributions for this subject
            $data['exam_contributions'] = ExamTypeContribution::where('subject_id', $subject)->get()->keyBy('exam_type_id');

            // The same course in other programmes (its course group), each with
            // its own distribution: shown so the user can copy this one to them
            // when, and only when, they should match.
            $siblings = array_values(array_diff(\App\Services\Academic\CourseGroups::memberIds((int) $subject), [(int) $subject]));
            $data['group_siblings'] = $siblings ? \App\Models\Subject::whereIn('id', $siblings)->orderBy('code')->get(['id', 'code', 'title']) : collect();
        }

        return view($this->view.'.index', $data);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        // Field Validation
        $request->validate([
            'subject' => 'required',
            'attendances' => 'required|numeric',
            'assignments' => 'required|numeric',
            'activities' => 'required|numeric',
            'contributions' => 'required',
        ]);


        // Check Contribution Total
        $exam_contributions = 0;
        foreach($request->contributions as $contribution){
            if(!is_numeric($contribution)){
                Flasher::addError(__('msg_your_contribution_is_not_correct'), __('msg_error'));

                return redirect()->back()->withInput();
            }
            else {
                $exam_contributions = $exam_contributions + $contribution;
            }
        }
        $total = $exam_contributions + (float) $request->attendances + (float) $request->assignments + (float) $request->activities;
        if (abs($total - 100) > 0.01) {

            Flasher::addError(__('The parts add up to :total%. They must make 100%.', ['total' => round($total, 2)]), __('msg_error'));

            return redirect()->back()->withInput();
        }



        // Programmes set their own mark distribution, even for a course they
        // share through a course group. It is copied to the group's other
        // codes only when the user ticks "apply to the other programmes".
        $courseIds = $request->boolean('apply_to_group')
            ? \App\Services\Academic\CourseGroups::memberIds((int) $request->subject)
            : [(int) $request->subject];
        $weights = collect($request->exams)->mapWithKeys(fn ($exam, $key) => [(int) $exam => (float) $request->contributions[$key]])->all();

        foreach ($courseIds as $subject_id) {
            $this->saveDistribution((int) $subject_id, (float) $request->attendances, (float) $request->assignments, (float) $request->activities, $weights);
        }

        if (count($courseIds) > 1) {
            Flasher::addInfo(__('Saved for the whole course group: :codes.', ['codes' => \App\Models\Subject::whereIn('id', $courseIds)->orderBy('code')->pluck('code')->implode(', ')]), __('msg_success'));
        }


        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * One distribution for several courses at once: the courses with students
     * this year that have none yet, as ticked on the list.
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

        // only courses that still have none and that this person may set up: a stale or forged list changes nothing else
        $current = Session::where('current', 1)->first();
        $allowed = $current
            ? \App\Services\ResultContributionService::missing((int) $current->id, StaffAssignmentService::filterPrograms(Program::query())->pluck('id')->all())->pluck('subject_id')
            : collect();
        $courses = collect($request->courses)->map(fn ($id) => (int) $id)->intersect($allowed)->unique()->values();
        if ($courses->isEmpty()) {
            Flasher::addError(__('These courses already have a mark distribution. Nothing was changed.'), __('msg_error'));

            return redirect()->back();
        }

        DB::transaction(function () use ($courses, $weights, $request) {
            foreach ($courses as $id) {
                $this->saveDistribution($id, (float) $request->attendances, (float) $request->assignments, (float) $request->activities, $weights);
            }
        });

        $codes = Subject::whereIn('id', $courses)->orderBy('code')->pluck('code');
        Flasher::addSuccess(trans_choice('{1} Mark distribution set for :codes. Its lecturer can now submit marks.|[2,*] Mark distribution set for :count courses. Their lecturers can now submit marks.', $codes->count(), ['count' => $codes->count(), 'codes' => $codes->implode(', ')]), __('msg_success'));

        return redirect()->route($this->route.'.index');
    }

    /**
     * Save one course's distribution and bring this year's marks in line with it.
     *
     * @param  array<int, float>  $examWeights  exam_type_id => %
     */
    protected function saveDistribution(int $subjectId, float $attendances, float $assignments, float $activities, array $examWeights): void
    {
        $contribution = ResultContribution::where('subject_id', $subjectId)->first() ?: new ResultContribution;
        $contribution->subject_id = $subjectId;
        $contribution->attendances = $attendances;
        $contribution->assignments = $assignments;
        $contribution->activities = $activities;
        $contribution->status = 1;
        $contribution->save();

        foreach ($examWeights as $examTypeId => $weight) {
            ExamTypeContribution::updateOrCreate(['subject_id' => $subjectId, 'exam_type_id' => $examTypeId], ['contribution' => $weight]);
        }

        // The exams table keeps a copy of each weight: bring this year's in line,
        // so results, previews and publishing use the new one.
        $currentSession = Session::where('current', 1)->where('status', 1)->first();
        if ($currentSession) {
            foreach ($examWeights as $examTypeId => $weight) {
                Exam::where('subject_id', $subjectId)->where('exam_type_id', $examTypeId)
                    ->whereHas('studentEnroll', fn ($q) => $q->where('session_id', $currentSession->id))
                    ->update(['contribution' => $weight]);
            }
            \App\Services\ExamMarksSyncService::syncAllForSubject($subjectId, $currentSession->id);
        }
    }
}
