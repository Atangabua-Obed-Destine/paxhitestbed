<?php

namespace App\Models\Shop;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** Something sold that came back: for its money, or for another size. */
class Giveback extends Model
{
    protected $table = 'shop_returns';

    protected $fillable = ['once', 'sale_id', 'sale_line_id', 'till_id', 'quantity', 'amount', 'method', 'new_line_id', 'restocked', 'reason', 'done_by'];

    protected $casts = ['quantity' => 'integer', 'amount' => 'float', 'method' => 'integer', 'restocked' => 'boolean'];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function line()
    {
        return $this->belongsTo(SaleLine::class, 'sale_line_id');
    }

    public function newLine()
    {
        return $this->belongsTo(SaleLine::class, 'new_line_id');
    }

    public function doer()
    {
        return $this->belongsTo(User::class, 'done_by');
    }
}
