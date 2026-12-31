<?php

namespace App\Models\Equipment;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** An item away for repair, from the day it goes until it is back or given up on. */
class Repair extends Model
{
    public const FIXED = 'fixed';
    public const BEYOND_REPAIR = 'beyond_repair';

    protected $table = 'equipment_repairs';

    protected $fillable = [
        'equipment_item_id', 'problem', 'sent_to', 'sent_on', 'expected_on', 'opened_by',
        'finished_on', 'outcome', 'cost', 'result_note', 'closed_by',
    ];

    protected $casts = ['sent_on' => 'date', 'expected_on' => 'date', 'finished_on' => 'date', 'cost' => 'decimal:2'];

    public function item()
    {
        return $this->belongsTo(Item::class, 'equipment_item_id')->withTrashed();
    }

    public function opener()
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function scopeOpen($q)
    {
        return $q->whereNull('finished_on');
    }

    public function isLate(): bool
    {
        return !$this->finished_on && $this->expected_on && $this->expected_on->lt(today());
    }
}
