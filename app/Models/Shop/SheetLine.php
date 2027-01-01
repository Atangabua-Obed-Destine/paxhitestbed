<?php

namespace App\Models\Shop;

use App\Models\Supply\Supply;
use Illuminate\Database\Eloquent\Model;

/** One item on a sheet, at the price of the day it was given out. */
class SheetLine extends Model
{
    protected $table = 'shop_sheet_lines';

    protected $fillable = ['sheet_id', 'supply_item_id', 'name', 'price', 'given', 'back', 'damaged', 'free'];

    protected $casts = ['price' => 'float', 'given' => 'integer', 'back' => 'integer', 'damaged' => 'integer', 'free' => 'integer'];

    public function sheet()
    {
        return $this->belongsTo(Sheet::class, 'sheet_id');
    }

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    /** With the person, or sold once the sheet is counted. */
    public function rest(): int
    {
        return $this->given - $this->back - $this->damaged - $this->free;
    }

    public function value(): float
    {
        return round($this->rest() * $this->price, 2);
    }
}
