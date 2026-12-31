<?php

namespace App\Models\Supply;

use Illuminate\Database\Eloquent\Model;

class CountLine extends Model
{
    protected $table = 'supply_count_lines';

    protected $fillable = ['supply_count_id', 'supply_item_id', 'lot', 'expected', 'counted', 'reason'];

    protected $casts = ['expected' => 'float', 'counted' => 'float'];

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function difference(): float
    {
        return round((float) $this->counted - (float) $this->expected, 2);
    }
}
