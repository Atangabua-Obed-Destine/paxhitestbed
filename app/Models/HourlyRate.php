<?php

namespace App\Models;

use App\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One rate on the school's hourly rate card.
 *
 * Every condition is optional: a rate with none applies to anybody, a rate
 * naming a programme applies only to hours taught in it, and so on. When
 * several rates fit a line of hours, HourlyRateResolver picks one; see there
 * for the order.
 */
class HourlyRate extends Model
{
    protected $fillable = [
        'user_id', 'degree_type_id', 'program_id', 'study_year', 'activity',
        'rate', 'effective_from', 'note', 'status', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'rate' => 'float',
        'effective_from' => 'date',
        'status' => 'boolean',
        'study_year' => 'integer',
    ];

    /**
     * What staff can be paid for by the hour. The unit says what the quantity
     * on a line counts: only hours are added up as hours worked.
     */
    public const ACTIVITIES = [
        'lecture' => ['label' => 'Lecture', 'unit' => 'hour'],
        'practical' => ['label' => 'Practical / lab', 'unit' => 'hour'],
        'tutorial' => ['label' => 'Tutorial', 'unit' => 'hour'],
        'clinical' => ['label' => 'Clinical / field supervision', 'unit' => 'hour'],
        'invigilation' => ['label' => 'Invigilation', 'unit' => 'hour'],
        'project' => ['label' => 'Project / thesis supervision', 'unit' => 'hour'],
        'marking' => ['label' => 'Marking scripts', 'unit' => 'script'],
        'other' => ['label' => 'Other duty', 'unit' => 'unit'],
    ];

    public const UNITS = [
        'hour' => ['one' => 'hour', 'many' => 'hours', 'column' => 'Hours'],
        'script' => ['one' => 'script', 'many' => 'scripts', 'column' => 'Scripts'],
        'unit' => ['one' => 'unit', 'many' => 'units', 'column' => 'Quantity'],
    ];

    public static function activityLabel(?string $activity): string
    {
        return __(self::ACTIVITIES[$activity]['label'] ?? ucfirst((string) $activity));
    }

    public static function unitOf(?string $activity): string
    {
        return self::ACTIVITIES[$activity]['unit'] ?? 'unit';
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function degreeType()
    {
        return $this->belongsTo(DegreeType::class, 'degree_type_id');
    }

    /** The conditions in words, e.g. "HND · Year 2 · Lecture". */
    public function conditionsLabel(): string
    {
        $parts = [];
        if ($this->user_id) {
            $parts[] = trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? '')) ?: __('Staff #:id', ['id' => $this->user_id]);
        }
        if ($this->program_id) {
            $parts[] = $this->program->shortcode ?? $this->program->title ?? __('Programme #:id', ['id' => $this->program_id]);
        } elseif ($this->degree_type_id) {
            $parts[] = $this->degreeType->shortcode ?? $this->degreeType->title ?? __('Level #:id', ['id' => $this->degree_type_id]);
        }
        if ($this->study_year) {
            $parts[] = __('Year :y', ['y' => $this->study_year]);
        }
        if ($this->activity) {
            $parts[] = self::activityLabel($this->activity);
        }

        return $parts ? implode(' · ', $parts) : __('Everyone, every course');
    }
}
