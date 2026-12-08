<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use App\Models\CourseRegistrationDeadline;
use App\Models\Session;
use App\Models\Program;
use App\Models\StudentEnroll;
use Illuminate\Support\Facades\Auth;

class SessionController extends Controller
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
        $this->title = trans_choice('module_session', 1);
        $this->route = 'admin.session';
        $this->view = 'admin.session';
        $this->path = 'session';
        $this->access = 'session';


        $this->middleware('permission:'.$this->access.'-view|'.$this->access.'-create|'.$this->access.'-edit|'.$this->access.'-delete', ['only' => ['index','show']]);
        $this->middleware('permission:'.$this->access.'-create', ['only' => ['create','store','current']]);
        $this->middleware('permission:'.$this->access.'-edit', ['only' => ['edit','update','current','toggleApplications','toggleProgression','progressionNote','registrationDeadline']]);
        $this->middleware('permission:'.$this->access.'-delete', ['only' => ['destroy']]);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;

        $data['programs'] = Program::where('status', '1')
                            ->orderBy('title', 'asc')->get();
        $data['rows'] = Session::orderBy('id', 'desc')->get();

        // Course registration deadlines, one chip per session and semester
        // type, with how many students of that type have registered nothing -
        // the number that tells the admin who a closed deadline has caught.
        $data['deadlines'] = CourseRegistrationDeadline::all()
            ->keyBy(fn ($d) => $d->session_id . ':' . $d->semester_type);
        $data['registrationCounts'] = $this->registrationCounts($data['rows']);

        // And by when lecturers submit their marks, per semester and exam type.
        $data['marksTypes'] = \App\Models\ExamType::where('status', '1')->orderBy('is_final')->orderBy('title')->get();
        $data['marksDeadlines'] = \App\Models\MarksDeadline::with(['examType', 'setter'])->get()
            ->keyBy(fn ($d) => $d->session_id . ':' . $d->semester_type . ':' . $d->exam_type_id);

        return view($this->view.'.index', $data);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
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
            'title' => 'required|max:191|unique:sessions,title',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'programs' => 'required',
        ]);

        // Insert Data
        $session = new Session;
        $session->title = $request->title;
        $session->start_date = $request->start_date;
        $session->end_date = $request->end_date;
        $session->current = 1;
        $session->applications_open = $request->boolean('applications_open');
        $session->save();

        // Unset current
        Session::where('id', '!=', $session->id)->update([
            'current' => 0
        ]);

        $session->programs()->attach($request->programs);


        Flasher::addSuccess(__('msg_created_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Session $session)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(Session $session)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Session $session)
    {
        // Field Validation
        $request->validate([
            'title' => 'required|max:191|unique:sessions,title,'.$session->id,
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'programs' => 'required',
        ]);

        // Update Data
        $session->title = $request->title;
        $session->start_date = $request->start_date;
        $session->end_date = $request->end_date;
        $session->status = $request->status;
        $session->applications_open = $request->boolean('applications_open');
        $session->save();

        $session->programs()->sync($request->programs);


        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(Session $session)
    {
        // student_enrolls cascades on this column, inside MySQL, so a delete
        // here would erase every enrolment attached to it without a single
        // audit row - and the students would vanish from the student list.
        $refusals = app(\App\Services\AcademicDependencyGuard::class)->blockers($session);

        if ($refusals !== []) {
            Flasher::addError(implode(' ', $refusals), __('msg_error'));

            return redirect()->back();
        }

        // Delete Data
        $session->programs()->detach();
        $session->delete();

        Flasher::addSuccess(__('msg_deleted_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function current($id)
    {
        // A recorded year is a past year copied in from the school's records
        // (Admission > Data migration). Made current, it would become the year
        // progression, fees and registration all act on.
        if (Session::where('id', $id)->where('is_recorded', true)->exists()) {
            Flasher::addError(__('A recorded past year cannot be made the current year.'), __('msg_error'));

            return redirect()->back();
        }

        // Set current
        Session::where('id', '=', $id)->update([
            'current' => 1,
            'status' => 1
        ]);

        // Unset current
        Session::where('id', '!=', $id)->update([
            'current' => 0
        ]);


        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->back();
    }

    /**
     * One-click open/close of online applications for a session (intake).
     */
    public function toggleApplications($id)
    {
        $session = Session::findOrFail($id);
        $session->applications_open = !$session->applications_open;
        $session->save();

        Flasher::addSuccess(
            $session->applications_open
                ? __('Applications are now OPEN for this intake.')
                : __('Applications are now CLOSED for this intake.'),
            __('msg_success')
        );

        return redirect()->back();
    }

    /**
     * Open or close this academic year to students progressing into it.
     *
     * Closed while the year's courses are still being set up: without it, a
     * student whose marks are published is invited to move into a year that has
     * no courses in it, and their portal reads as though their programme were
     * over.
     */
    public function toggleProgression($id)
    {
        $session = Session::findOrFail($id);
        $session->progression_open = !$session->progression_open;
        $session->save();

        Flasher::addSuccess(
            $session->progression_open
                ? __('Students can now progress into :session.', ['session' => $session->title])
                : __('Progression into :session is paused. Students are told it is temporary.', ['session' => $session->title]),
            __('msg_success')
        );

        return redirect()->back();
    }

    /**
     * Set, move or remove the course registration deadline for one semester
     * type of this academic year.
     *
     * Moving the date later is how an extension is granted; removing the row
     * puts registration back to the way it was before any deadline existed.
     */
    public function registrationDeadline(Request $request, $id)
    {
        $session = Session::findOrFail($id);

        $data = $request->validate([
            'semester_type' => 'required|in:1,2',
            'remove' => 'nullable|boolean',
            'closes_at' => 'required_unless:remove,1|nullable|date',
            'note' => 'nullable|string|max:191',
        ]);

        $type = (int) $data['semester_type'];
        $label = CourseRegistrationDeadline::typeLabel($type);

        if ($request->boolean('remove')) {
            CourseRegistrationDeadline::where('session_id', $session->id)
                ->where('semester_type', $type)
                ->delete();

            Flasher::addSuccess(__('The :type course registration deadline for :session has been removed. Registration is open with no deadline.', [
                'type' => $label, 'session' => $session->title,
            ]), __('msg_success'));

            return redirect()->back();
        }

        $deadline = CourseRegistrationDeadline::firstOrNew([
            'session_id' => $session->id,
            'semester_type' => $type,
        ]);

        $deadline->closes_at = \Carbon\Carbon::parse($data['closes_at']);
        $deadline->note = $request->filled('note') ? trim($data['note']) : null;
        $deadline->set_by = Auth::id();
        $deadline->save();

        Flasher::addSuccess(
            $deadline->isPast()
                ? __(':type course registration for :session is closed as of :when.', [
                    'type' => $label, 'session' => $session->title, 'when' => $deadline->closesAtLabel(),
                ])
                : __(':type students in :session must register by :when (:left).', [
                    'type' => $label, 'session' => $session->title, 'when' => $deadline->closesAtLabel(), 'left' => $deadline->countdown(),
                ]),
            __('msg_success')
        );

        return redirect()->back();
    }

    /**
     * For each session and semester type: how many students are enrolled and
     * how many of them have registered nothing yet.
     *
     * @return array<string, array{total: int, unregistered: int}>
     */
    protected function registrationCounts($sessions): array
    {
        $counts = [];

        foreach ($sessions as $session) {
            foreach ([CourseRegistrationDeadline::TYPE_FIRST, CourseRegistrationDeadline::TYPE_SECOND] as $type) {
                $reach = StudentEnroll::where('session_id', $session->id)
                    ->whereNotNull('student_id')
                    ->where('status', 1)
                    ->whereHas('semester', fn ($q) => $q->where('semester_type', $type)->where('is_resit', 0));

                $counts[$session->id . ':' . $type] = [
                    'total' => (clone $reach)->count(),
                    'unregistered' => (clone $reach)->doesntHave('subjects')->count(),
                ];
            }
        }

        return $counts;
    }

    /**
     * Set the line students are shown while this year is closed.
     */
    public function progressionNote(Request $request, $id)
    {
        $request->validate([
            'progression_note' => 'nullable|string|max:191',
        ]);

        $session = Session::findOrFail($id);
        $session->progression_note = $request->filled('progression_note')
            ? trim($request->progression_note)
            : null;
        $session->save();

        Flasher::addSuccess(__('Saved. Students will see this while progression is paused.'), __('msg_success'));

        return redirect()->back();
    }
}
