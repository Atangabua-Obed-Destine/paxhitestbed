<?php

namespace App\Models\Equipment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One physical piece of school property, known by the code on its sticker.
 * Only the ones marked `lendable` can be signed out at a desk.
 *
 * Whether it is out is not stored here: it is out when it has an open loan.
 * `state` only says whether it can be lent at all.
 */
class Item extends Model
{
    use SoftDeletes;

    public const ACTIVE = 'active';
    public const MAINTENANCE = 'maintenance';
    public const LOST = 'lost';
    public const RETIRED = 'retired';

    public const STATES = [self::ACTIVE, self::MAINTENANCE, self::LOST, self::RETIRED];

    protected $table = 'equipment_items';

    protected $fillable = [
        'code', 'name', 'category', 'accessories', 'students_may_borrow', 'desk_id',
        'fixed_asset_id', 'notes', 'state', 'created_by', 'updated_by',
        'place_id', 'keeper_id', 'lendable', 'brand', 'serial_number', 'condition',
        'bought_on', 'cost', 'supplier', 'warranty_until',
    ];

    protected $casts = [
        'accessories' => 'array',
        'students_may_borrow' => 'boolean',
        'lendable' => 'boolean',
        'bought_on' => 'date',
        'warranty_until' => 'date',
        'cost' => 'decimal:2',
    ];

    /** A new item can be lent unless somebody says otherwise. */
    protected $attributes = ['lendable' => true];

    public static function stateLabels(): array
    {
        return [
            self::ACTIVE => __('In use'),
            self::MAINTENANCE => __('Being repaired'),
            self::LOST => __('Lost'),
            self::RETIRED => __('Out of service'),
        ];
    }

    public const CONDITIONS = ['good', 'worn', 'poor'];

    public static function conditionLabels(): array
    {
        return ['good' => __('Good'), 'worn' => __('Worn but works'), 'poor' => __('Poor')];
    }

    /** Sticker codes: upper case, and only what a Code 39 barcode can carry. */
    public static function normaliseCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    public function desk()
    {
        return $this->belongsTo(Desk::class, 'desk_id');
    }

    public function fixedAsset()
    {
        return $this->belongsTo(\App\Models\FixedAsset::class, 'fixed_asset_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    /** The member of staff who answers for it; without one, the room's keeper does. */
    public function keeper()
    {
        return $this->belongsTo(\App\User::class, 'keeper_id');
    }

    public function answersFor(): ?\App\User
    {
        return $this->keeper ?: optional($this->place)->keeper;
    }

    public function moves()
    {
        return $this->hasMany(Move::class, 'equipment_item_id');
    }

    public function repairs()
    {
        return $this->hasMany(Repair::class, 'equipment_item_id');
    }

    public function openRepair()
    {
        return $this->hasOne(Repair::class, 'equipment_item_id')->whereNull('finished_on');
    }

    /** What the school still has: not lost and not out of service. */
    public function scopeHeld($q)
    {
        return $q->whereIn('state', [self::ACTIVE, self::MAINTENANCE]);
    }

    public function loans()
    {
        return $this->hasMany(Loan::class, 'equipment_item_id');
    }

    public function openLoan()
    {
        return $this->hasOne(Loan::class, 'equipment_item_id')->where('status', Loan::OUT);
    }

    public function accessoryList(): array
    {
        return array_values(array_filter(array_map('trim', (array) ($this->accessories ?? [])), fn ($a) => $a !== ''));
    }

    public function stateLabel(): string
    {
        return self::stateLabels()[$this->state] ?? $this->state;
    }
}
