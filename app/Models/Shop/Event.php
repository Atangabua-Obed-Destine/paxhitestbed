<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;

/** A ceremony or outing where people sell for the school. */
class Event extends Model
{
    protected $table = 'shop_events';

    protected $fillable = ['name', 'held_on', 'created_by'];

    protected $casts = ['held_on' => 'date'];

    public function sheets()
    {
        return $this->hasMany(Sheet::class, 'event_id')->orderBy('id');
    }
}
