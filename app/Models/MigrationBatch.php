<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One upload in the data migration: who sent which file, what it created, and
 * whether it was withdrawn.
 *
 * Every record an upload creates carries migration_batch_id, so an upload that
 * turns out to be wrong is taken back as a whole while nothing else depends
 * on it (App\Services\Migration\BatchWithdrawal).
 */
class MigrationBatch extends Model
{
    public const TYPE_STUDENTS = 'students';
    public const TYPE_MARKS = 'marks';
    public const TYPE_GRADUATIONS = 'graduations';

    public const STATUS_IMPORTED = 'imported';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_WITHDRAWN = 'withdrawn';

    protected $fillable = [
        'type', 'status', 'program_id', 'session_id', 'semester_id', 'out_of', 'file_name', 'stored_path', 'summary', 'created_by',
        'verified_by', 'verified_at', 'withdrawn_by', 'withdrawn_at', 'withdraw_reason',
    ];

    protected $casts = [
        'summary' => 'array',
        'verified_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }

    public function withdrawer()
    {
        return $this->belongsTo(\App\User::class, 'withdrawn_by');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function session()
    {
        return $this->belongsTo(Session::class, 'session_id');
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function verifier()
    {
        return $this->belongsTo(\App\User::class, 'verified_by');
    }

    public function students()
    {
        return $this->hasMany(Student::class, 'migration_batch_id');
    }

    public function enrolments()
    {
        return $this->hasMany(StudentEnroll::class, 'migration_batch_id');
    }

    /** "HND - NURSING, 2023/2024, FIRST SEMESTER - Y1" for a mark sheet. */
    public function sheetLabel(): ?string
    {
        if ($this->type !== self::TYPE_MARKS) {
            return null;
        }

        return implode(', ', array_filter([optional($this->program)->title, optional($this->session)->title, optional($this->semester)->title]));
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function isWithdrawn(): bool
    {
        return $this->status === self::STATUS_WITHDRAWN;
    }

    public function typeLabel(): string
    {
        return [
            self::TYPE_STUDENTS => __('Students'),
            self::TYPE_MARKS => __('Mark sheet'),
            self::TYPE_GRADUATIONS => __('Graduations'),
        ][$this->type] ?? ucfirst($this->type);
    }
}
