<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\User;
use Carbon\Carbon;
use App\Traits\Auditable;

class ClassSession extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'class_routine_id',
        'teacher_id',
        'subject_id',
        'program_id',
        'session_id',
        'semester_id',
        'section_id',
        'date',
        'scheduled_start_time',
        'scheduled_end_time',
        'actual_start_time',
        'actual_end_time',
        'actual_duration_minutes',
        'status',
        'is_scheduled',
        'is_extra_class',
        'topic_covered',
        'learning_objectives',
        'teaching_methods',
        'materials_used',
        'assignments_given',
        'remarks',
        'class_rep_enroll_id',
        'logbook_delegated',
        'logbook_filled_by',
        'attendance_delegated',
        'hod_user_id',
        'lecturer_attendance_status',
        'lecturer_attendance_synced',
    ];

    protected $casts = [
        'date' => 'date',
        'is_scheduled' => 'boolean',
        'is_extra_class' => 'boolean',
        'logbook_delegated' => 'boolean',
        'attendance_delegated' => 'boolean',
        'lecturer_attendance_synced' => 'boolean',
    ];

    /**
     * Accessor for actual_start_time - converts TIME string to Carbon
     */
    public function getActualStartTimeAttribute($value)
    {
        if (is_null($value)) {
            return null;
        }
        // If value already contains a date (datetime format), parse directly
        if (strlen($value) > 8) {
            return Carbon::parse($value);
        }
        // Combine with date for full datetime, or create time-only Carbon
        if ($this->attributes['date'] ?? null) {
            $dateStr = $this->attributes['date'];
            if ($dateStr instanceof \DateTime || $dateStr instanceof Carbon) {
                $dateStr = $dateStr->format('Y-m-d');
            } elseif (is_string($dateStr) && strlen($dateStr) > 10) {
                // Extract just the date part if it includes time (e.g., "2025-12-08 00:00:00")
                $dateStr = substr($dateStr, 0, 10);
            }
            return Carbon::parse($dateStr . ' ' . $value);
        }
        return Carbon::createFromFormat('H:i:s', $value);
    }

    /**
     * Accessor for actual_end_time - converts TIME string to Carbon
     */
    public function getActualEndTimeAttribute($value)
    {
        if (is_null($value)) {
            return null;
        }
        // If value already contains a date (datetime format), parse directly
        if (strlen($value) > 8) {
            return Carbon::parse($value);
        }
        // Combine with date for full datetime, or create time-only Carbon
        if ($this->attributes['date'] ?? null) {
            $dateStr = $this->attributes['date'];
            if ($dateStr instanceof \DateTime || $dateStr instanceof Carbon) {
                $dateStr = $dateStr->format('Y-m-d');
            } elseif (is_string($dateStr) && strlen($dateStr) > 10) {
                // Extract just the date part if it includes time (e.g., "2025-12-08 00:00:00")
                $dateStr = substr($dateStr, 0, 10);
            }
            return Carbon::parse($dateStr . ' ' . $value);
        }
        return Carbon::createFromFormat('H:i:s', $value);
    }

    /**
     * Accessor for scheduled_start_time - converts TIME string to Carbon
     */
    public function getScheduledStartTimeAttribute($value)
    {
        if (is_null($value)) {
            return null;
        }
        // If value already contains a date (datetime format), parse directly
        if (strlen($value) > 8) {
            return Carbon::parse($value);
        }
        if ($this->attributes['date'] ?? null) {
            $dateStr = $this->attributes['date'];
            if ($dateStr instanceof \DateTime || $dateStr instanceof Carbon) {
                $dateStr = $dateStr->format('Y-m-d');
            } elseif (is_string($dateStr) && strlen($dateStr) > 10) {
                // Extract just the date part if it includes time (e.g., "2025-12-08 00:00:00")
                $dateStr = substr($dateStr, 0, 10);
            }
            return Carbon::parse($dateStr . ' ' . $value);
        }
        return Carbon::createFromFormat('H:i:s', $value);
    }

    /**
     * Accessor for scheduled_end_time - converts TIME string to Carbon
     */
    public function getScheduledEndTimeAttribute($value)
    {
        if (is_null($value)) {
            return null;
        }
        // If value already contains a date (datetime format), parse directly
        if (strlen($value) > 8) {
            return Carbon::parse($value);
        }
        if ($this->attributes['date'] ?? null) {
            $dateStr = $this->attributes['date'];
            if ($dateStr instanceof \DateTime || $dateStr instanceof Carbon) {
                $dateStr = $dateStr->format('Y-m-d');
            } elseif (is_string($dateStr) && strlen($dateStr) > 10) {
                // Extract just the date part if it includes time (e.g., "2025-12-08 00:00:00")
                $dateStr = substr($dateStr, 0, 10);
            }
            return Carbon::parse($dateStr . ' ' . $value);
        }
        return Carbon::createFromFormat('H:i:s', $value);
    }

    /**
     * Status constants
     */
    const STATUS_PENDING = 'pending';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_CANCELLED = 'cancelled';

    /**
     * Lecturer attendance status constants. 1 and 2 are the same in the hourly
     * register; a half is not (4 is a holiday there): see syncLecturerAttendance().
     */
    const ATTENDANCE_PRESENT = 1;
    const ATTENDANCE_ABSENT = 2;
    const ATTENDANCE_LATE = 3;
    const ATTENDANCE_HALF_DAY = 4;

    /**
     * Get the scheduled class routine
     */
    public function classRoutine()
    {
        return $this->belongsTo(ClassRoutine::class, 'class_routine_id');
    }

    /**
     * Get the teacher/lecturer
     */
    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    /**
     * Get the subject
     */
    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }

    /**
     * Get the program
     */
    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    /**
     * Get the session (academic year)
     */
    public function session()
    {
        return $this->belongsTo(Session::class, 'session_id');
    }

    /**
     * Get the semester
     */
    public function semester()
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    /**
     * Get the section
     */
    public function section()
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    /**
     * Get the class representative
     */
    public function classRep()
    {
        return $this->belongsTo(StudentEnroll::class, 'class_rep_enroll_id');
    }

    /**
     * Get the HOD user
     */
    public function hod()
    {
        return $this->belongsTo(User::class, 'hod_user_id');
    }

    /**
     * Get the logbook entry
     */
    public function logbook()
    {
        return $this->hasOne(ClassLogbook::class, 'class_session_id');
    }

    /**
     * Get student attendances for this session
     */
    public function studentAttendances()
    {
        return $this->hasMany(StudentClassAttendance::class, 'class_session_id');
    }

    /**
     * Get chat messages for this session
     */
    public function messages()
    {
        return $this->hasMany(ClassSessionMessage::class, 'class_session_id');
    }

    /**
     * Get student notes for this session
     */
    public function studentNotes()
    {
        return $this->hasMany(StudentClassNote::class, 'class_session_id');
    }

    /**
     * Get alerts for this session
     */
    public function alerts()
    {
        return $this->hasMany(ClassSessionAlert::class, 'class_session_id');
    }

    /**
     * Get questions for this session
     */
    public function questions()
    {
        return $this->hasMany(ClassSessionQuestion::class, 'class_session_id');
    }

    /**
     * Get student attendances for this session
     */
    public function attendances()
    {
        return $this->hasMany(StudentClassAttendance::class, 'class_session_id');
    }

    /**
     * Scope for filtering by date
     */
    /**
     * Sessions of the same course as this one: the course itself and, when it
     * is in a course group, the other programmes' courses of that group. The
     * joint-class lookups (same lecturer, date and start) use it, so AGE118H
     * and MGT1101H taught together are one class, not two.
     */
    public function scopeSameCourseAs($query, $subjectId)
    {
        return $query->whereIn('subject_id', \App\Services\Academic\CourseGroups::memberIds((int) $subjectId));
    }

    /**
     * Whose classes may this person look at? Somebody who takes classes and
     * does not run the module sees their own: the pages carry the class chat
     * and who asked what. Offices and heads of department see them all.
     */
    public static function ownOnly($user): bool
    {
        return $user->can('class-session-create') && !$user->can('class-session-edit') && !$user->can('class-session-delete');
    }

    /**
     * This class and the other programmes sitting in the same room: one
     * lecturer, one course (or course group), one date and one start time.
     */
    public function jointClass()
    {
        return static::where('teacher_id', $this->teacher_id)
            ->where('date', $this->getRawOriginal('date'))
            ->sameCourseAs($this->subject_id)
            ->where('scheduled_start_time', $this->getRawOriginal('scheduled_start_time'));
    }

    /**
     * The enrolments that belong on this class's register: active students of
     * the programme, year, semester and section who registered for the course.
     * One per matricule, the newest.
     */
    public function rosterEnrolments()
    {
        return StudentEnroll::where('status', '1')
            ->where('program_id', $this->program_id)
            ->where('session_id', $this->session_id)
            ->where('semester_id', $this->semester_id)
            ->when($this->section_id, fn ($q) => $q->where('section_id', $this->section_id))
            ->whereHas('subjects', fn ($q) => $q->where('subject_id', $this->subject_id))
            ->whereHas('student', fn ($q) => $q->where('status', '1'))
            ->with('student')
            ->orderByDesc('id')
            ->get()
            ->unique('matricule')
            ->values();
    }

    /**
     * The student number in what was scanned or typed. A card's QR carries a
     * verification link ending in the matricule; its barcode, and a person at
     * the keyboard, give the bare matricule.
     */
    public static function studentNumber(string $scanned): string
    {
        $scanned = trim($scanned);

        if (preg_match('/student(?:\/|%2F)verify(?:\/|%2F)([^%\/\?\s]+)/i', $scanned, $m)) {
            return urldecode($m[1]);
        }

        if (filter_var($scanned, FILTER_VALIDATE_URL) && ($path = parse_url($scanned, PHP_URL_PATH))) {
            $parts = explode('/', trim($path, '/'));

            return end($parts);
        }

        return $scanned;
    }

    public function scopeForDate($query, $date)
    {
        return $query->whereDate('date', $date);
    }

    /**
     * Scope for filtering by teacher
     */
    public function scopeForTeacher($query, $teacherId)
    {
        return $query->where('teacher_id', $teacherId);
    }

    /**
     * Scope for filtering by status
     */
    public function scopeWithStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope for scheduled classes only
     */
    public function scopeScheduledOnly($query)
    {
        return $query->where('is_scheduled', true);
    }

    /**
     * Scope for extra classes only
     */
    public function scopeExtraOnly($query)
    {
        return $query->where('is_extra_class', true);
    }

    /**
     * Get scheduled duration in minutes
     */
    public function getScheduledDurationMinutesAttribute()
    {
        if ($this->scheduled_start_time && $this->scheduled_end_time) {
            $start = \Carbon\Carbon::parse($this->scheduled_start_time);
            $end = \Carbon\Carbon::parse($this->scheduled_end_time);
            return $start->diffInMinutes($end);
        }
        return 0;
    }

    /**
     * Get the time when the first student clocked in (across all joint sessions)
     */
    public function getFirstClockInTimeAttribute()
    {
        // Get all joint session IDs (same teacher, date, subject, start time)
        $jointSessionIds = self::where('teacher_id', $this->teacher_id)
            ->where('date', $this->attributes['date'] ?? $this->date)
            ->sameCourseAs($this->subject_id)
            ->where('scheduled_start_time', $this->attributes['scheduled_start_time'] ?? null)
            ->pluck('id')
            ->toArray();
        
        if (empty($jointSessionIds)) {
            $jointSessionIds = [$this->id];
        }
        
        // Find first clock-in across all joint sessions
        $firstAttendance = StudentClassAttendance::whereIn('class_session_id', $jointSessionIds)
            ->whereNotNull('clock_in_time')
            ->orderBy('clock_in_time', 'asc')
            ->first();
        
        return $firstAttendance ? $firstAttendance->clock_in_time : null;
    }

    /**
     * When the class is expected to end: its timetabled end.
     *
     * The kiosk used to show "first scan + length of the class", while
     * scanning out, the nightly job and the next class all went by the
     * timetable. A class that began half an hour late therefore said "30
     * minutes remaining" at the moment the first student scanning out ended it
     * for everybody.
     */
    public function getCalculatedEndTimeAttribute()
    {
        return $this->scheduled_end_time;
    }

    /**
     * Get remaining minutes until calculated end time
     */
    public function getRemainingMinutesAttribute()
    {
        $calculatedEnd = $this->calculated_end_time;
        
        if ($calculatedEnd && $this->status === self::STATUS_IN_PROGRESS) {
            $now = Carbon::now();
            if ($now->lt($calculatedEnd)) {
                return $now->diffInMinutes($calculatedEnd);
            }
            return 0; // Class time has ended
        }
        
        return null;
    }

    /**
     * Check if class time has exceeded the calculated end time
     */
    public function getIsOvertimeAttribute()
    {
        $calculatedEnd = $this->calculated_end_time;
        
        if ($calculatedEnd && $this->status === self::STATUS_IN_PROGRESS) {
            return Carbon::now()->gt($calculatedEnd);
        }
        
        return false;
    }

    /**
     * Get overtime minutes (how long past the calculated end time)
     */
    public function getOvertimeMinutesAttribute()
    {
        $calculatedEnd = $this->calculated_end_time;
        
        if ($calculatedEnd && $this->status === self::STATUS_IN_PROGRESS && $this->is_overtime) {
            return Carbon::now()->diffInMinutes($calculatedEnd);
        }
        
        return 0;
    }

    /**
     * Minutes since the lecturer started the class. The recorded length of the
     * class counts from there too.
     */
    public function getElapsedMinutesAttribute()
    {
        if ($this->actual_start_time && $this->status === self::STATUS_IN_PROGRESS) {
            return $this->actual_start_time->diffInMinutes(Carbon::now());
        }

        return 0;
    }

    /** How far the class is, between its start and its timetabled end. */
    public function getProgressPercentageAttribute()
    {
        $elapsed = $this->elapsed_minutes;
        $whole = $elapsed + (int) $this->remaining_minutes;

        return $whole > 0 ? min(100, round(($elapsed / $whole) * 100, 1)) : 0;
    }

    /**
     * Get duration percentage (actual vs scheduled)
     */
    public function getDurationPercentageAttribute()
    {
        $scheduled = $this->scheduled_duration_minutes;
        if ($scheduled > 0 && $this->actual_duration_minutes > 0) {
            return round(($this->actual_duration_minutes / $scheduled) * 100, 2);
        }
        return 0;
    }

    /**
     * Check if minimum duration is met
     */
    public function meetsMinimumDuration($minimumPercentage = 70)
    {
        return $this->duration_percentage >= $minimumPercentage;
    }

    /**
     * Get present students count
     */
    public function getPresentCountAttribute()
    {
        return $this->studentAttendances()->whereNotNull('clock_in_time')->count();
    }

    /**
     * Get clocked out students count
     */
    public function getClockedOutCountAttribute()
    {
        return $this->studentAttendances()->where('has_clocked_out', true)->count();
    }

    /**
     * Start the class session
     */
    public function start()
    {
        $this->update([
            'actual_start_time' => now(),
            'status' => self::STATUS_IN_PROGRESS,
        ]);
    }

    /**
     * End the class session (and all joint sessions if applicable)
     */
    public function end($endTime = null, $endJointSessions = true)
    {
        $endTime = $endTime ?? now();
        
        // End this session
        $this->endSingle($endTime);
        
        // End all joint sessions if applicable
        if ($endJointSessions) {
            $jointSessions = ClassSession::where('teacher_id', $this->teacher_id)
                ->where('date', $this->getRawOriginal('date'))
                ->sameCourseAs($this->subject_id)
                ->where('scheduled_start_time', $this->getRawOriginal('scheduled_start_time'))
                ->where('id', '!=', $this->id)
                ->where('status', self::STATUS_IN_PROGRESS)
                ->get();
            
            foreach ($jointSessions as $jointSession) {
                $jointSession->endSingle($endTime);
            }
        }
    }
    
    /**
     * End a single session (internal method - use end() to handle joint sessions)
     */
    protected function endSingle($endTime = null)
    {
        $endTime = \Carbon\Carbon::parse($endTime ?? now());
        $startTime = \Carbon\Carbon::parse($this->actual_start_time);

        // A class opened after its timetabled end and closed "at its timetabled
        // end" by the nightly job cannot finish before it began.
        if ($endTime->lt($startTime)) {
            $endTime = $startTime->copy();
        }

        $duration = $startTime->diffInMinutes(\Carbon\Carbon::parse($endTime));
        
        $this->update([
            'actual_end_time' => $endTime,
            'actual_duration_minutes' => $duration,
            'status' => self::STATUS_COMPLETED,
        ]);
        
        // Anyone still clocked in when the class ends ATTENDED it. Close their
        // record at the end time first, so markIncompleteAttendances() below
        // only catches the students who genuinely never arrived.
        //
        // This used to sit in the controller AFTER end() had already run, where
        // it could never match a row, so every attendee was being recorded
        // absent. Doing it here means the kiosk's End Class, the first
        // clock-out after the scheduled end, and the nightly command all
        // behave the same.
        if (\App\Models\AttendanceSetting::getValue('auto_clock_out_enabled', true)) {
            $this->autoClockOutRemaining($endTime);
        }

        // Mark students who clocked in but never clocked out as Incomplete/Absent
        $this->markIncompleteAttendances();

        // Whichever way the class ended - the End button, a student scanning
        // out after time, or the nightly job - the lecturer's hour is recorded
        // here. Only the End button used to do it, so the other two ways lost
        // the hour for good.
        $this->syncLecturerIfReady();
    }

    /**
     * Record the lecturer's hour, when the class is over and the logbook says
     * what was taught (unless the school does not ask for a logbook).
     */
    public function syncLecturerIfReady(): bool
    {
        if ($this->status !== self::STATUS_COMPLETED
            || !AttendanceSetting::getValue('lecturer_attendance_auto_sync', true)) {
            return false;
        }

        if (AttendanceSetting::getValue('require_logbook_completion', true)) {
            $logbook = $this->logbook()->first();

            if (!$logbook || !$logbook->is_completed) {
                return false;
            }
        }

        return (bool) $this->syncLecturerAttendance();
    }

    /** What became of the lecturer's hour, in words for the lecturer. */
    public function hourNote(): string
    {
        if ($this->status !== self::STATUS_COMPLETED || !AttendanceSetting::getValue('lecturer_attendance_auto_sync', true)) {
            return '';
        }

        if (!$this->lecturer_attendance_synced) {
            return 'Your hour is recorded once the logbook has a topic.';
        }

        $ran = 'the class ran for ' . round($this->duration_percentage) . '% of its time';

        return match ((int) $this->lecturer_attendance_status) {
            self::ATTENDANCE_PRESENT => 'Your hour is recorded.',
            self::ATTENDANCE_HALF_DAY => "Your hour is recorded as a half: {$ran}.",
            default => "Your hour is recorded as not taught: {$ran}.",
        };
    }

    /**
     * Write the logbook, for every programme of the class.
     *
     * Only the fields given are written: each form shows some of them, and a
     * form that left the others out used to wipe them. A logbook with a topic
     * is complete; nothing on any screen ever said so before, so no logbook
     * was ever complete and no lecturer's hour was ever recorded.
     *
     * Returns the number of class records written.
     */
    public function fillLogbook(array $fields, string $by = 'lecturer', ?int $repEnrollId = null): int
    {
        $allowed = ['topic_covered', 'content_summary', 'learning_objectives', 'teaching_methods',
            'materials_used', 'assignments_given', 'remarks'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        $count = 0;

        foreach ($this->jointClass()->whereIn('status', [self::STATUS_IN_PROGRESS, self::STATUS_COMPLETED])->get() as $class) {
            $logbook = ClassLogbook::firstOrNew(['class_session_id' => $class->id]);
            $logbook->fill($fields);
            $logbook->created_by ??= $class->teacher_id;
            $logbook->updated_by = $by === 'lecturer' ? auth('web')->id() : null;

            if ($repEnrollId) {
                $logbook->class_rep_student_id = $repEnrollId;
            }

            $complete = $logbook->hasMinimumContent();
            $logbook->completed_at = $complete ? ($logbook->completed_at ?? now()) : null;
            $logbook->is_completed = $complete;
            $logbook->save();

            // The class record keeps a copy of what it has columns for.
            $class->update(array_diff_key($fields, ['content_summary' => true]) + ($fields ? ['logbook_filled_by' => $by] : []));
            $class->setRelation('logbook', $logbook);
            $class->syncLecturerIfReady();
            $count++;
        }

        return $count;
    }

    /**
     * Take back a class that was started by mistake: its register, its logbook
     * and what it wrote to the attendance records all go, and it is left
     * waiting to be started, as before.
     */
    public function undoStart(): void
    {
        $this->clearRegister();
        $this->logbook()->delete();
        $this->update([
            'status' => self::STATUS_PENDING,
            'actual_start_time' => null,
            'actual_end_time' => null,
            'actual_duration_minutes' => null,
            'class_rep_enroll_id' => null,
            'logbook_delegated' => false,
            'attendance_delegated' => false,
            'remarks' => null,
        ]);
    }

    /** Remove this class's register, and the attendance records it wrote. */
    public function clearRegister(): void
    {
        foreach ($this->studentAttendances()->get() as $attendance) {
            $row = $this->registerRow($attendance);

            if ($row && $this->writtenByKiosk($row) && !$this->attendedAnotherToday($attendance)) {
                $row->delete();
            }

            $attendance->delete();
        }
    }

    /** The student's attendance record for this course on this day, if any. */
    protected function registerRow($attendance)
    {
        return StudentAttendance::where('student_enroll_id', $attendance->student_enroll_id)
            ->where('subject_id', $this->subject_id)
            ->where('date', $this->getRawOriginal('date'))
            ->first();
    }

    /** Was this attendance record written by the kiosk, and not by a person? */
    protected function writtenByKiosk(StudentAttendance $row): bool
    {
        return str_contains((string) $row->note, '(Class Session)')
            || $row->note === 'Auto-synced from Class Session Tracking';
    }

    /** Did the student scan in to another class of this course today? */
    protected function attendedAnotherToday($attendance): bool
    {
        return StudentClassAttendance::where('student_enroll_id', $attendance->student_enroll_id)
            ->where('id', '!=', $attendance->id)
            ->whereNotNull('clock_in_time')
            ->where('status', '!=', StudentClassAttendance::STATUS_INCOMPLETE)
            ->whereHas('classSession', fn ($q) => $q->where('subject_id', $this->subject_id)
                ->where('date', $this->getRawOriginal('date')))
            ->exists();
    }

    /**
     * Close the record of everyone still clocked in, at the class end time.
     *
     * Deliberately not StudentClassAttendance::clockOut(): that decides whether
     * the clock-out should itself end the class, which would recurse straight
     * back into here.
     */
    protected function autoClockOutRemaining($endTime = null)
    {
        $endTime = $endTime ?? now();

        $remaining = $this->studentAttendances()
            ->whereNotNull('clock_in_time')
            ->where('has_clocked_out', false)
            ->get();

        foreach ($remaining as $attendance) {
            $attendance->update([
                'clock_out_time' => $endTime,
                'duration_minutes' => $attendance->clock_in_time
                    ? $attendance->clock_in_time->diffInMinutes($endTime)
                    : 0,
                'has_clocked_out' => true,
            ]);

            // Their presence is already in the register from the scan in; this
            // keeps the two in step now that the record is closed.
            $attendance->syncToStudentAttendance();
        }
    }

    /**
     * Mark students who clocked in but never clocked out as Incomplete (Absent)
     * This is called when class ends to finalize attendance
     */
    public function markIncompleteAttendances()
    {
        // Get all students who clocked in but never clocked out
        $incompleteAttendances = $this->studentAttendances()
            ->whereNotNull('clock_in_time')
            ->where('has_clocked_out', false)
            ->get();
        
        foreach ($incompleteAttendances as $attendance) {
            // Update status to Incomplete
            $attendance->update([
                'status' => StudentClassAttendance::STATUS_INCOMPLETE,
                'has_clocked_out' => true, // Mark as processed
                'clock_out_time' => now(),
                'duration_minutes' => $attendance->clock_in_time 
                    ? $attendance->clock_in_time->diffInMinutes(now()) 
                    : 0,
            ]);
            
            // Sync to main attendance table as Absent
            $this->syncIncompleteToStudentAttendance($attendance);
        }
        
        // Also mark students who never clocked in at all as Absent
        $absentAttendances = $this->studentAttendances()
            ->whereNull('clock_in_time')
            ->get();
        
        foreach ($absentAttendances as $attendance) {
            $attendance->update([
                'status' => StudentClassAttendance::STATUS_ABSENT,
            ]);
            
            // Sync to main attendance table as Absent
            $this->syncIncompleteToStudentAttendance($attendance);
        }
    }

    /**
     * Sync incomplete/absent attendance to main StudentAttendance table
     */
    protected function syncIncompleteToStudentAttendance($attendance)
    {
        // The attendance records hold one mark per student, course and day.
        // Somebody who sat through the morning class was turned absent by
        // missing the afternoon one; and a student the office had excused, or
        // the lecturer had marked by hand, was turned absent for not scanning.
        $row = $this->registerRow($attendance);

        if (($row && !$this->writtenByKiosk($row)) || $this->attendedAnotherToday($attendance)) {
            return;
        }

        // Mark as Absent (2) in main attendance table
        StudentAttendance::updateOrCreate(
            [
                'student_enroll_id' => $attendance->student_enroll_id,
                'subject_id' => $this->subject_id,
                'date' => $this->date,
            ],
            [
                'time' => $attendance->clock_in_time 
                    ? $attendance->clock_in_time->format('H:i:s') 
                    : $this->scheduled_start_time,
                'attendance' => 2, // Absent
                'note' => $attendance->clock_in_time 
                    ? 'Incomplete: Clocked in but never clocked out (Class Session)' 
                    : 'Absent: Never attended class (Class Session)',
                'created_by' => $this->teacher_id,
                'updated_by' => $this->teacher_id,
            ]
        );
    }

    /**
     * Cancel the class session
     */
    public function cancel()
    {
        $this->update([
            'status' => self::STATUS_CANCELLED,
        ]);
    }

    /**
     * Determine lecturer attendance status based on class completion
     */
    public function determineLecturerAttendanceStatus($minimumPercentage = 70)
    {
        if ($this->status !== self::STATUS_COMPLETED) {
            return self::ATTENDANCE_ABSENT;
        }

        $percentage = $this->duration_percentage;
        
        if ($percentage >= $minimumPercentage) {
            return self::ATTENDANCE_PRESENT;
        } elseif ($percentage >= ($minimumPercentage / 2)) {
            return self::ATTENDANCE_HALF_DAY;
        } else {
            return self::ATTENDANCE_ABSENT;
        }
    }

    /**
     * Sync lecturer attendance to staff_hourly_attendances table
     */
    public function syncLecturerAttendance()
    {
        if ($this->lecturer_attendance_synced) {
            return false;
        }

        $minimumPercentage = AttendanceSetting::getValue('minimum_class_duration_percentage', 70);
        $status = $this->determineLecturerAttendanceStatus($minimumPercentage);
        
        // One lecture is one hour of the lecturer's time, however many
        // programmes sit in it: a joint class (the same course, or courses of
        // one course group) updates the hour the first programme's session
        // recorded instead of adding another. Matched on the stored date and
        // time: the model reads scheduled_start_time back as a full date-time,
        // which never equals the TIME column, so every programme's session
        // used to add its own hour.
        $date = $this->getRawOriginal('date') ?: optional($this->date)->format('Y-m-d');
        $start = $this->getRawOriginal('scheduled_start_time') ?: optional($this->scheduled_start_time)->format('H:i:s');
        $existing = StaffHourlyAttendance::where('user_id', $this->teacher_id)
            ->where('date', $date)
            ->where('start_time', $start)
            ->whereIn('subject_id', \App\Services\Academic\CourseGroups::memberIds((int) $this->subject_id))
            ->orderBy('id')
            ->first();

        // The hour needs a section. An extra class for "all sections" has none:
        // take its students', or the one this course is given to the lecturer in.
        $section = $this->section_id
            ?? optional(optional($this->studentAttendances()->with('studentEnroll')->first())->studentEnroll)->section_id
            ?? ClassRoutine::withAssigned()->where('teacher_id', $this->teacher_id)->where('subject_id', $this->subject_id)
                ->where('program_id', $this->program_id)->latest('id')->value('section_id');

        $hourlyAttendance = StaffHourlyAttendance::updateOrCreate(
            $existing ? ['id' => $existing->id] : [
                'user_id' => $this->teacher_id,
                'subject_id' => $this->subject_id,
                'date' => $date,
                'start_time' => $start,
            ],
            [
                'session_id' => $this->session_id,
                'program_id' => $this->program_id,
                'semester_id' => $this->semester_id,
                'section_id' => $section,
                'end_time' => $this->scheduled_end_time,
                // In the register 4 is a holiday, which is what a half class
                // used to be put down as, and it was paid nothing.
                'attendance' => $status === self::ATTENDANCE_HALF_DAY ? StaffHourlyAttendance::HALF : $status,
                'note' => $this->topic_covered ? 'Topic: ' . $this->topic_covered : null,
            ]
        );

        // Update sync status
        $this->update([
            'lecturer_attendance_status' => $status,
            'lecturer_attendance_synced' => true,
        ]);

        return $hourlyAttendance;
    }
}
