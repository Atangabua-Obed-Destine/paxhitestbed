<?php

namespace App\Models\Concerns;

use App\Models\Setting;
use Carbon\Carbon;

/**
 * A moment (closes_at) after which something can no longer be done, said the
 * same way on every screen: how urgent, what colour, how long is left.
 */
trait IsDeadline
{
    public function isPast(): bool
    {
        return $this->closes_at->isPast();
    }

    /**
     * How loudly to flag it: open, soon (inside a week), imminent (inside two
     * days), or closed. One word that every screen colours the same way.
     */
    public function urgency(): string
    {
        if ($this->isPast()) {
            return 'closed';
        }

        $hoursLeft = now()->diffInHours($this->closes_at, false);

        if ($hoursLeft <= static::IMMINENT_HOURS) {
            return 'imminent';
        }

        if ($hoursLeft <= static::SOON_DAYS * 24) {
            return 'soon';
        }

        return 'open';
    }

    /** Bootstrap colour for the urgency, so the chips and banners agree. */
    public function colour(): string
    {
        return match ($this->urgency()) {
            'closed' => 'dark',
            'imminent' => 'danger',
            'soon' => 'warning',
            default => 'success',
        };
    }

    /** "20/11/2026 23:59", in the school's own date format. */
    public function closesAtLabel(): string
    {
        $format = optional(Setting::first())->date_format ?: 'd/m/Y';

        return $this->closes_at->format($format . ' H:i');
    }

    /** "Friday 20 November 2026 at 23:59": the long form, for the person it concerns. */
    public function closesAtLong(): string
    {
        return $this->closes_at->translatedFormat('l j F Y') . ' ' . __('at') . ' ' . $this->closes_at->format('H:i');
    }

    /**
     * "14 days left", "6 hours left", "closed 3 days ago": the countdown in
     * words, counting down to the hour once a day is all that remains.
     */
    public function countdown(): string
    {
        $now = now();

        if ($this->isPast()) {
            return __('closed :ago', ['ago' => $this->closes_at->diffForHumans($now, ['syntax' => Carbon::DIFF_RELATIVE_TO_NOW])]);
        }

        $hours = $now->diffInHours($this->closes_at);

        if ($hours < 1) {
            return __('less than an hour left');
        }

        if ($hours < 24) {
            return trans_choice('{1} :count hour left|[2,*] :count hours left', $hours, ['count' => $hours]);
        }

        $days = (int) ceil($hours / 24);

        return trans_choice('{1} :count day left|[2,*] :count days left', $days, ['count' => $days]);
    }
}
