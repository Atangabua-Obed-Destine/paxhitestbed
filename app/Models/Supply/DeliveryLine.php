<?php

namespace App\Models\Supply;

use Illuminate\Database\Eloquent\Model;

class DeliveryLine extends Model
{
    protected $table = 'supply_delivery_lines';

    protected $fillable = ['supply_delivery_id', 'supply_item_id', 'lot', 'quantity', 'unit_cost'];

    protected $casts = ['quantity' => 'float', 'unit_cost' => 'float'];

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function cost(): float
    {
        return round($this->quantity * (float) $this->unit_cost, 2);
    }
}
