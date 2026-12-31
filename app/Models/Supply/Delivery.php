<?php

namespace App\Models\Supply;

use App\Models\Equipment\Place;
use App\Models\ItemSupplier;
use App\Models\SupplierBill;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** What a supplier brought. The money is the supplier's bill, prepared from here and approved there. */
class Delivery extends Model
{
    protected $table = 'supply_deliveries';

    protected $fillable = ['once', 'supplier_id', 'place_id', 'received_on', 'reference', 'notes', 'supplier_bill_id', 'received_by', 'undone_at', 'undone_by'];

    protected $casts = ['received_on' => 'date', 'undone_at' => 'datetime'];

    public function lines()
    {
        return $this->hasMany(DeliveryLine::class, 'supply_delivery_id');
    }

    public function supplier()
    {
        return $this->belongsTo(ItemSupplier::class, 'supplier_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function bill()
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }

    /** Its bill, unless that one was deleted or voided: then a new one may be made. */
    public function liveBill(): ?SupplierBill
    {
        return $this->bill && $this->bill->status !== SupplierBill::VOID ? $this->bill : null;
    }

    public function total(): float
    {
        return round($this->lines->sum(fn ($l) => $l->cost()), 2);
    }
}
