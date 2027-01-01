<?php

namespace App\Models\Shop;

use App\Models\Income;
use Illuminate\Database\Eloquent\Model;

/** One way of paying in a closed till: what was sold, what was received, and the income it became. */
class TillMoney extends Model
{
    protected $table = 'shop_till_money';

    protected $fillable = ['till_id', 'method', 'expected', 'received', 'income_id', 'payment_account_id'];

    protected $casts = ['method' => 'integer', 'expected' => 'float', 'received' => 'float'];

    public function income()
    {
        return $this->belongsTo(Income::class, 'income_id');
    }

    public function till()
    {
        return $this->belongsTo(Till::class, 'till_id');
    }
}
