<?php

namespace App\Services\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shows whether anybody touched the audit trail behind the system's back.
 *
 * Every night the lines of the day before are summed into one seal, made with
 * the school's own key and with the seal of the day before in it. A line that
 * is later changed, removed or slipped in no longer agrees with its day.
 */
class Seal
{
    /** Seals every finished day that has none yet. Returns how many. */
    public function sealUpToYesterday(): int
    {
        $first = DB::table('audit_logs')->min('created_at');
        if (!$first) {
            return 0;
        }

        $last = DB::table('audit_seals')->orderByDesc('day')->first();
        $day = $last ? Carbon::parse($last->day)->addDay() : Carbon::parse($first)->startOfDay();
        $chain = $last->chain ?? '';
        $made = 0;

        for (; $day->lt(now()->startOfDay()); $day->addDay()) {
            [$count, $digest] = $this->read($day);
            $chain = $this->link($chain, $day->toDateString(), $count, $digest);
            DB::table('audit_seals')->insert([
                'day' => $day->toDateString(), 'line_count' => $count, 'digest' => $digest, 'chain' => $chain, 'intact' => true,
                'found_count' => $count, 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $made++;
        }

        return $made;
    }

    /** Reads the sealed days again. Returns how many no longer agree. */
    public function check(?int $lastDays = null): int
    {
        $wrong = 0;
        $chain = '';
        $since = $lastDays ? now()->subDays($lastDays)->toDateString() : null;
        $expected = null;

        foreach (DB::table('audit_seals')->orderBy('day')->get() as $seal) {
            // the seals themselves: none taken out, none written over
            $good = hash_equals($this->link($chain, $seal->day, (int) $seal->line_count, $seal->digest), $seal->chain) && ($expected === null || $expected === $seal->day);
            $chain = $seal->chain;
            $expected = Carbon::parse($seal->day)->addDay()->toDateString();

            $found = (int) $seal->found_count;
            if (!$since || $seal->day >= $since || !$seal->intact) {
                [$found, $digest] = $this->read(Carbon::parse($seal->day));
                $good = $good && $found === (int) $seal->line_count && hash_equals($seal->digest, $digest);
            } elseif ($good) {
                continue;
            }
            $wrong += $good ? 0 : 1;
            DB::table('audit_seals')->where('id', $seal->id)->update(['intact' => $good, 'found_count' => $found, 'checked_at' => now(), 'updated_at' => now()]);
        }

        return $wrong;
    }

    /** @return array{until:?string, wrong:\Illuminate\Support\Collection, checked:?string, lines:int} */
    public function state(): array
    {
        $all = DB::table('audit_seals')->selectRaw('max(day) as until, max(checked_at) as checked, coalesce(sum(line_count), 0) as total')->first();

        return ['until' => $all->until, 'checked' => $all->checked, 'lines' => (int) $all->total, 'wrong' => DB::table('audit_seals')->where('intact', false)->orderByDesc('day')->limit(20)->get()];
    }

    private function link(string $before, string $day, int $count, string $digest): string
    {
        return hash_hmac('sha256', implode('|', [$before, $day, $count, $digest]), $this->key());
    }

    /** @return array{0:int, 1:string} */
    private function read(Carbon $day): array
    {
        $sum = hash_init('sha256', HASH_HMAC, $this->key());
        $count = 0;
        $after = 0;
        do {
            $rows = DB::table('audit_logs')->where('created_at', '>=', $day->toDateString())->where('created_at', '<', $day->copy()->addDay()->toDateString())->where('id', '>', $after)
                ->orderBy('id')->limit(2000)->get(['id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id', 'ip_address', 'url', 'created_at', 'old_values', 'new_values']);
            foreach ($rows as $r) {
                hash_update($sum, implode("\x1f", [$r->id, $r->user_type, $r->user_id, $r->event, $r->auditable_type, $r->auditable_id, $r->ip_address, $r->url, $r->created_at,
                    $this->values($r->old_values), $this->values($r->new_values)]) . "\x1e");
                $after = $r->id;
                $count++;
            }
        } while ($rows->count() === 2000);

        return [$count, hash_final($sum)];
    }

    /** Older lines kept passwords; taking those out later must not look like tampering. */
    private function values(?string $json): string
    {
        return $json !== null && str_contains($json, 'password') ? (string) json_encode(Secrets::hide(Values::decode($json))) : (string) $json;
    }

    private function key(): string
    {
        return 'audit-seal|' . config('app.key');
    }
}
