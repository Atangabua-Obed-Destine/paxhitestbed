<?php

namespace App\Models\Shop;

use App\Models\Supply\Supply;
use Illuminate\Database\Eloquent\Model;

/** Something the school sells. Each size is a supply of its own, so the store's book counts it. */
class Product extends Model
{
    protected $table = 'shop_products';

    protected $fillable = ['name', 'status', 'created_by'];

    protected $casts = ['status' => 'boolean'];

    public function sizes()
    {
        return $this->hasMany(Supply::class, 'shop_product_id')->orderBy('size_order')->orderBy('id');
    }
}
