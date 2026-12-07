<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something the Registrar checked on the migration's reconciliation report:
 * a count's expected figure, why a GPA differs, or a transcript compared.
 * See App\Services\Migration\Reconciliation.
 */
class MigrationCheck extends Model
{
    public const COUNT = 'count';
    public const GPA = 'gpa';
    public const CGPA = 'cgpa';
    public const COURSE = 'course';
    public const SAMPLE = 'sample';

    protected $fillable = ['kind', 'key', 'expected', 'outcome', 'note', 'checked_by', 'checked_at'];

    protected $casts = [
        'expected' => 'float',
        'checked_at' => 'datetime',
    ];

    public function checker()
    {
        return $this->belongsTo(\App\User::class, 'checked_by');
    }
}
