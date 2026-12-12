<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Hours (or scripts, or other units) a payroll pays for, from the staff
 * member's signed claim form: one course and activity per line, with the
 * rate that was used and where it came from.
 */
class PayrollHourLine extends Model
{
    protected $fillable = [
        'payroll_id', 'subject_id', 'program_id', 'activity', 'quantity', 'rate', 'amount',
        'rate_source', 'hourly_rate_id', 'card_rate', 'note', 'sort',
    ];

    protected $casts = [
        'quantity' => 'float',
        'rate' => 'float',
        'amount' => 'float',
        'card_rate' => 'float',
    ];

    /** Where a line's rate came from. */
    public const SOURCES = [
        'card' => 'Rate card',
        'staff' => 'Staff record',
        'typed' => 'Typed on the payroll',
    ];

    public function payroll()
    {
        return $this->belongsTo(Payroll::class, 'payroll_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class, 'subject_id');
    }

    public function program()
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function unit(): string
    {
        return HourlyRate::unitOf($this->activity);
    }

    /** "Lecture · SWE112 Programming (HND - SWE)" */
    public function label(): string
    {
        $parts = [HourlyRate::activityLabel($this->activity)];
        if ($this->subject) {
            $parts[] = trim(($this->subject->code ? $this->subject->code . ' ' : '') . $this->subject->title);
        }
        $label = implode(' · ', $parts);
        if ($this->program) {
            $label .= ' (' . ($this->program->shortcode ?: $this->program->title) . ')';
        }

        return $label;
    }

    /** "12 h × 2,500" */
    public function quantityLabel(int $decimals = 0): string
    {
        $q = rtrim(rtrim(number_format($this->quantity, 2), '0'), '.');
        $unit = $this->unit() === 'hour' ? 'h' : __(HourlyRate::UNITS[$this->unit()]['many']);

        return $q . ' ' . $unit . ' × ' . number_format($this->rate, $decimals);
    }
}
