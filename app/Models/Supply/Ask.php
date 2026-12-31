<?php

namespace App\Models\Supply;

use App\Models\Department;
use App\User;
use Illuminate\Database\Eloquent\Model;

/** A request for supplies: somebody asks, somebody else says yes, the store gives. */
class Ask extends Model
{
    public const WAITING = 'waiting';
    public const APPROVED = 'approved';
    public const REFUSED = 'refused';
    public const GIVEN = 'given';
    public const CLOSED = 'closed';
    public const CANCELLED = 'cancelled';

    protected $table = 'supply_requests';

    protected $fillable = ['once', 'asked_by', 'department_id', 'purpose', 'needed_on', 'state', 'decided_by', 'decided_at', 'decision_note'];

    protected $casts = ['needed_on' => 'date', 'decided_at' => 'datetime'];

    public static function stateLabels(): array
    {
        return [
            self::WAITING => __('Waiting for an answer'),
            self::APPROVED => __('Approved, to collect'),
            self::REFUSED => __('Refused'),
            self::GIVEN => __('Given'),
            self::CLOSED => __('Closed, partly given'),
            self::CANCELLED => __('Cancelled'),
        ];
    }

    public function stateLabel(): string
    {
        return self::stateLabels()[$this->state] ?? $this->state;
    }

    public function stateColour(): string
    {
        return ['waiting' => 'warn', 'approved' => 'acc', 'refused' => 'bad', 'given' => 'good'][$this->state] ?? 'muted';
    }

    public function lines()
    {
        return $this->hasMany(AskLine::class, 'supply_request_id');
    }

    public function asker()
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
