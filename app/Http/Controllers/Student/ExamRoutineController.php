<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use App\Models\StudentEnroll;
use Illuminate\Http\Request;
use App\Models\ExamRoutine;
use App\Models\ExamType;
use App\Models\Session;

class ExamRoutineController extends Controller
{
    protected $title, $route, $view, $path;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title    = trans_choice('module_exam_routine', 1);
        $this->route    = 'student.exam-routine';
        $this->view     = 'student.exam-routine';
        $this->path     = 'exam-routine';
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        //
        $data['title']     = $this->title;
        $data['route']     = $this->route;
        $data['view']      = $this->view;
        $data['path']      = $this->path;


        if(!empty($request->type) || $request->type != null){
            $data['selected_type'] = $type = $request->type;
        }
        else{
            $data['selected_type'] = '0';
        }

        $data['types'] = ExamType::where('status', '1')->orderBy('title', 'asc')->get();
        
        // Get selected enrollment from session (set by SelectEnrollmentMiddleware)
        $selectedEnrollmentId = session('selected_enrollment_id');
        $student_id = Auth::guard('student')->user()->id;
        
        $enroll = null;
        if($selectedEnrollmentId) {
            $enroll = StudentEnroll::where('id', $selectedEnrollmentId)
                            ->where('student_id', $student_id)
                            ->first();
        }
        
        // Fallback: If no enrollment found via session, try current session (backward compatibility)
        if(!$enroll) {
            $session = Session::where('status', '1')->where('current', '1')->first();
            if(isset($session)){
                $enroll = StudentEnroll::where('student_id', $student_id)
                                ->where('session_id', $session->id)
                                ->orderBy('id', 'desc')
                                ->first();
            }
        }

        // Opened with no exam chosen: the next one on the timetable, or the
        // last one there was, instead of an empty list.
        if(isset($enroll) && !$request->has('type')){
            $mine = ExamRoutine::where('status', '1')
                            ->where('session_id', $enroll->session_id)
                            ->where('program_id', $enroll->program_id)
                            ->where('semester_id', $enroll->semester_id)
                            ->where('section_id', $enroll->section_id)
                            ->whereIn('exam_type_id', $data['types']->pluck('id'));

            $type = (clone $mine)->whereDate('date', '>=', now()->toDateString())->orderBy('date')->value('exam_type_id')
                ?? (clone $mine)->orderByDesc('date')->value('exam_type_id');

            if($type){
                $request->merge(['type' => $type]);
                $data['selected_type'] = $type;
            }
        }

        // Exam Routine
        if(isset($enroll) && !empty($request->type)){
        $data['rows'] = ExamRoutine::where('status', '1')
                        ->where('exam_type_id', $request->type)
                        ->where('session_id', $enroll->session_id)
                        ->where('program_id', $enroll->program_id)
                        ->where('semester_id', $enroll->semester_id)
                        ->where('section_id', $enroll->section_id)
                        ->orderBy('date', 'asc')
                        ->orderBy('start_time', 'asc')
                        ->get();
        } else {
            $data['rows'] = collect();
        }


        return view($this->view.'.index', $data);
    }
}
