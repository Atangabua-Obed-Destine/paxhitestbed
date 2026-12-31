<?php

namespace App\Models\Supply;

use Illuminate\Database\Eloquent\Model;

class AskLine extends Model
{
    protected $table = 'supply_request_lines';

    protected $fillable = ['supply_request_id', 'supply_item_id', 'asked', 'approved', 'given'];

    protected $casts = ['asked' => 'float', 'approved' => 'float', 'given' => 'float'];

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function toGive(): float
    {
        return max(0, round((float) $this->approved - $this->given, 2));
    }
}
