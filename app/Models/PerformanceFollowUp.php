<?php

namespace App\Models;

use App\Traits\Auditable;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** Something the school decided to do after looking at the marks: about a student, a course or a lecturer. */
class PerformanceFollowUp extends Model
{
    use Auditable;

    public const OPEN = 'open';
    public const DONE = 'done';
    public const DROPPED = 'dropped';

    /** Marks sent back to the lecturer: closes by itself once they are submitted again. */
    public const RETURNED = 'returned';

    public const ACTIONS = [
        'student' => [
            'meet' => 'Meet the student', 'tutor' => 'Extra classes or tutoring', 'parents' => 'Speak to the parents',
            'counsel' => 'Send to the counsellor', 'resit' => 'Advise on the resit', 'praise' => 'Congratulate', 'other' => 'Something else',
        ],
        'course' => [
            'meet' => 'Meet the lecturer', 'scripts' => 'Look at a sample of the scripts', 'paper' => 'Review the exam paper',
            'extra' => 'Extra classes for the course', 'support' => 'Support with the teaching', 'praise' => 'Congratulate', 'other' => 'Something else',
        ],
        'lecturer' => [
            'meet' => 'Meet the lecturer', 'scripts' => 'Look at a sample of the scripts', 'support' => 'Support with the teaching',
            'visit' => 'Visit a class', 'praise' => 'Congratulate', 'other' => 'Something else',
        ],
    ];

    protected $fillable = [
        'about', 'student_id', 'program_id', 'subject_id', 'user_id', 'session_id', 'period', 'stage', 'action', 'reason', 'figure', 'note',
        'assigned_to', 'due_on', 'status', 'outcome', 'created_by', 'closed_by', 'closed_at',
    ];

    protected $casts = ['due_on' => 'date', 'closed_at' => 'datetime', 'figure' => 'float'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function lecturer()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function session()
    {
        return $this->belongsTo(Session::class);
    }

    public function actionLabel(): string
    {
        return $this->action === self::RETURNED ? __('Marks sent back') : __(self::ACTIONS[$this->about][$this->action] ?? $this->action);
    }

    /** Who or what it is about, in words. */
    public function subjectLine(): string
    {
        return match ($this->about) {
            'student' => $this->student ? trim($this->student->first_name . ' ' . $this->student->last_name) : __('Former student'),
            'lecturer' => $this->lecturer ? $this->lecturer->name : __('Former staff'),
            default => $this->subject ? $this->subject->code . ' ' . $this->subject->title : __('A course'),
        };
    }

    public function isLate(): bool
    {
        return $this->status === self::OPEN && $this->due_on && $this->due_on->lt(today());
    }
}
