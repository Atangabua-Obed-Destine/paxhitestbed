<?php

namespace App\Models;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** Somebody who leaves, and who owes the school nothing more, or was let go all the same. */
class Clearance extends Model
{
    protected $fillable = ['person_type', 'person_id', 'reason', 'note', 'left_open', 'allowed_because', 'given_by', 'undone_at', 'undone_by', 'undo_reason'];

    protected $casts = ['left_open' => 'array', 'undone_at' => 'datetime'];

    public static function reasonsFor(string $type): array
    {
        return $type === 'staff'
            ? ['left' => __('Leaves the school'), 'ended' => __('End of contract'), 'retired' => __('Retires'), 'other' => __('Other')]
            : ['graduated' => __('Finished the programme'), 'transfer' => __('Goes to another school'), 'left' => __('Leaves the school'), 'other' => __('Other')];
    }

    public function reasonLabel(): string
    {
        return self::reasonsFor($this->person_type)[$this->reason] ?? $this->reason;
    }

    public function number(): string
    {
        return sprintf('CL-%05d', $this->id);
    }

    public function person(): array
    {
        return [$this->person_type, (int) $this->person_id];
    }

    public function scopeStanding($q)
    {
        return $q->whereNull('undone_at');
    }

    public function scopeOf($q, array $member)
    {
        return $q->where('person_type', $member[0])->where('person_id', $member[1]);
    }

    public function giver()
    {
        return $this->belongsTo(User::class, 'given_by');
    }

    public function undoer()
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
