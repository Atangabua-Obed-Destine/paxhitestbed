<?php

namespace App\Imports;

use App\Models\Exam;
use App\Models\ExamType;
use App\Models\StudentEnroll;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    /** Rows left alone: the mark was already submitted, or the result is published. */
    public int $locked = 0;

    /** Rows whose matricule is not a student of this course in this session. */
    public int $unknown = 0;

    /** Final-exam rows of students without a script code. */
    public int $noCode = 0;

    /** Marks saved. */
    public int $saved = 0;

    /** The person may not open this course's mark sheet: nothing was read. */
    public bool $notYours = false;

    /** @var array<int, string> marks that cannot be right: nothing was saved */
    public array $refused = [];

    /**
     * @return void
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * The same rules as the Exam Marking screen: the person's own courses (or
     * those their duty reaches), marks within the maximum, and a submitted
     * mark or a published result is never overwritten. One mark that cannot
     * be right stops the whole file, so half a class is never imported.
     */
    public function collection(Collection $rows)
    {
        $examType = ExamType::find($this->data['type']);

        // A CA does not depend on attendance: on the marking screen every
        // student is present, so the file's attendance column is not asked for
        // and an "A" in it cannot set a CA mark aside. Finals still need it.
        Validator::make($rows->toArray(), [
            '*.student_id' => 'required',
            '*.attendance' => $examType && !$examType->is_final ? 'nullable' : 'required',
            '*.achieve_marks' => 'nullable',
        ])->validate();

        $user = Auth::guard('web')->user();
        $subjectId = (int) $this->data['subject'];
        if (!$examType || !\App\Services\Academic\StaffDuties::mayOpenMarkSheet($user, $subjectId, (int) $this->data['session'])) {
            $this->notYours = true;

            return;
        }

        // First every row is looked at; nothing is written until all are known to be right.
        $plan = [];
        foreach ($rows as $n => $row) {
            $student_id = trim((string) $row['student_id']);
            $student = StudentEnroll::where('session_id', $this->data['session'])
                ->whereIn('status', [1, 2])
                ->whereHas('student', fn ($q) => $q->where('student_id', $student_id))
                ->whereHas('subjects', fn ($q) => $q->where('subject_id', $subjectId))
                ->latest('id')->first();
            if (!$student) {
                $this->unknown++;
                continue;
            }

            if (!\App\Services\Academic\StaffDuties::mayTypeMarks($user, $subjectId, (int) $student->program_id)) {
                $this->officeOnly++;
                continue;
            }
            $over = app(\App\Services\Academic\MarksDeadlines::class)->closedEnrolments([$student->id], $subjectId, (int) $examType->id, $user);
            if ($over) {
                $this->closed++;
                $this->deadline = reset($over);
                continue;
            }

            $existing = Exam::where('student_enroll_id', $student->id)->where('subject_id', $subjectId)->where('exam_type_id', $examType->id)->first();
            $published = \App\Models\SubjectMarkingExamState::where('exam_type_id', $examType->id)->where('workflow_state', 'published')
                ->whereHas('subjectMarking', fn ($q) => $q->where('student_enroll_id', $student->id)->where('subject_id', $subjectId))->exists();
            if (($existing && $existing->marks_locked) || $published) {
                $this->locked++;
                continue;
            }
            if ($examType->is_final && !($existing && $existing->scriptCode)) {
                $this->noCode++;
                continue;
            }

            // the student's own programme's weight for that year: the mark is out of it
            $contribution = \App\Services\ResultContributionService::getExamTypeContribution(
                $subjectId, (int) $examType->id, (int) $student->program_id, (int) $student->session_id);
            $outOf = $contribution > 0 ? (float) $contribution : (float) $examType->marks;

            $value = $row['achieve_marks'] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($why = \App\Support\ExamMark::refusal($value, $outOf)) {
                $this->refused[] = __('Row :n (:id): :why', ['n' => $n + 2, 'id' => $student_id, 'why' => $why]);
                continue;
            }

            $plan[] = [$student, $contribution, $outOf, $value, $row];
        }

        if ($this->refused) {
            return;
        }

        DB::transaction(function () use ($plan, $subjectId, $examType, $user) {
            foreach ($plan as [$student, $contribution, $outOf, $value, $row]) {
                $mark = \App\Support\ExamMark::toStore($value);
                Exam::updateOrCreate(
                    ['student_enroll_id' => $student->id, 'subject_id' => $subjectId, 'exam_type_id' => $examType->id],
                    [
                        'date' => $this->data['date'],
                        'marks' => $outOf, // marked out of its weight
                        'contribution' => $contribution,
                        'attendance' => !$examType->is_final || strtoupper(trim((string) ($row['attendance'] ?? ''))) === 'P' ? 1 : 2,
                        'achieve_marks' => $mark,
                        // imported is submitted: a mark locks, a blank stays open
                        'marks_locked' => $mark === null ? 0 : 1,
                        'note' => $row['note'] ?? null,
                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ]
                );
                $this->saved += $mark === null ? 0 : 1;
            }
        });

        // the course totals follow, as after saving on the marking screen
        foreach (collect($plan)->pluck(0)->unique('id') as $student) {
            \App\Services\ExamMarksSyncService::sync((int) $student->id, $subjectId);
        }
    }
}
