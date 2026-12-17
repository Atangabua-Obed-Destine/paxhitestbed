<?php

namespace App\Models;

use App\Services\Academic\CourseGroups;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use App\User;

class StaffHourlyAttendance extends Model
{
    const PRESENT = 1;
    const ABSENT = 2;
    const LEAVE = 3;
    const HOLIDAY = 4;

    /** The class ran for only part of its time: half its hours are paid. */
    const HALF = 5;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'user_id', 'subject_id', 'session_id', 'program_id', 'semester_id', 'section_id', 'start_time', 'end_time', 'date', 'attendance', 'note', 'created_by', 'updated_by',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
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

    /** How much of the class counts: all of it, half of it, or none. */
    public function share(): float
    {
        return match ((int) $this->attendance) {
            self::PRESENT => 1.0,
            self::HALF => 0.5,
            default => 0.0,
        };
    }

    /** Is the length of the class known? */
    public function hasTimes(): bool
    {
        return $this->start_time && $this->end_time
            && Carbon::parse($this->end_time)->greaterThan(Carbon::parse($this->start_time));
    }

    /** The minutes the lecturer is paid for. */
    public function paidMinutes(): float
    {
        return $this->hasTimes()
            ? Carbon::parse($this->start_time)->diffInMinutes(Carbon::parse($this->end_time)) * $this->share()
            : 0.0;
    }

    /**
     * Equal for two records (or timetable rows) of one lecture: the same
     * course, or courses of one course group, starting at the same time. Null
     * when there is no start time to tell by.
     */
    public static function lectureKey($row): ?string
    {
        return $row->start_time
            ? date('H:i:s', strtotime($row->start_time)) . '|' . CourseGroups::key((int) $row->subject_id)
            : null;
    }

    /**
     * One record per lecture. The register has a line for every programme, so
     * a joint class marked by hand is there once for each of them, but the
     * lecturer taught it once. The record that pays most stands for the class.
     */
    public static function lectures(Collection $records): Collection
    {
        return $records
            ->groupBy(fn ($r) => ($key = self::lectureKey($r)) === null
                ? 'record ' . $r->id
                : $r->user_id . '|' . date('Y-m-d', strtotime($r->date)) . '|' . $key)
            ->map(fn ($same) => $same->sortBy([
                fn ($a, $b) => $b->paidMinutes() <=> $a->paidMinutes(),
                fn ($a, $b) => $b->share() <=> $a->share(),
                fn ($a, $b) => $a->id <=> $b->id,
            ])->first())
            ->values();
    }

    /**
     * The record of one timetabled class among a day's records: its own, or
     * the one another programme of the same joint class has, or its own from
     * before the timetable moved it to another time.
     */
    public static function ofClass(Collection $records, $class, Collection $dayClasses): ?self
    {
        $key = self::lectureKey($class);
        $own = fn ($r) => (int) $r->subject_id === (int) $class->subject_id
            && (int) $r->program_id === (int) $class->program_id
            && (int) $r->section_id === (int) $class->section_id;
        $same = $records->filter(fn ($r) => self::lectureKey($r) === $key);
        $keys = $dayClasses->map(fn ($c) => self::lectureKey($c))->all();

        return $same->first($own)
            ?? $same->first()
            ?? $records->first(fn ($r) => $own($r) && !in_array(self::lectureKey($r), $keys, true));
    }
}
