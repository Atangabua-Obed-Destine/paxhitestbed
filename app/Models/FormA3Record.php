<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class FormA3Record extends Model
{
    protected $fillable = [
        'student_id',
        'student_enroll_id',
        'session_id',
        'semester_id',
        'subjects_snapshot',
        'total_credits',
        'hnd_coordinator_name',
        'dir_acad_name',
        'verification_code',
    ];

    protected $casts = [
        'subjects_snapshot' => 'array',
    ];

    /**
     * Boot method to auto-generate verification code on creation
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($record) {
            if (empty($record->verification_code)) {
                $record->verification_code = 'FA3-' . strtoupper(Str::random(16));
            }
        });
    }

    /**
     * The course list a Form A3 records, from the courses given.
     *
     * @return array{0: array, 1: int} [snapshot, total credits]
     */
    public static function snapshotFor($subjects): array
    {
        $snapshot = [];
        $credits = 0;
        foreach ($subjects as $subject) {
            $snapshot[] = [
                'code' => $subject->code ?? '',
                'title' => $subject->title ?? '',
                'credits' => $subject->credit_hour ?? 0,
                'type' => $subject->subject_type ?? 0,
            ];
            $credits += (int) ($subject->credit_hour ?? 0);
        }

        return [$snapshot, $credits];
    }

    /**
     * Bring the course list up to the student's registration as it is now.
     *
     * The snapshot used to be written only when the student registered from
     * their own page. A course dropped anywhere else -- the admin Add/Drop
     * screen, the student's own drop button, a fix to the semester's course
     * setup -- left it on the form, and a renamed course kept its old title.
     * So the form follows the registration whenever it is shown, listed or
     * verified. Its verification code and signatory names are kept.
     *
     * @return bool whether anything changed
     */
    public function syncWithRegistration(): bool
    {
        $enrollment = $this->relationLoaded('enrollment') ? $this->enrollment : $this->enrollment()->first();
        if (!$enrollment) {
            return false;
        }

        [$snapshot, $credits] = self::snapshotFor($enrollment->relationLoaded('subjects') ? $enrollment->subjects : $enrollment->subjects()->get());

        if ($snapshot == ($this->subjects_snapshot ?? []) && (int) $this->total_credits === $credits) {
            return false;
        }

        $this->subjects_snapshot = $snapshot;
        $this->total_credits = $credits;
        $this->save();

        return true;
    }

    /**
     * Get the public verification URL for this Form A3
     */
    public function getVerificationUrlAttribute()
    {
        return url('verify-form-a3/' . $this->verification_code);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function enrollment()
    {
        return $this->belongsTo(StudentEnroll::class, 'student_enroll_id');
    }

    public function session()
    {
        return $this->belongsTo(Session::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }
}
