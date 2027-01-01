<?php

namespace App\Models\Shop;

use App\Models\Equipment\Loan;
use App\Models\Supply\Supply;
use Illuminate\Database\Eloquent\Model;

/** One thing on a receipt: an item at the price of that day, or a lost or damaged item being paid for. */
class SaleLine extends Model
{
    protected $table = 'shop_sale_lines';

    protected $fillable = ['sale_id', 'supply_item_id', 'loan_id', 'sheet_id', 'name', 'quantity', 'price', 'returned'];

    protected $casts = ['quantity' => 'integer', 'price' => 'float', 'returned' => 'integer'];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function sheet()
    {
        return $this->belongsTo(Sheet::class, 'sheet_id');
    }

    /** Still with the buyer. */
    public function kept(): int
    {
        return $this->quantity - $this->returned;
    }
}
