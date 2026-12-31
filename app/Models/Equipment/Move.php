<?php

namespace App\Models\Equipment;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** One change of room or of the person who answers for an item. Never edited. */
class Move extends Model
{
    protected $table = 'equipment_moves';

    protected $fillable = [
        'equipment_item_id', 'from_place_id', 'to_place_id', 'from_keeper_id', 'to_keeper_id', 'reason', 'moved_by',
    ];

    public function item()
    {
        return $this->belongsTo(Item::class, 'equipment_item_id')->withTrashed();
    }

    public function fromPlace()
    {
        return $this->belongsTo(Place::class, 'from_place_id');
    }

    public function toPlace()
    {
        return $this->belongsTo(Place::class, 'to_place_id');
    }

    public function fromKeeper()
    {
        return $this->belongsTo(User::class, 'from_keeper_id');
    }

    public function toKeeper()
    {
        return $this->belongsTo(User::class, 'to_keeper_id');
    }

    public function mover()
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
