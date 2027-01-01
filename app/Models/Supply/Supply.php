<?php

namespace App\Models\Supply;

use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Model;

/** One thing that is used up: A4 paper, chalk, gloves, a reagent. */
class Supply extends Model
{
    protected $table = 'supply_items';

    protected $fillable = ['name', 'kind', 'unit', 'least', 'expires', 'expense_category_id', 'last_cost', 'notes', 'status', 'created_by', 'shop_product_id', 'size', 'size_order', 'sale_price', 'for_sale'];

    protected $casts = ['least' => 'float', 'last_cost' => 'float', 'expires' => 'boolean', 'status' => 'boolean', 'sale_price' => 'float', 'for_sale' => 'boolean'];

    public function stocks()
    {
        return $this->hasMany(Stock::class, 'supply_item_id');
    }

    public function movements()
    {
        return $this->hasMany(Movement::class, 'supply_item_id');
    }

    /** When the school shop sells it. */
    public function product()
    {
        return $this->belongsTo(\App\Models\Shop\Product::class, 'shop_product_id');
    }

    public function expenseCategory()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** Adds `usable`: what can still be given out, all rooms together. */
    public function scopeWithUsable($q)
    {
        return $q->withSum(['stocks as usable' => fn ($s) => $s->usable()], 'quantity');
    }

    /** Active ones at or under their lowest level. */
    public function scopeLow($q)
    {
        return $q->where('supply_items.status', true)->whereNotNull('least')->where('least', '>', 0)
            ->whereRaw('(select coalesce(sum(s.quantity), 0) from supply_stocks s where s.supply_item_id = supply_items.id and (s.lot = ? or s.lot >= ?)) <= supply_items.least', [Stock::NONE, today()->toDateString()]);
    }

    public function isLow(): bool
    {
        return $this->status && $this->least > 0 && (float) $this->usable <= $this->least;
    }

    /** "12 boxes", "2.5 litres": the number without useless zeros, and the unit. */
    public function amount($n): string
    {
        return self::number($n) . ' ' . $this->unit;
    }

    public static function number($n): string
    {
        $n = round((float) $n, 2);

        return number_format($n, $n == (int) $n ? 0 : (round($n, 1) == $n ? 1 : 2));
    }
}
