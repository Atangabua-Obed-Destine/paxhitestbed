<?php

namespace App\Models\Equipment;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** Checking one room against its list. Changes nothing until somebody else approves it. */
class Check extends Model
{
    public const COUNTING = 'counting';
    public const WAITING = 'waiting';
    public const APPROVED = 'approved';
    public const REFUSED = 'refused';

    protected $table = 'equipment_checks';

    protected $fillable = ['place_id', 'state', 'note', 'counted_by', 'sent_at', 'decided_by', 'decided_at', 'decision_note'];

    protected $casts = ['sent_at' => 'datetime', 'decided_at' => 'datetime'];

    public static function stateLabels(): array
    {
        return [
            self::COUNTING => __('Being checked'),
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
        return $this->hasMany(CheckLine::class, 'equipment_check_id');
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
