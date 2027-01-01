<?php

namespace App\Models\Shop;

use App\Models\Student;
use App\Support\PaymentMethod;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** One receipt. Never changed: what comes back is a line in shop_returns. */
class Sale extends Model
{
    protected $table = 'shop_sales';

    protected $fillable = ['number', 'once', 'till_id', 'buyer_type', 'buyer_id', 'buyer_name', 'total', 'method', 'reference', 'given', 'sold_by'];

    protected $casts = ['total' => 'float', 'given' => 'float', 'method' => 'integer'];

    public function lines()
    {
        return $this->hasMany(SaleLine::class, 'sale_id')->orderBy('id');
    }

    public function returns()
    {
        return $this->hasMany(Giveback::class, 'sale_id')->orderBy('id');
    }

    public function till()
    {
        return $this->belongsTo(Till::class, 'till_id');
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'buyer_id');
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    /** The name as it was that day. */
    public function buyer(): string
    {
        return $this->buyer_name ?: __('Not written');
    }

    public function methodLabel(): string
    {
        return PaymentMethod::label($this->method);
    }

    public function change(): float
    {
        return $this->given ? round($this->given - $this->total, 2) : 0.0;
    }
}
