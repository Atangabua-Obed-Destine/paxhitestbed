<?php

namespace App\Models;

use App\Traits\Auditable;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** One duty over one faculty, programme or course (App\Services\Academic\StaffDuties). */
class StaffDuty extends Model
{
    use Auditable;

    protected $fillable = ['user_id', 'duty', 'scope_type', 'scope_id', 'lecturer_keeps_entry', 'created_by'];

    protected $casts = ['lecturer_keeps_entry' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** "Faculty: …", "Programme: …" or "Course: CODE Title". */
    public function scopeLabel(): string
    {
        switch ($this->scope_type) {
            case 'faculty':
                return __('Faculty') . ': ' . (Faculty::find($this->scope_id)->title ?? '#' . $this->scope_id);
            case 'program':
                return __('Programme') . ': ' . (Program::find($this->scope_id)->title ?? '#' . $this->scope_id);
            default:
                $s = Subject::find($this->scope_id);

                return __('Course') . ': ' . ($s ? $s->code . ' ' . $s->title : '#' . $this->scope_id);
        }
    }
}
