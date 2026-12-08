<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\User;
use App\Traits\Auditable;

/**
 * One weekly class on the timetable: or, with no day, times and room, a lecturer
 * assigned to a course that has no class hour (an internship).
 *
 * Every query leaves the second kind out, so no timetable has to know about it.
 * Ask withAssigned() when the question is who teaches a course rather than when.
 * Subject::classes() already does.
 */
class ClassRoutine extends Model
{
    use Auditable;
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'teacher_id', 'subject_id', 'room_id', 'session_id', 'program_id', 'semester_id', 'section_id', 'start_time', 'end_time', 'day', 'status',
    ];

    protected static function booted()
    {
        static::addGlobalScope('timetable', fn (Builder $q) => $q->whereNotNull($q->getModel()->getTable() . '.day'));

        // Once a course has a class hour, the timetable says who teaches it.
        static::created(function (self $class) {
            if ($class->day !== null) {
                static::assignedTo((int) $class->subject_id, (int) $class->session_id, (int) optional($class->semester)->semester_type)->get()->each->delete();
            }
        });
    }

    /** The lecturers assigned without a class hour to one course (with its course group) in a session and semester type. */
    public static function assignedTo(int $subjectId, int $sessionId, int $semesterType): Builder
    {
        return static::withAssigned()->whereNull('day')->where('session_id', $sessionId)
            ->whereIn('subject_id', \App\Services\Academic\CourseGroups::memberIds($subjectId))
            ->whereHas('semester', fn ($q) => $q->where('semester_type', $semesterType)->where('is_resit', 0));
    }

    /** Also the lecturers assigned to a course without a class hour. */
    public function scopeWithAssigned(Builder $query): Builder
    {
        return $query->withoutGlobalScope('timetable');
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }

    public function room()
    {
        return $this->belongsTo(ClassRoom::class, 'room_id');
    }

    public function session()
    {
        return $this->belongsTo(Session::class, 'session_id');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function section()
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    /**
     * Custom audit description
     */
    public function getAuditDescription($event)
    {
        // Load relationships if not loaded
        try {
            $this->loadMissing(['teacher', 'subject', 'room']);
        } catch (\Exception $e) {
            // Silently handle loading errors
        }
        
        // Get teacher name with fallback
        $teacherName = 'Unknown Teacher';
        if ($this->teacher) {
            $teacherName = $this->teacher->name ?? 'Teacher #' . $this->teacher_id;
        } elseif ($this->teacher_id) {
            $teacher = \App\User::find($this->teacher_id);
            $teacherName = $teacher ? ($teacher->name ?? 'Teacher #' . $this->teacher_id) : 'Teacher #' . $this->teacher_id;
        }
        
        // Get subject title with fallback
        $subjectTitle = 'Unknown Subject';
        if ($this->subject) {
            $subjectTitle = $this->subject->title ?? 'Subject #' . $this->subject_id;
        } elseif ($this->subject_id) {
            $subject = \App\Models\Subject::find($this->subject_id);
            $subjectTitle = $subject ? ($subject->title ?? 'Subject #' . $this->subject_id) : 'Subject #' . $this->subject_id;
        }
        
        if ($this->day === null) {
            return "Lecturer without a class hour {$event}: {$teacherName} for {$subjectTitle}";
        }

        // Get room title with fallback
        $roomTitle = 'Unknown Room';
        if ($this->room) {
            $roomTitle = $this->room->title ?? 'Room #' . $this->room_id;
        } elseif ($this->room_id) {
            $room = \App\Models\ClassRoom::find($this->room_id);
            $roomTitle = $room ? ($room->title ?? 'Room #' . $this->room_id) : 'Room #' . $this->room_id;
        }
        
        $day = $this->day ?? 'N/A';
        $startTime = $this->start_time ?? 'N/A';
        $endTime = $this->end_time ?? 'N/A';
        
        return "Class Routine {$event}: {$subjectTitle} by {$teacherName}, {$day} {$startTime}-{$endTime}, Room: {$roomTitle}";
    }
}
