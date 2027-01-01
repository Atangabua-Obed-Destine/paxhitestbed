<?php

namespace App\Models\Shop;

use App\Models\IncomeCategory;
use Illuminate\Database\Eloquent\Model;

/** The one row of shop settings, made by the migration. It also hands out the receipt numbers. */
class Setting extends Model
{
    protected $table = 'shop_settings';

    protected $fillable = ['income_category_id', 'return_days', 'receipt_note', 'last_number', 'updated_by'];

    public static function current(): self
    {
        return static::query()->orderBy('id')->firstOrFail();
    }

    public function category()
    {
        return $this->belongsTo(IncomeCategory::class, 'income_category_id');
    }
}
