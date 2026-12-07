<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A graduation from one programme.
 *
 * Written by Student > Course Graduation (source course_graduation) and by the
 * data migration's Graduations file (source migrated). One per student and
 * programme: a graduate who comes back for another programme gets a second
 * one when they finish it, and each certificate belongs to one of them.
 */
class StudentGraduation extends Model
{
    public const SOURCE_COURSE_GRADUATION = 'course_graduation';
    public const SOURCE_MIGRATED = 'migrated';

    protected $fillable = [
        'student_id', 'program_id', 'matricule', 'graduation_year', 'graduated_on', 'cgpa_printed', 'cgpa_computed',
        'credits_earned', 'class_of_degree', 'certificate_number', 'source', 'migration_batch_id', 'created_by',
    ];

    protected $casts = [
        'graduated_on' => 'date',
        'cgpa_printed' => 'decimal:2',
        'cgpa_computed' => 'decimal:2',
        'credits_earned' => 'decimal:2',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}
