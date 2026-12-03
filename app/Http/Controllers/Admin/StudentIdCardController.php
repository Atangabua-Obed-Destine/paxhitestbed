<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IdCardSetting;
use Illuminate\Http\Request;
use App\Models\Semester;
use App\Models\Session;
use App\Models\Program;
use App\Models\Section;
use App\Models\Faculty;
use App\Services\StaffAssignmentService;
use App\Models\Student;
use App\Traits\FileUploader;
use ZipArchive;
use Intervention\Image\Facades\Image;

class StudentIdCardController extends Controller
{
    use FileUploader;
    
    protected $title, $route, $view, $path, $access;
    
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title = trans_choice('module_id_card', 1);
        $this->route = 'admin.id-card';
        $this->view = 'admin.id-card';
        $this->path = 'student';
        $this->access = 'student';


        $this->middleware('permission:'.$this->access.'-card');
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
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        if(!empty($request->faculty) || $request->faculty != null){
            $data['selected_faculty'] = $faculty = $request->faculty;
        }
        else{
            $data['selected_faculty'] = $faculty = '0';
        }

        if(!empty($request->program) || $request->program != null){
            $data['selected_program'] = $program = $request->program;
        }
        else{
            $data['selected_program'] = $program = '0';
        }

        if(!empty($request->session) || $request->session != null){
            $data['selected_session'] = $session = $request->session;
        }
        else{
            $data['selected_session'] = $session = '0';
        }

        if(!empty($request->semester) || $request->semester != null){
            $data['selected_semester'] = $semester = $request->semester;
        }
        else{
            $data['selected_semester'] = $semester = '0';
        }

        if(!empty($request->section) || $request->section != null){
            $data['selected_section'] = $section = $request->section;
        }
        else{
            $data['selected_section'] = $section = '0';
        }

        if(!empty($request->student_id) || $request->student_id != null){
            $data['selected_student_id'] = $student_id = $request->student_id;
        }
        else{
            $data['selected_student_id'] = Null;
        }


        // Search Filter
        $facultyQuery = Faculty::where('status', '1')->orderBy('title', 'asc');
        $data['faculties'] = StaffAssignmentService::filterFaculties($facultyQuery)->get();


        if(!empty($request->faculty) && $request->faculty != '0'){
        $data['programs'] = Program::where('faculty_id', $faculty)->where('status', '1')->orderBy('title', 'asc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $sessions = Session::where('status', 1);
        $sessions->with('programs')->whereHas('programs', function ($query) use ($program){
            $query->where('program_id', $program);
        });
        $data['sessions'] = $sessions->orderBy('id', 'desc')->get();}

        if(!empty($request->program) && $request->program != '0'){
        $semesterCollection = \App\Services\Academic\SemesterYearOptions::collectionForProgram($program);
        $data['semesters'] = $semesterCollection;
        // Without this the Year select in the shared filter renders empty, and
        // because the semester list is gated behind it, nothing can be chosen
        // at all. Built from the same collection passed as `semesters`, so a
        // bookmarked ?semester=N can still be traced back to its year.
        $data['semesterOptions'] = \App\Services\Academic\SemesterYearOptions::fromCollection($semesterCollection);}

        if(!empty($request->program) && $request->program != '0' && !empty($request->semester) && $request->semester != '0'){
        $sections = Section::where('status', 1);
        $sections->with('semesterPrograms')->whereHas('semesterPrograms', function ($query) use ($program, $semester){
            $query->where('program_id', $program);
            $query->where('semester_id', $semester);
        });
        $data['sections'] = $sections->orderBy('title', 'asc')->get();}

        // Always load enrollments (with optional filters)
        // Enrollment Filter - each active matricule appears once
        $enrollments = \App\Models\StudentEnroll::with(['student', 'program', 'session', 'semester', 'section'])
            ->whereHas('student', function($query) {
                $query->where('status', '1');
            })
            ->where('status', '1');
        
        if($faculty != 0 && $faculty != '0'){
            $enrollments->whereHas('program', function ($query) use ($faculty){
                $query->where('faculty_id', $faculty);
            });
        }
        if($program != 0 && $program != '0'){
            $enrollments->where('program_id', $program);
        }
        if($session != 0 && $session != '0'){
            $enrollments->where('session_id', $session);
        }
        if($semester != 0 && $semester != '0'){
            $enrollments->where('semester_id', $semester);
        }
        if($section != 0 && $section != '0'){
            $enrollments->where('section_id', $section);
        }
        if(!empty($request->student_id) && $request->student_id != '#'){
            $enrollments->where(function($query) use ($student_id) {
                $query->where('matricule', 'LIKE', '%'.$student_id.'%')
                      ->orWhereHas('student', function($q) use ($student_id) {
                          $q->where('student_id', 'LIKE', '%'.$student_id.'%');
                      });
            });
        }
        
        $allEnrollments = $enrollments->orderBy('id', 'desc')->get();
        
        // Group by unique matricule - students with multiple active programs appear multiple times
        $uniqueMatricules = $allEnrollments->groupBy('matricule')->map(function($group) {
            return $group->sortByDesc('id')->first();
        })->values();

        $data['rows'] = $uniqueMatricules->sortBy(function($enrollment) {
            return $enrollment->matricule ?? $enrollment->student->student_id;
        })->all();


        $data['print'] = IdCardSetting::where('slug', 'student-card')->first();
        $data['matriculeEditable'] = self::matriculeEditableIds(collect($data['rows']));


        return view($this->view.'.index', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function print($id)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // View - $id is now enrollment_id
        $enrollment = \App\Models\StudentEnroll::with(['student', 'program', 'session', 'semester', 'section'])
            ->where('id', $id)
            ->first();
        
        if ($enrollment) {
            $data['rows'] = collect([$enrollment]);
        } else {
            $data['rows'] = collect();
        }
        
        $data['print'] = IdCardSetting::where('slug', 'student-card')->firstOrFail();

        return view($this->view.'.print', $data);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function multiPrint(Request $request)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        $enrollmentIds = explode(",",$request->students);

        // View - these are now enrollment IDs
        $data['rows'] = \App\Models\StudentEnroll::with(['student', 'program', 'session', 'semester', 'section'])
            ->whereIn('id', $enrollmentIds)
            ->orderBy('id', 'asc')
            ->get();
        $data['print'] = IdCardSetting::where('slug', 'student-card')->firstOrFail();

        return view($this->view.'.print', $data);
    }

    /**
     * Update student photo via AJAX
     *
     * @param Request $request
     * @param int $id Student ID
     * @return \Illuminate\Http\JsonResponse
     */
    public function updatePhoto(Request $request, $id)
    {
        try {
            $student = Student::findOrFail($id);
            
            if (!$request->hasFile('photo')) {
                return response()->json([
                    'success' => false,
                    'message' => __('field_photo') . ' ' . __('required_field')
                ], 422);
            }
            
            // Validate file
            $request->validate([
                'photo' => 'required|image|mimes:jpg,jpeg,png,gif,webp|max:3072'
            ]);
            
            // Use the FileUploader trait to update the image
            $student->photo = $this->updateImage($request, 'photo', $this->path, 300, 300, $student, 'photo');
            $student->save();
            
            return response()->json([
                'success' => true,
                'message' => __('alert_update'),
                'photo_url' => asset('uploads/student/' . $student->photo)
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Correct a student's name from the ID card list, without leaving the
     * screen. The card prints "first last", so both are editable here; the
     * same two fields the full student-edit form holds, kept in step with it.
     *
     * @param Request $request
     * @param int $id Student ID
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateName(Request $request, $id)
    {
        try {
            $student = Student::findOrFail($id);

            $data = $request->validate([
                'first_name' => 'required|string|max:255',
                'last_name'  => 'nullable|string|max:255',
            ]);

            $student->first_name = trim($data['first_name']);
            $student->last_name  = trim($data['last_name'] ?? '');
            $student->save();

            $fullName = trim($student->first_name . ' ' . $student->last_name);

            return response()->json([
                'success'    => true,
                'message'    => __('msg_updated_successfully'),
                'first_name' => $student->first_name,
                'last_name'  => $student->last_name,
                'full_name'  => $fullName,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => implode(' ', \Illuminate\Support\Arr::flatten($e->errors())),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * The semesters a matricule may still be corrected in: First Semester,
     * Year 1, not a resit.
     *
     * For the 2026/2027 intake only, in practice: the school handed those
     * students matricules by hand before the system issued its own, so the
     * system's are brought into line here, as names are. A matricule is
     * normally generated and never typed, and a student who has gone on to
     * any later semester keeps theirs -- it is on their results, fees and
     * documents by then.
     */
    public static function firstSemesterIds(): array
    {
        return Semester::where('year', 1)->where('semester_type', 1)->where('is_resit', 0)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Of these enrolments, the ones whose matricule may be edited. */
    public static function matriculeEditableIds(\Illuminate\Support\Collection $rows): array
    {
        $first = self::firstSemesterIds();
        $candidates = $rows->filter(fn ($e) => in_array((int) $e->semester_id, $first, true));
        if ($candidates->isEmpty()) {
            return [];
        }
        $movedOn = \App\Models\StudentEnroll::whereIn('student_id', $candidates->pluck('student_id'))
            ->whereNotIn('semester_id', $first)
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->all();

        return $candidates->reject(fn ($e) => in_array((int) $e->student_id, $movedOn, true))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Correct a First Semester, Year 1 student's matricule (see
     * firstSemesterIds). Changed wherever it is live -- the student record,
     * the enrolment and the class attendance taken under it -- and refused if
     * another student already has it. Transcripts already issued keep the
     * number they were issued with: they are a record of what was handed out.
     *
     * @param int $id Enrollment ID
     */
    public function updateMatricule(Request $request, $id)
    {
        try {
            $enroll = \App\Models\StudentEnroll::with('student')->findOrFail($id);

            if (!in_array((int) $enroll->id, self::matriculeEditableIds(collect([$enroll])), true)) {
                return response()->json([
                    'success' => false,
                    'message' => __('Only a student in First Semester, Year 1 can have their matricule changed here.'),
                ], 422);
            }

            $new = strtoupper(preg_replace('/\s+/', '', (string) $request->input('matricule')));
            if (!preg_match('/^[A-Z0-9][A-Z0-9\/-]{2,29}$/', $new)) {
                return response()->json([
                    'success' => false,
                    'message' => __('A matricule is 3 to 30 letters and numbers (a / or - may separate them), with no spaces.'),
                ], 422);
            }

            $old = $enroll->matricule ?: $enroll->student->student_id;
            if ($new === $old) {
                return response()->json(['success' => true, 'message' => __('msg_updated_successfully'), 'matricule' => $new]);
            }

            $student = $enroll->student;
            $taken = \App\Models\Student::where('student_id', $new)->where('id', '<>', $student->id)->exists()
                || \App\Models\StudentEnroll::where('matricule', $new)->where('student_id', '<>', $student->id)->exists();
            if ($taken) {
                $owner = \App\Models\StudentEnroll::with('student')->where('matricule', $new)->first()?->student
                    ?? \App\Models\Student::where('student_id', $new)->first();
                return response()->json([
                    'success' => false,
                    'message' => __(':matricule already belongs to :name.', [
                        'matricule' => $new,
                        'name' => $owner ? trim($owner->first_name . ' ' . $owner->last_name) : __('another student'),
                    ]),
                ], 422);
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($student, $old, $new) {
                $enrollIds = \App\Models\StudentEnroll::where('student_id', $student->id)->pluck('id');
                // One at a time, through the model, so each change is in the
                // audit log with its old and new value.
                foreach (\App\Models\StudentEnroll::whereIn('id', $enrollIds)->where('matricule', $old)->get() as $e) {
                    $e->matricule = $new;
                    $e->save();
                }
                if ($student->student_id === $old) {
                    $student->student_id = $new;
                    $student->save();
                }
                \Illuminate\Support\Facades\DB::table('student_class_attendances')
                    ->whereIn('student_enroll_id', $enrollIds)->where('matricule', $old)
                    ->update(['matricule' => $new, 'updated_at' => now()]);
            });

            return response()->json([
                'success' => true,
                'message' => __('msg_updated_successfully'),
                'matricule' => $new,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download single ID card as image
     *
     * @param int $id Enrollment ID
     * @return \Illuminate\Http\Response
     */
    public function download($id)
    {
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;

        // Get enrollment
        $enrollment = \App\Models\StudentEnroll::with(['student', 'program.faculty', 'session', 'semester', 'section'])
            ->where('id', $id)
            ->first();
        
        if (!$enrollment || !$enrollment->student) {
            return redirect()->back()->with('error', __('Student not found'));
        }

        $data['rows'] = collect([$enrollment]);
        $data['print'] = IdCardSetting::where('slug', 'student-card')->firstOrFail();
        $data['download_mode'] = true;

        return view($this->view.'.download', $data);
    }

    /**
     * Download multiple ID cards as ZIP file
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function downloadZip(Request $request)
    {
        $enrollmentIds = $request->input('students', '');
        
        if (empty($enrollmentIds)) {
            return response()->json([
                'success' => false,
                'message' => __('No students selected')
            ], 400);
        }

        $ids = explode(',', $enrollmentIds);
        
        // Get enrollments
        $enrollments = \App\Models\StudentEnroll::with(['student', 'program.faculty', 'session', 'semester', 'section'])
            ->whereIn('id', $ids)
            ->get();

        if ($enrollments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => __('No valid students found')
            ], 404);
        }

        $print = IdCardSetting::where('slug', 'student-card')->first();

        // Return data for client-side ZIP generation
        $studentsData = [];
        foreach ($enrollments as $enrollment) {
            $student = $enrollment->student;
            if (!$student) continue;

            $displayMatricule = $enrollment->matricule ?? $student->student_id;
            $validityYears = $enrollment->program->validity_years ?? 4;
            $currentYear = date('Y');
            $expiryYear = $currentYear + $validityYears;

            $studentsData[] = [
                'id' => $enrollment->id,
                'matricule' => $displayMatricule,
                'name' => $student->first_name . ' ' . $student->last_name,
                'dob' => date('d/m/Y', strtotime($student->dob)),
                'gender' => $student->gender == 1 ? __('gender_male') : ($student->gender == 2 ? __('gender_female') : __('gender_other')),
                'faculty' => $enrollment->program->faculty->shortcode ?? $enrollment->program->faculty->title ?? '',
                'photo' => $student->photo && file_exists(public_path('uploads/student/'.$student->photo)) 
                    ? asset('uploads/student/'.$student->photo) 
                    : asset('dashboard/images/user.jpg'),
                'validity' => $currentYear . '-' . $expiryYear,
                'prefix' => $print->prefix ?? '',
                // The cards in the zip are built in the browser rather than
                // from the print view, so the barcode is rendered here and
                // sent with the row. Generating it a second time in JavaScript
                // is how the printed card and the zipped one would come to
                // carry different symbols for the same student.
                'barcode' => view('admin.id-card.partials.barcode', [
                    'matricule' => $displayMatricule,
                    'variant' => optional($print)->barcodeBesideQr() ? 'barcode-beside' : '',
                ])->render(),
            ];
        }

        return response()->json([
            'success' => true,
            'students' => $studentsData
        ]);
    }
}
