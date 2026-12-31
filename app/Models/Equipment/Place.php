<?php

namespace App\Models\Equipment;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** A lab, classroom, office or store where property is kept. */
class Place extends Model
{
    public const KINDS = ['lab', 'classroom', 'office', 'library', 'store', 'hostel', 'other'];

    protected $table = 'equipment_places';

    protected $fillable = ['name', 'kind', 'class_room_id', 'keeper_id', 'notes', 'status'];

    protected $casts = ['status' => 'boolean'];

    public static function kindLabels(): array
    {
        return [
            'lab' => __('Lab'),
            'classroom' => __('Classroom'),
            'office' => __('Office'),
            'library' => __('Library'),
            'store' => __('Store room'),
            'hostel' => __('Hostel'),
            'other' => __('Other place'),
        ];
    }

    public function kindLabel(): string
    {
        return self::kindLabels()[$this->kind] ?? $this->kind;
    }

    public function keeper()
    {
        return $this->belongsTo(User::class, 'keeper_id');
    }

    public function items()
    {
        return $this->hasMany(Item::class, 'place_id');
    }

    /** What is used up and kept here, by quantity. */
    public function supplies()
    {
        return $this->hasMany(\App\Models\Supply\Stock::class, 'place_id');
    }
}
