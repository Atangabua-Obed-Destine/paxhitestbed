<?php

namespace App\Services;

use App\Models\ResultContribution;
use App\Models\ExamTypeContribution;
use App\Models\ExamType;
use App\Models\SubjectMarking;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResultContributionService
{
    /**
     * Get mark contributions for a specific subject/course
     * Returns an array with exam type contributions and fixed contributions
     * 
     * @param int $subject_id
     * @return array
     */
    public static function getSubjectContributions($subject_id)
    {
        // Get result contribution (attendance, assignments, activities) for this subject
        $resultContribution = ResultContribution::where('subject_id', $subject_id)
            ->where('status', 1)
            ->first();
        
        // Get exam type contributions for this subject
        $examContributions = ExamTypeContribution::where('subject_id', $subject_id)->get();
        
        // If no contributions found for this subject, return defaults (all zeros)
        if(!$resultContribution && $examContributions->isEmpty()){
            return [
                'attendance' => 0,
                'assignment' => 0,
                'activity' => 0,
                'exam_types' => [],
                'configured' => false
            ];
        }
        
        // Build exam types array - keyed by exam_type_id with full objects
        $examTypesArray = [];
        foreach($examContributions as $examContribution){
            $examTypesArray[$examContribution->exam_type_id] = $examContribution;
        }
        
        return [
            'attendance' => $resultContribution ? $resultContribution->attendances : 0,
            'assignment' => $resultContribution ? $resultContribution->assignments : 0,
            'activity' => $resultContribution ? $resultContribution->activities : 0,
            'exam_types' => $examTypesArray,
            'configured' => true
        ];
    }
    
    /**
     * Get contribution percentage for a specific exam type and subject
     * 
     * @param int $subject_id
     * @param int $exam_type_id
     * @return float
     */
    public static function getExamTypeContribution($subject_id, $exam_type_id)
    {
        $contribution = ExamTypeContribution::where('subject_id', $subject_id)
            ->where('exam_type_id', $exam_type_id)
            ->first();
        
        return $contribution ? $contribution->contribution : 0;
    }
    
    /**
     * Check if a subject has configured mark distribution
     * 
     * @param int $subject_id
     * @return bool
     */
    public static function isConfigured($subject_id)
    {
        $resultContribution = ResultContribution::where('subject_id', $subject_id)
            ->where('status', 1)
            ->exists();
        
        $examContributions = ExamTypeContribution::where('subject_id', $subject_id)->exists();
        
        return $resultContribution || $examContributions;
    }

    /**
     * Courses with students registered this year and no mark distribution.
     * Their lecturers cannot submit marks until one is set.
     *
     * @param  int[]|null  $programIds  only students of these programmes (null: all)
     * @return Collection<int, object{subject_id:int, code:string, title:string, students:int, programs:int[]}>
     */
    public static function missing(int $sessionId, ?array $programIds = null): Collection
    {
        $rows = DB::table('student_enroll_subject as r')
            ->join('student_enrolls as e', 'e.id', '=', 'r.student_enroll_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('semesters as m', 'm.id', '=', 'e.semester_id')
            ->join('subjects as c', 'c.id', '=', 'r.subject_id')
            ->where('e.session_id', $sessionId)->whereIn('e.status', [1, 2])->where('s.status', 1)->where('m.is_resit', 0)
            ->when($programIds !== null, fn ($q) => $q->whereIn('e.program_id', $programIds))
            ->whereNotExists(fn ($q) => $q->from('result_contributions as rc')->whereColumn('rc.subject_id', 'r.subject_id')->where('rc.status', 1))
            ->whereNotExists(fn ($q) => $q->from('exam_type_contributions as ec')->whereColumn('ec.subject_id', 'r.subject_id'))
            // a result copied in from the school's old records has nothing to mark
            ->whereNotExists(fn ($q) => $q->from('subject_markings as k')->whereColumn('k.student_enroll_id', 'e.id')
                ->whereColumn('k.subject_id', 'r.subject_id')->where('k.source', SubjectMarking::SOURCE_MIGRATED))
            ->groupBy('r.subject_id', 'c.code', 'c.title')
            ->selectRaw('r.subject_id, c.code, c.title, count(distinct e.id) as students, group_concat(distinct e.program_id) as programs')
            ->orderBy('c.code')->get();

        return $rows->map(function ($r) {
            $r->subject_id = (int) $r->subject_id;
            $r->students = (int) $r->students;
            $r->programs = array_map('intval', explode(',', (string) $r->programs));

            return $r;
        });
    }

    /**
     * The distribution most courses use, to start from when setting up new ones:
     * ['exams' => [exam_type_id => %], 'attendances' => %, 'assignments' => %, 'activities' => %], or null.
     */
    public static function mostUsed(): ?array
    {
        $exam = ExamTypeContribution::get(['subject_id', 'exam_type_id', 'contribution'])->groupBy('subject_id');
        $found = ResultContribution::where('status', 1)->get()->map(function ($r) use ($exam) {
            $weights = $exam->get($r->subject_id, collect())->mapWithKeys(fn ($c) => [(int) $c->exam_type_id => round((float) $c->contribution, 2)])->sortKeys()->all();

            return ['exams' => $weights, 'attendances' => round((float) $r->attendances, 2), 'assignments' => round((float) $r->assignments, 2), 'activities' => round((float) $r->activities, 2)];
        })->filter(fn ($d) => abs(array_sum($d['exams']) + $d['attendances'] + $d['assignments'] + $d['activities'] - 100) < 0.01);

        return $found->countBy(fn ($d) => json_encode($d))->sortDesc()->keys()->map(fn ($k) => json_decode($k, true))->first();
    }
}
