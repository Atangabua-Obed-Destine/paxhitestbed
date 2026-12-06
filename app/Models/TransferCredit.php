<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * One of our programme's courses, as the registry judged it for a transfer
 * student: credited from the old school (with its mark) or owed here.
 * See App\Services\Academic\TransferCredits.
 */
class TransferCredit extends Model
{
    use Auditable;

    public const CREDITED = 'credited';
    public const OWED = 'owed';

    protected $fillable = [
        'student_id', 'student_transfer_id', 'program_id', 'semester_id', 'subject_id', 'decision',
        'source_code', 'source_title', 'source_mark', 'source_scale', 'marks', 'note',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'source_mark' => 'float',
        'marks' => 'float',
        'source_scale' => 'integer',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function transfer()
    {
        return $this->belongsTo(StudentTransfer::class, 'student_transfer_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function isCredited(): bool
    {
        return $this->decision === self::CREDITED;
    }
}
