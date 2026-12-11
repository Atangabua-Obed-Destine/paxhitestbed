<?php

namespace App\Imports;

use App\Models\Exam;
use App\Models\ExamType;
use App\Models\StudentEnroll;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class MarksImport implements ToCollection, WithHeadingRow
{
    protected $data;

    /** Rows left out because their marks deadline is over for the person importing. */
    public int $closed = 0;
    public ?\App\Models\MarksDeadline $deadline = null;

    /** Rows left out because the records office types this course's marks. */
    public int $officeOnly = 0;

    /**
     * @return void
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
    * @param array $row
    *
    * @return \Illuminate\Database\Eloquent\Model|null
    */
    public function collection(Collection $rows)
    {
        Validator::make($rows->toArray(), [
            '*.student_id' => 'required',
            '*.attendance' => 'required',
            '*.achieve_marks' => 'nullable|numeric',
        ])->validate();


        foreach ($rows as $row) {

            if($row['attendance'] == 'P'){$attendance = 1;}
            elseif($row['attendance'] == 'A'){$attendance = 2;}
            else{$attendance = 2;}

            $student_id = $row['student_id'];
            $subject = $this->data['subject'];


            // Enrolls
            $enroll = StudentEnroll::where('session_id', $this->data['session']);
            $enroll->with('student')->whereHas('student', function ($query) use ($student_id){
                $query->where('student_id', $student_id);
            });
            $enroll->with('subjects')->whereHas('subjects', function ($query) use ($subject){
                $query->where('subject_id', $subject);
            });
            $student = $enroll->first();


            // Exam Type
            $examType = ExamType::where('id', $this->data['type'])->first();
            
            // Get course-specific contribution
            // the student's own programme's weight for that year
            $contribution = \App\Services\ResultContributionService::getExamTypeContribution(
                $this->data['subject'],
                $this->data['type'],
                optional($student)->program_id,
                optional($student)->session_id
            );

            if(isset($student) && isset($examType)){
            if (!\App\Services\Academic\StaffDuties::mayTypeMarks(Auth::guard('web')->user(), (int) $this->data['subject'], (int) $student->program_id)) {
                $this->officeOnly++;
                continue;
            }
            $over = app(\App\Services\Academic\MarksDeadlines::class)->closedEnrolments(
                [$student->id], (int) $this->data['subject'], (int) $examType->id, Auth::guard('web')->user());
            if ($over) {
                $this->closed++;
                $this->deadline = reset($over);
                continue;
            }

            // Attendance Update
            Exam::updateOrCreate(
                [
                'student_enroll_id'    => $student->id,
                'subject_id'    => $this->data['subject'],
                'exam_type_id'    => $this->data['type'],
                ],[
                'student_enroll_id'    => $student->id,
                'subject_id'    => $this->data['subject'],
                'exam_type_id'    => $this->data['type'],
                'date'    => $this->data['date'],
                'marks'    => $contribution > 0 ? (float) $contribution : $examType->marks, // marked out of its weight
                'contribution'    => $contribution,
                'attendance'    => $attendance,
                'achieve_marks'    => $row['achieve_marks'] ?? null,
                'note'    => $row['note'],
                'created_by'     => Auth::guard('web')->user()->id,
            ]);
            }
        }
    }
}
