<?php

namespace App\Models;

use App\Models\Concerns\IsDeadline;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;

/** A later marks deadline for one lecturer: one course, or all of them (no subject). */
class MarksDeadlineExtension extends Model
{
    use Auditable;
    use IsDeadline;

    public const SOON_DAYS = 7;
    public const IMMINENT_HOURS = 48;

    protected $fillable = ['marks_deadline_id', 'user_id', 'subject_id', 'closes_at', 'reason', 'granted_by'];

    protected $casts = ['closes_at' => 'datetime'];

    public function deadline()
    {
        return $this->belongsTo(MarksDeadline::class, 'marks_deadline_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\User::class);
    }

    public function granter()
    {
        return $this->belongsTo(\App\User::class, 'granted_by');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }
}
