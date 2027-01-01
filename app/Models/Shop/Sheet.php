<?php

namespace App\Models\Shop;

use App\Models\Equipment\Place;
use App\Services\Mailbox\Members;
use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** What one person took out to sell, and what they still have to account for. */
class Sheet extends Model
{
    /** Still selling. */
    public const OUT = 'out';
    /** Counted, and money is missing. */
    public const OWES = 'owes';
    public const DONE = 'done';

    protected $table = 'shop_sheets';

    protected $fillable = ['once', 'event_id', 'place_id', 'holder_type', 'holder_id', 'holder_name', 'holder_phone', 'due_on', 'note', 'state', 'owed', 'given_by',
        'counted_at', 'counted_by', 'waived', 'waive_reason', 'waived_by', 'waived_at'];

    protected $casts = ['due_on' => 'date', 'counted_at' => 'datetime', 'waived_at' => 'datetime', 'waived' => 'float', 'owed' => 'float'];

    public function event()
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function place()
    {
        return $this->belongsTo(Place::class, 'place_id');
    }

    public function lines()
    {
        return $this->hasMany(SheetLine::class, 'sheet_id')->orderBy('id');
    }

    public function backs()
    {
        return $this->hasMany(SheetBack::class, 'sheet_id')->orderBy('id');
    }

    /** The receipts for money handed in. */
    public function payments()
    {
        return $this->hasMany(SaleLine::class, 'sheet_id')->orderBy('id');
    }

    public function giver()
    {
        return $this->belongsTo(User::class, 'given_by');
    }

    public function waiver()
    {
        return $this->belongsTo(User::class, 'waived_by');
    }

    /** Not finished: with the person, or money missing. */
    public function scopeOpen($q)
    {
        return $q->where('state', '<>', self::DONE);
    }

    public function scopeLate($q)
    {
        return $q->open()->where('due_on', '<', today()->toDateString());
    }

    public function scopeOf($q, array $member)
    {
        return $q->where('holder_type', $member[0])->where('holder_id', $member[1]);
    }

    public function number(): string
    {
        return sprintf('GS-%05d', $this->id);
    }

    /** The name as it was that day. */
    public function holder(): string
    {
        return $this->holder_name ?: ($this->holder_id ? app(Members::class)->name([$this->holder_type, (int) $this->holder_id]) : __('Not written'));
    }

    public function isHolder(User $u): bool
    {
        return $this->holder_type === Members::STAFF && (int) $this->holder_id === (int) $u->id;
    }

    public function given(): float
    {
        return round($this->lines->sum(fn ($l) => $l->given * $l->price), 2);
    }

    /** The price of everything that did not come back. */
    public function expected(): float
    {
        return round($this->lines->sum(fn ($l) => $l->value()), 2);
    }

    /** @param bool $now while changing something: what is true now, not when the transaction began reading */
    public function paid(bool $now = false): float
    {
        return round((float) $this->payments()->reorder()->when($now, fn ($q) => $q->lockForUpdate())->sum(DB::raw('(quantity - returned) * price')), 2);
    }

    public function isLate(): bool
    {
        return $this->state !== self::DONE && $this->due_on->lt(today());
    }

    /** Work out what is left and where the sheet stands. Called after every change, with the sheet locked. */
    public function settle(?int $by = null): void
    {
        // Locked reads: somebody else may have paid or counted while this one waited for the sheet.
        $this->setRelation('lines', $this->lines()->lockForUpdate()->get());
        $owed = round($this->expected() - $this->paid(true) - $this->waived, 2);
        // Nothing left to account for: it is finished without anybody having to say so.
        if ($owed <= 0 && !$this->counted_at) {
            $this->counted_at = now();
            $this->counted_by = $by;
        }
        $this->owed = $owed;
        $this->state = $owed <= 0 ? self::DONE : ($this->counted_at ? self::OWES : self::OUT);
        $this->save();
    }

    public function stateLabel(): string
    {
        return [self::OUT => __('Selling'), self::OWES => __('Money missing'), self::DONE => __('Finished')][$this->state] ?? $this->state;
    }

    public function stateColour(): string
    {
        return [self::OUT => 'acc', self::OWES => 'bad', self::DONE => 'good'][$this->state] ?? 'muted';
    }
}
