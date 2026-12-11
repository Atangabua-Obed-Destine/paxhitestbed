<?php

namespace App\Models;

use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the senate decided for one flagged student at a meeting.
 */
class SenateStudentDecision extends Model
{
    public const CONTINUE = 'continue';
    public const WARNING = 'warning';
    public const PROBATION = 'probation';
    public const DISMISSED = 'dismissed';
    public const DEFERRED = 'deferred';

    protected $fillable = [
        'senate_deliberation_id', 'student_enroll_id', 'student_id', 'program_id',
        'standing', 'gpa', 'decision', 'note', 'decided_by',
    ];

    /** Students do not repeat: they carry over the courses they failed. */
    public static function labels(): array
    {
        return [
            self::CONTINUE => __('Continues, carrying over failed courses'),
            self::WARNING => __('Continues with an academic warning'),
            self::PROBATION => __('Continues on academic probation'),
            self::DISMISSED => __('Dismissal confirmed'),
            self::DEFERRED => __('Decision deferred'),
        ];
    }

    public function label(): string
    {
        return static::labels()[$this->decision] ?? $this->decision;
    }

    public function deliberation(): BelongsTo
    {
        return $this->belongsTo(SenateDeliberation::class, 'senate_deliberation_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
