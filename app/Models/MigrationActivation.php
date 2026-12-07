<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One go-live step: a group of migrated students whose logins were switched
 * on together, each with a temporary password printed on a slip.
 */
class MigrationActivation extends Model
{
    protected $fillable = ['migration_batch_id', 'filters', 'students', 'emailed', 'history', 'created_by'];

    protected $casts = [
        'filters' => 'array',
        'history' => 'array',
    ];

    public function batch()
    {
        return $this->belongsTo(MigrationBatch::class, 'migration_batch_id');
    }

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function studentsActivated()
    {
        return $this->hasMany(Student::class, 'activation_id');
    }

    /** "Current students, HND - NURSING, intake 2024" */
    public function groupLabel(): string
    {
        return \App\Services\Migration\LoginActivation::describe($this->filters ?? []);
    }
}
