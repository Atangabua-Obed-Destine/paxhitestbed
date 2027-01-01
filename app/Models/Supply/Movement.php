<?php

namespace App\Models\Supply;

use App\Models\Department;
use App\Models\Equipment\Place;
use App\Models\Student;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** One line of the store's book. Never changed: a mistake is put right by another line. */
class Movement extends Model
{
    protected $table = 'supply_movements';

    protected $fillable = ['supply_item_id', 'place_id', 'lot', 'kind', 'change', 'remaining', 'slip', 'to_type', 'to_id', 'collected_by', 'source_id', 'reason', 'done_by'];

    protected $casts = ['change' => 'float', 'remaining' => 'float'];

    public static function kindLabels(): array
    {
        return [
            'opening' => __('First stock'),
            'delivery' => __('Received'),
            'delivery_undone' => __('Delivery cancelled'),
            'issue' => __('Given out'),
            'issue_back' => __('Brought back'),
            'move_out' => __('Moved to another room'),
            'move_in' => __('Came from another room'),
            'count' => __('Corrected after a count'),
            'written_off' => __('Thrown away'),
            'sale' => __('Sold'),
            'sale_back' => __('Sold item brought back'),
            'to_sell' => __('Given out to sell at an event'),
            'to_sell_back' => __('Not sold at the event, brought back'),
        ];
    }

    public function kindLabel(): string
    {
        return self::kindLabels()[$this->kind] ?? $this->kind;
    }

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function doer()
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function toDepartment()
    {
        return $this->belongsTo(Department::class, 'to_id');
    }

    public function toStaff()
    {
        return $this->belongsTo(User::class, 'to_id');
    }

    public function toStudent()
    {
        return $this->belongsTo(Student::class, 'to_id');
    }

    /** For with(): whoever it was given to, of whichever sort. */
    public const RECEIVERS = ['toDepartment', 'toStaff', 'toStudent'];

    public function toName(): ?string
    {
        $who = ['department' => 'toDepartment', 'staff' => 'toStaff', 'student' => 'toStudent'][$this->to_type] ?? null;
        $who = $who ? $this->{$who} : null;

        return $who ? ($this->to_type === 'department' ? $who->title : trim($who->first_name . ' ' . $who->last_name)) : null;
    }

    /** Of an issue: how much has not been brought back. */
    public function stillOut(): float
    {
        return $this->kind === 'issue'
            ? round(-$this->change - (float) self::where('kind', 'issue_back')->where('source_id', $this->id)->sum('change'), 2) : 0.0;
    }
}
