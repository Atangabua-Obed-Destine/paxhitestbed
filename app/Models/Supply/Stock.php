<?php

namespace App\Models\Supply;

use App\Models\Equipment\Place;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/** How much of one supply is in one room, for one expiry date. Changed only by SupplyStore. */
class Stock extends Model
{
    /** The lot of things that carry no expiry date. */
    public const NONE = 'none';

    protected $table = 'supply_stocks';

    protected $fillable = ['supply_item_id', 'place_id', 'lot', 'quantity'];

    protected $casts = ['quantity' => 'float'];

    public function supply()
    {
        return $this->belongsTo(Supply::class, 'supply_item_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function scopeThere($q)
    {
        return $q->where('quantity', '>', 0);
    }

    /** Not past its date. Something expiring today may still be used today. */
    public function scopeUsable($q)
    {
        return $q->where('quantity', '>', 0)->where(fn ($w) => $w->where('lot', self::NONE)->orWhere('lot', '>=', today()->toDateString()));
    }

    public function scopeExpired($q)
    {
        return $q->where('quantity', '>', 0)->where('lot', '<>', self::NONE)->where('lot', '<', today()->toDateString());
    }

    public function scopeExpiring($q, int $days = 60)
    {
        return $q->where('quantity', '>', 0)->where('lot', '<>', self::NONE)->whereBetween('lot', [today()->toDateString(), today()->addDays($days)->toDateString()]);
    }

    /** "none" or "2027-03-31", as people read it. */
    public static function lotDate(?string $lot): string
    {
        return $lot && $lot !== self::NONE ? Carbon::parse($lot)->format('d/m/Y') : '';
    }
}
