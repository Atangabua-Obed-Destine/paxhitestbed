<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A mark typed on the marks sheet and not submitted yet. Never read by results:
 * only the marks sheet shows it, so the lecturer carries on where they stopped.
 */
class ExamMarkDraft extends Model
{
    protected $fillable = ['exam_id', 'mark', 'note', 'attendance', 'saved_by'];

    protected $casts = ['attendance' => 'array'];

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function saver()
    {
        return $this->belongsTo(\App\User::class, 'saved_by');
    }
}
