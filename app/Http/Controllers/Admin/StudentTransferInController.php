<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Support\Facades\Crypt;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Support\Facades\DB;
use App\Models\StudentRelative;
use App\Models\StudentTransfer;
use App\Models\TransferCreadit;
use App\Models\StudentEnroll;
use App\Models\EnrollSubject;
use Illuminate\Http\Request;
use App\Traits\FileUploader;
use App\Traits\SecureFileUpload;
use App\Models\StatusType;
use App\Models\Province;
use App\Models\Semester;
use App\Models\Document;
use App\Models\Session;
use App\Models\Subject;
use App\Models\Student;
use App\Models\Batch;
use App\Support\ApplicationDocumentRequirements;
use App\Models\ProgramSemesterFee;
use App\Models\Fee;
use App\Services\Academic\TransferCreditEvaluation;
use Illuminate\Support\Facades\Log;

class StudentTransferInController extends Controller
{
    use FileUploader, SecureFileUpload;

    protected $title, $route, $view, $path, $access;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        // Module Data
        $this->title = trans_choice('module_transfer_in', 1);
        $this->route = 'admin.student-transfer-in';
        $this->view = 'admin.student-transfer-in';
        $this->path = 'student';
        $this->access = 'student-transfer-in';


        $this->middleware('permission:'.$this->access.'-view|'.$this->access.'-create|'.$this->access.'-edit', ['only' => ['index','show']]);
        $this->middleware('permission:'.$this->access.'-create', ['only' => ['create','store']]);
        $this->middleware('permission:'.$this->access.'-edit', ['only' => ['edit','update']]);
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

        $data['rows'] = StudentTransfer::with('student.studentEnrolls')->where('status', '0')->orderBy('id', 'desc')->get();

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
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;

        $data['batches'] = Batch::where('status', '1')->orderBy('id', 'desc')->get();
        $data['faculties'] = \App\Models\Faculty::where('status', '1')->orderBy('title', 'asc')->get();
        $data['sessions'] = Session::where('status', '1')->orderBy('id', 'desc')->get();
        $data['semesters'] = Semester::where('status', '1')->orderBy('id', 'asc')->get();
        $data['provinces'] = Province::where('status', '1')->orderBy('title', 'asc')->get();
        $data['subjects'] = Subject::where('status', '1')->orderBy('code', 'asc')->get();
        $data['statuses'] = StatusType::where('status', '1')->get();
        $data['religions'] = \App\Models\Religion::where('status', '1')->orderBy('title', 'asc')->get();
        $data['guardianTypes'] = ['Parent', 'Sponsor', 'Guardian'];
        $data['fluencyOptions'] = ['excellent', 'good', 'fair', 'minimal'];
        $data['documentRequirements'] = ApplicationDocumentRequirements::all();

        return view($this->view.'.create', $data);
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
            'batch' => 'required',
            'program' => 'required',
            'session' => 'required',
            'semester' => 'required',
            'section' => 'required',
            'first_name' => 'required',
            'last_name' => 'required',
            'email' => 'required|email|unique:students,email',
            'phone' => 'required',
            'gender' => 'required',
            'dob' => 'required|date',
            'photo' => 'nullable|image',
            'signature' => 'nullable|image',
            'transfer_id' => 'nullable|string|max:191',
            'university_name' => 'required',
            'date' => 'required|date',
        ]);

        // The matricule is generated when the record is written, not taken from
        // the form — see Student::saveWithIssuedId(). Check first that it can be
        // generated, so missing configuration is reported plainly.
        $facultyId = \App\Models\Program::find($request->program)->faculty_id ?? null;
        $readiness = Student::matriculeReadiness($facultyId, $request->batch, $request->program);

        if (!$readiness['ready']) {
            foreach ($readiness['problems'] as $problem) {
                Flasher::addError($problem['what'] . ' ' . $problem['where'], __('Matricule cannot be generated'));
            }

            return redirect()->back()->withInput();
        }

        // Random Password
        $password = str_random(8);

        // Insert Data
        DB::beginTransaction();
        try {

        $student = new Student;
        $student->batch_id = $request->batch;
        $student->program_id = $request->program;
        $student->admission_date = $request->admission_date;

        $student->first_name = $request->first_name;
        $student->last_name = $request->last_name;
        $student->father_name = $request->father_name;
        $student->mother_name = $request->mother_name;
        $student->father_occupation = $request->father_occupation;
        $student->mother_occupation = $request->mother_occupation;
        $student->email = $request->email;
        $student->password = Hash::make($password);
        $student->password_text = Crypt::encryptString($password);

        $student->country = $request->country;
        $student->present_province = $request->present_province;
        $student->present_district = $request->present_district;
        $student->present_village = $request->present_village;
        $student->present_address = $request->present_address;
        $student->permanent_province = $request->permanent_province;
        $student->permanent_district = $request->permanent_district;
        $student->permanent_village = $request->permanent_village;
        $student->permanent_address = $request->permanent_address;

        $student->gender = $request->gender;
        $student->dob = $request->dob;
        $student->phone = $request->phone;
        $student->emergency_phone = $request->emergency_phone;

        $student->religion = $request->religion;
        $student->is_catholic_baptised = $request->boolean('is_catholic_baptised');
        $student->is_confirmed = $request->boolean('is_confirmed');
        $student->has_first_communion = $request->boolean('has_first_communion');
        $student->caste = $request->caste;
        $student->mother_tongue = $request->mother_tongue;
        $student->marital_status = $request->marital_status;
        $student->blood_group = $request->blood_group;
        $student->nationality = $request->nationality;
        $student->national_id = $request->national_id;
        $student->passport_no = $request->passport_no;

        $student->school_name = $request->school_name;
        $student->school_exam_id = $request->school_exam_id;
        $student->school_graduation_year = $request->school_graduation_year;
        $student->school_graduation_point = $request->school_graduation_point;
        $student->collage_name = $request->collage_name;
        $student->collage_exam_id = $request->collage_exam_id;
        $student->collage_graduation_year = $request->collage_graduation_year;
        $student->collage_graduation_point = $request->collage_graduation_point;
        $student->school_transcript = $this->uploadMedia($request, 'school_transcript', $this->path);
        $student->school_certificate = $this->uploadMedia($request, 'school_certificate', $this->path);
        $student->collage_transcript = $this->uploadMedia($request, 'collage_transcript', $this->path);
        $student->collage_certificate = $this->uploadMedia($request, 'collage_certificate', $this->path);
        
        // Use secure upload for photo and signature
        try {
            if($request->hasFile('photo')){
                $student->photo = $this->secureImageUpload($request, 'photo', $this->path, 300, 300, 5120);
            }
            if($request->hasFile('signature')){
                $student->signature = $this->secureImageUpload($request, 'signature', $this->path, 300, 100, 2048);
            }
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'File upload error: ' . $e->getMessage())->withInput();
        }
        $student->status = '1';
        $student->is_transfer = '1';
        $student->created_by = Auth::guard('web')->user()->id;

        // Generated and claimed in one step.
        Student::saveWithIssuedId($student, $facultyId, $request->batch, $request->program);


        // Attach Status
        $student->statuses()->attach($request->statuses);


        // Student Relatives (Old structure - keep for backward compatibility)
        if(is_array($request->relations)){
        foreach($request->relations as $key =>$relation){
            if($relation != '' && $relation != null){
            // Insert Data
            $relation = new StudentRelative;
            $relation->student_id = $student->id;
            $relation->relation = $request->relations[$key];
            $relation->name = $request->relative_names[$key];
            $relation->occupation = $request->occupations[$key];
            // $relation->email = $request->relative_emails[$key];
            $relation->phone = $request->relative_phones[$key];
            $relation->address = $request->addresses[$key];
            $relation->save();
            }
        }}

        // Guardians (New structure from application form)
        if($request->has('guardians') && is_array($request->guardians)){
            foreach($request->guardians as $guardian){
                if(isset($guardian['full_name']) && !empty($guardian['full_name'])){
                    $relative = new StudentRelative;
                    $relative->student_id = $student->id;
                    $relative->relation = $guardian['relationship'] ?? $guardian['type'] ?? 'Guardian';
                    $relative->name = $guardian['full_name'];
                    $relative->occupation = $guardian['occupation'] ?? null;
                    $relative->email = $guardian['email'] ?? null;
                    $relative->phone = $guardian['phone_primary'] ?? null;
                    $relative->address = trim(($guardian['address_line1'] ?? '') . ' ' . ($guardian['address_line2'] ?? '') . ' ' . ($guardian['city'] ?? '') . ' ' . ($guardian['state'] ?? '') . ' ' . ($guardian['country'] ?? ''));
                    $relative->save();
                }
            }
        }

        // Academic History (Store as JSON in students table)
        if($request->has('academic_history') && is_array($request->academic_history)){
            // Same content test as the application forms, so a row filled in
            // with the qualification but not yet the school is still kept.
            $academicData = array_filter($request->academic_history, function($item){
                return \App\Support\ApplicationQualificationCards::rowHasContent((array) $item);
            });
            
            if(!empty($academicData)){
                $student->academic_history = json_encode($academicData);
                $student->save();
            }
        }

        // Languages (Store as JSON in students table)
        if($request->has('languages') && is_array($request->languages)){
            $languageData = array_filter($request->languages, function($item){
                return !empty($item['language']);
            });
            
            if(!empty($languageData)){
                $student->languages = json_encode($languageData);
                $student->save();
            }
        }


        // Student Documents (from document checklist - new structure with secure upload)
        if($request->has('documents') && is_array($request->documents)){
            foreach($request->documents as $docKey => $docData){
                // Check if this is the new structure (documents[key][file])
                if(is_array($docData) && isset($docData['file'])){
                    $fileInput = $docData['file'];
                    $note = $docData['note'] ?? null;
                    
                    if($fileInput && $fileInput->isValid()){
                        try {
                            // Create temporary request for secure upload
                            $tempRequest = new Request();
                            $tempRequest->files->set('temp_file', $fileInput);
                            
                            // Use secure upload (10MB max for documents)
                            $secureFilename = $this->secureUpload($tempRequest, 'temp_file', $this->path, 10240);
                            
                            if($secureFilename){
                                // Insert Data
                                $document = new Document;
                                $document->title = ucfirst(str_replace('_', ' ', $docKey));
                                $document->attach = $secureFilename;
                                if($note){
                                    $document->description = $note;
                                }
                                $document->save();

                                // Attach to student
                                $document->students()->attach($student->id);
                            }
                        } catch (\Exception $e) {
                            // Log error but don't fail the entire registration
                            Log::error("Document upload failed for {$docKey}: " . $e->getMessage());
                            continue;
                        }
                    }
                }
            }
        }


        // Student Enroll
        $enroll = new StudentEnroll();
        $enroll->student_id = $student->id;
        $enroll->session_id = $request->session;
        $enroll->semester_id = $request->semester;
        $enroll->program_id = $request->program;
        $enroll->section_id = $request->section;
        $enroll->created_by = Auth::guard('web')->user()->id;
        
        // Assign matricule (use student_id for transfer students initially)
        $enroll->matricule = $student->student_id;
        
        $enroll->save();


        // No courses are attached here, as for an admitted application: the
        // student registers their own on Course Registration, which also
        // offers the earlier courses left owed by the credit evaluation.

        // Fees by the same rule as every other student: this semester and the
        // rest of its year, from Year 1's set-up when this year has none of its
        // own. (The older per-semester lookup found nothing for Year 2 and so
        // billed a Year 2 transfer nothing at all.)
        app(\App\Services\AnnualFeeAssignment::class)->assign($enroll, Auth::guard('web')->id());


        //Student Transfer Info
        $transfer = new StudentTransfer;
        $transfer->student_id = $student->id;
        // A reference is optional on the form; the table needs one.
        $transfer->transfer_id = $request->transfer_id ?: 'TR-' . $student->student_id;
        $transfer->university_name = $request->university_name;
        $transfer->date = $request->date;
        $transfer->note = $request->note;
        $transfer->status = '0';
        $transfer->created_by = Auth::guard('web')->user()->id;
        $transfer->save();
        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            Flasher::addError(__('The student could not be saved: :error', ['error' => $e->getMessage()]), __('msg_error'));

            return redirect()->back()->withInput();
        }

        Flasher::addSuccess(__('msg_created_successfully'), __('msg_success'));

        // The student's portal login, as an admitted applicant gets.
        $credentials = app(\App\Services\StudentCredentialsMailer::class)->send($student, $password);
        if ($credentials['sent'] ?? false) {
            Flasher::addSuccess(__('Portal login details emailed to :email.', ['email' => $student->email]), __('msg_success'));
        } else {
            Flasher::addWarning(__('The portal login could not be emailed. Send it from the student record.'), __('Warning'));
        }

        // Straight on to the credit evaluation: which earlier courses are
        // credited from the previous school and which are owed.
        return redirect()->route($this->route.'.edit', $transfer->id);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
        $data['title'] = $this->title;
        $data['route'] = $this->route;
        $data['view'] = $this->view;
        $data['path'] = $this->path;
        $data['access'] = $this->access;


        $data['row'] = StudentTransfer::with('student')->findOrFail($id);
        $data['context'] = app(TransferCreditEvaluation::class)->context($data['row']);
        $data['scales'] = TransferCreditEvaluation::SCALES;

        return view($this->view.'.edit', $data);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        // Field Validation
        $request->validate([
            'transfer_id' => 'nullable|string|max:191',
            'university_name' => 'required|string|max:191',
            'date' => 'required|date',
            'credits' => 'nullable|array',
        ]);

        $transfer = StudentTransfer::with('student')->findOrFail($id);
        $evaluation = app(TransferCreditEvaluation::class);
        $context = $evaluation->context($transfer);

        if (!$context['enrolment']) {
            Flasher::addError(__('This student has no enrolment yet, so there is nothing to evaluate against.'), __('msg_error'));

            return redirect()->back()->withInput();
        }

        $checked = $evaluation->check($context, (array) $request->input('credits', []));

        if ($checked['errors']) {
            return redirect()->back()->withInput()->withErrors($checked['errors']);
        }

        // Nothing is written until the registry has seen what will be saved.
        if (!$request->boolean('confirm')) {
            return redirect()->back()->withInput()->with('transferPreview', $checked['summary']);
        }

        DB::transaction(function () use ($transfer, $request, $evaluation, $context, $checked) {
            $transfer->transfer_id = $request->transfer_id ?: $transfer->transfer_id;
            $transfer->university_name = $request->university_name;
            $transfer->date = $request->date;
            $transfer->note = $request->note;
            $transfer->updated_by = Auth::guard('web')->id();
            $transfer->save();

            $evaluation->save($transfer, $context, $checked['rows'], Auth::guard('web')->id());
        });

        Flasher::addSuccess(__('Credit evaluation saved: :credited credited, :owed owed.', [
            'credited' => $checked['summary']['credited'], 'owed' => $checked['summary']['owed'],
        ]), __('msg_success'));

        return redirect()->route($this->route.'.edit', $transfer->id);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

}
