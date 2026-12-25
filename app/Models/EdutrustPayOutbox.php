<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * One queued or delivered push to EdutrustPay.
 */
class EdutrustPayOutbox extends Model
{
    protected $table = 'edutrustpay_outbox';

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    /**
     * Which version of the figures this code sends. A report of an older one is
     * compared whole, once, instead of by its fingerprint.
     *
     * 2: what is owed is counted once and by bill, and as at month end.
     */
    public const EDITION = 2;

    protected $fillable = [
        'kind', 'period', 'sequence', 'edition', 'payload', 'payload_hash',
        'status', 'attempts', 'next_attempt_at', 'delivered_at',
        'last_status_code', 'last_response',
    ];

    protected $casts = [
        'next_attempt_at' => 'datetime',
        'delivered_at' => 'datetime',
        'attempts' => 'integer',
        'sequence' => 'integer',
        'edition' => 'integer',
    ];

    /**
     * Items due for a delivery attempt now.
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id');
    }

    /** Built before EDITION. Never so where the column is not there yet. */
    public function isOfOlderEdition(): bool
    {
        return self::keepsEdition() && (int) $this->edition < self::EDITION;
    }

    /** A system updated without its migration must go on sending. */
    public static function keepsEdition(): bool
    {
        static $keeps = null;

        return $keeps ??= Schema::hasColumn('edutrustpay_outbox', 'edition');
    }

    /** Waiting because the school is switched off on the console. */
    public function isHeldBack(): bool
    {
        return $this->status === self::PENDING && (json_decode((string) $this->last_response, true)['error'] ?? null) === 'institution_inactive';
    }

    /**
     * Not when a web page answered: an older version of this code took the
     * sign-in page of a hotspot for the console.
     */
    public function isDelivered(): bool
    {
        return $this->status === self::DELIVERED && ! str_starts_with(ltrim((string) $this->last_response), '<');
    }
}
