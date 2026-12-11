<?php

namespace App\Models;

use App\Models\Concerns\IsDeadline;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * The moment after which lecturers can no longer enter marks of one exam type
 * (CA, Final Exam) for one semester type of one academic session.
 *
 * The same grain as the course registration deadline, plus the exam type. No
 * row means no deadline. Resit semesters are not concerned.
 *
 * App\Services\Academic\MarksDeadlines decides who it stops.
 */
class MarksDeadline extends Model
{
    use Auditable;
    use IsDeadline;

    public const SOON_DAYS = 7;
    public const IMMINENT_HOURS = 48;

    protected $fillable = ['session_id', 'semester_type', 'exam_type_id', 'closes_at', 'office_extra_days', 'note', 'set_by'];

    protected $casts = ['closes_at' => 'datetime'];

    public function session()
    {
        return $this->belongsTo(Session::class, 'session_id');
    }

    public function examType()
    {
        return $this->belongsTo(ExamType::class, 'exam_type_id');
    }

    public function setter()
    {
        return $this->belongsTo(\App\User::class, 'set_by');
    }

    public function extensions()
    {
        return $this->hasMany(MarksDeadlineExtension::class);
    }

    /** "First Semester CA" */
    public function title(): string
    {
        return CourseRegistrationDeadline::typeLabel((int) $this->semester_type) . ' ' . optional($this->examType)->title;
    }

    /** What a lecturer reads once it has passed: the school's words, or plain ones. */
    public function closedNote(): string
    {
        $note = trim((string) $this->note);

        return __(':title marks closed on :when.', ['title' => $this->title(), 'when' => $this->closesAtLong()]) . ' '
            . ($note !== '' ? $note : __('To submit marks now, ask Academic Affairs for an extension.'));
    }
}
