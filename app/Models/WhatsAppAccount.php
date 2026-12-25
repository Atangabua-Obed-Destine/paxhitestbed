<?php

namespace App\Models;

use App\Services\WhatsApp\Texts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The school's own WhatsApp number at Meta, and what it is used for. One row:
 * use current().
 *
 * Off until somebody connects it and switches it on, and every kind of message
 * is off until somebody chooses it.
 */
class WhatsAppAccount extends Model
{
    protected $table = 'whatsapp_accounts';

    public const OFF = 'off';
    public const CHECK = 'check'; // a list an office looks at before it goes
    public const AUTO = 'auto';   // goes by itself

    public const DEFAULTS = [
        'ask' => false,            // ask students, applicants and staff whether they agree
        'parents' => false,        // also write to the parent about fees, where the student agreed
        'days_before' => [7, 1],   // fee reminders before the date
        'late_every' => 14,        // days between two reminders of a late fee
        'late_times' => 3,         // and no more than this many
        'deadline_days' => [3, 1], // marks deadline reminders
        'from' => '08:00',         // messages leave between these hours only
        'until' => '19:00',
        'sunday' => false,
    ];

    protected $fillable = [
        'enabled', 'phone_number_id', 'waba_id', 'access_token', 'app_secret', 'verify_token', 'display_number', 'verified_name',
        'quality', 'limit_tier', 'modes', 'settings', 'templates', 'problem_code', 'problem', 'checked_at', 'webhook_verified_at',
        'last_webhook_at', 'planned_on', 'updated_by',
    ];

    /** Never in JSON, a log or an error page. */
    protected $hidden = ['access_token', 'app_secret', 'verify_token'];

    protected $casts = [
        'enabled' => 'boolean',
        'access_token' => 'encrypted',
        'app_secret' => 'encrypted',
        'modes' => 'array',
        'settings' => 'array',
        'templates' => 'array',
        'checked_at' => 'datetime',
        'webhook_verified_at' => 'datetime',
        'last_webhook_at' => 'datetime',
        'planned_on' => 'date',
    ];

    public static function current(): self
    {
        $account = static::query()->orderBy('id')->first();
        if (!$account) {
            $account = static::create(['enabled' => false, 'verify_token' => Str::random(40), 'modes' => [], 'settings' => [], 'templates' => []]);
        }

        return $account;
    }

    /** Are people asked on their own page whether they agree? Never the reason a page does not open. */
    public static function asks(): bool
    {
        return (bool) rescue(fn () => static::query()->exists() && static::current()->setting('ask'), false, false);
    }

    /** Everything Meta needs to know who is writing. */
    public function connected(): bool
    {
        return filled($this->phone_number_id) && filled($this->waba_id) && filled($this->token());
    }

    /** May messages leave now? The training copy only pretends. */
    public function ready(): bool
    {
        return $this->enabled && !$this->problem_code && ($this->connected() || self::training());
    }

    public static function training(): bool
    {
        return (bool) config('testbed.enabled');
    }

    /** The token, or null when it was saved under another key (a database copied to another server). */
    public function token(): ?string
    {
        return $this->secret('access_token');
    }

    public function appSecret(): ?string
    {
        return $this->secret('app_secret');
    }

    private function secret(string $key): ?string
    {
        try {
            return $this->{$key} ?: null;
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            return null;
        }
    }

    public function mode(string $kind): string
    {
        $mode = $this->modes[$kind] ?? self::OFF;

        return in_array($mode, Texts::modes($kind), true) ? $mode : self::OFF;
    }

    /** Would a message of this kind really be prepared? */
    public function uses(string $kind): bool
    {
        return $this->ready() && $this->mode($kind) !== self::OFF && $this->approved($kind);
    }

    public function setting(string $key)
    {
        return ($this->settings ?? [])[$key] ?? self::DEFAULTS[$key];
    }

    public function template(string $kind): array
    {
        return ($this->templates[$kind] ?? []) + ['name' => Texts::name($kind), 'status' => null, 'category' => null, 'reason' => null];
    }

    /** Meta accepted the words of this kind, exactly as they are written now. */
    public function approved(string $kind): bool
    {
        $t = $this->template($kind);

        return self::training() || ($t['name'] === Texts::name($kind) && $t['status'] === 'APPROVED');
    }

    public function setTemplate(string $kind, array $what): void
    {
        $all = $this->templates ?? [];
        $all[$kind] = $what + $this->template($kind);
        $this->templates = $all;
    }

    /** Different people who may be written to in 24 hours, as Meta counts them. */
    public function dailyLimit(): int
    {
        if (preg_match('/UNLIMITED/i', (string) $this->limit_tier)) {
            return PHP_INT_MAX;
        }
        if (preg_match('/^TIER_(\d+)(K?)$/i', (string) $this->limit_tier, $m)) {
            return (int) $m[1] * ($m[2] ? 1000 : 1);
        }

        return 250;
    }

    /** Sending stops for everybody, until someone checks the connection again. */
    public function stop(string $code, string $why): void
    {
        $this->forceFill(['problem_code' => mb_substr($code, 0, 20), 'problem' => mb_substr($why, 0, 500)])->save();
        \Illuminate\Support\Facades\Log::warning('WhatsApp sending stopped', ['code' => $code]);
    }
}
