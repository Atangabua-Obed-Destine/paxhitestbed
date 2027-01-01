<?php

namespace App\Models\Shop;

use App\Models\Equipment\Place;
use App\Support\PaymentMethod;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** The money one seller takes between opening and closing. */
class Till extends Model
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';
    public const RECEIVED = 'received';

    /** The ways of paying a shop takes, as the income records store them. */
    public const METHODS = [PaymentMethod::CASH, PaymentMethod::MTN_MOMO, PaymentMethod::ORANGE_MONEY];

    /** For counting the drawer. */
    public const NOTES = [10000, 5000, 2000, 1000, 500, 100, 50, 25, 10, 5];

    protected $table = 'shop_tills';

    protected $fillable = ['seller_id', 'open_for', 'place_id', 'state', 'opened_at', 'opening_change', 'closed_at', 'counted_cash', 'notes_counted', 'close_note', 'received_by', 'received_at', 'receive_note'];

    protected $casts = ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'received_at' => 'datetime', 'opening_change' => 'float', 'counted_cash' => 'float', 'notes_counted' => 'array'];

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'till_id');
    }

    public function returns()
    {
        return $this->hasMany(Giveback::class, 'till_id');
    }

    public function money()
    {
        return $this->hasMany(TillMoney::class, 'till_id')->orderBy('method');
    }

    public static function openOf(int $userId): ?self
    {
        return static::where('open_for', $userId)->with('place')->first();
    }

    /** Opened on an earlier day: it has to be closed before anything more is sold. */
    public function isStale(): bool
    {
        return $this->state === self::OPEN && !$this->opened_at->isToday();
    }

    /** What was sold less what was paid back, by one way of paying. */
    public function taken(int $method): float
    {
        return round((float) $this->sales()->where('method', $method)->sum('total') - (float) $this->returns()->where('method', $method)->sum('amount'), 2);
    }

    /** Counted in the drawer against what should be there. Negative is short. Null before it is counted. */
    public function difference(): ?float
    {
        if ($this->counted_cash === null) {
            return null;
        }

        return round($this->counted_cash - $this->opening_change - (float) ($this->money->firstWhere('method', PaymentMethod::CASH)->expected ?? 0), 2);
    }

    /** Received against what was sold, all ways together. Null until it is received. */
    public function missing(): ?float
    {
        return $this->state === self::RECEIVED ? round($this->money->sum('received') - $this->money->sum('expected'), 2) : null;
    }

    public function stateLabel(): string
    {
        return [self::OPEN => __('Open'), self::CLOSED => __('Waiting to be received'), self::RECEIVED => __('Money received')][$this->state] ?? $this->state;
    }

    public function stateColour(): string
    {
        return [self::OPEN => 'acc', self::CLOSED => 'warn', self::RECEIVED => 'good'][$this->state] ?? 'muted';
    }
}
