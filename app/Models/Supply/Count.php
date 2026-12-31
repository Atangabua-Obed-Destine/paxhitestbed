<?php

namespace App\Models\Supply;

use App\Models\Equipment\Place;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** Counting what is really on the shelves of one room. Changes nothing until somebody else approves it. */
class Count extends Model
{
    public const COUNTING = 'counting';
    public const WAITING = 'waiting';
    public const APPROVED = 'approved';
    public const REFUSED = 'refused';

    protected $table = 'supply_counts';

    protected $fillable = ['place_id', 'state', 'counted_by', 'sent_at', 'decided_by', 'decided_at', 'note', 'decision_note'];

    protected $casts = ['sent_at' => 'datetime', 'decided_at' => 'datetime'];

    public static function stateLabels(): array
    {
        return [
            self::COUNTING => __('Being counted'),
            self::WAITING => __('Waiting for approval'),
            self::APPROVED => __('Approved'),
            self::REFUSED => __('Refused'),
        ];
    }

    public function stateLabel(): string
    {
        return self::stateLabels()[$this->state] ?? $this->state;
    }

    public function stateColour(): string
    {
        return ['counting' => 'acc', 'waiting' => 'warn', 'approved' => 'good', 'refused' => 'bad'][$this->state] ?? 'muted';
    }

    public function lines()
    {
        return $this->hasMany(CountLine::class, 'supply_count_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function counter()
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
