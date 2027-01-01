<?php

namespace App\Services\Shop;

use App\Models\Shop\Event;
use App\Models\Shop\Sheet;
use App\Models\Shop\SheetBack;
use App\Models\Supply\Supply;
use App\Services\Equipment\DeskRefusal;
use App\Services\Supply\SupplyStore;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Items given to somebody to sell at a ceremony, without using the system.
 *
 * The items leave the stock when they are handed over. What does not come back
 * was sold, and its price is what the person owes until it is paid at the shop
 * (Shop::payForSheet, an ordinary receipt) or cancelled with a reason. Nothing
 * here touches the accounts.
 *
 * The sheet is locked before the supplies, and after the till.
 */
class EventSales
{
    public const LONGEST = 90;

    public function __construct(protected SupplyStore $store, protected Shop $shop)
    {
    }

    /** Nobody gives items to, or counts for, themselves. A Super Admin may, in a school where nobody else can. */
    public static function isOwn(User $by, Sheet $sheet): bool
    {
        return $sheet->isHolder($by) && !$by->hasRole('Super Admin');
    }

    protected function notOwn(User $by, Sheet $sheet): void
    {
        if (self::isOwn($by, $sheet)) {
            throw new DeskRefusal(__('Somebody else has to do this for items you took yourself.'));
        }
    }

    protected function date($v, string $refusal): Carbon
    {
        $v = trim((string) $v);
        if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new DeskRefusal($refusal);
        }

        return Carbon::parse($v)->startOfDay();
    }

    protected function event(array $d, User $by): Event
    {
        if (!empty($d['event_id'])) {
            return Event::find((int) $d['event_id']) ?? throw new DeskRefusal(__('Choose the event.'));
        }
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($d['event_name'] ?? '')));
        if (mb_strlen($name) < 3) {
            throw new DeskRefusal(__('Choose the event, or write the name of a new one.'));
        }
        $on = $this->date($d['event_on'] ?? null, __('Write the day of the event.'));

        $name = Str::limit($name, 115, '');

        return Event::where('name', $name)->lockForUpdate()->first() ?? Event::create(['name' => $name, 'held_on' => $on, 'created_by' => $by->id]);
    }

    /**
     * @param array{rows?: array, event_id?: mixed, event_name?: ?string, event_on?: ?string, place_id?: mixed, holder_type?: ?string, holder_id?: mixed, holder_name?: ?string, holder_phone?: ?string, due_on?: ?string, note?: ?string, total?: mixed, once?: ?string} $d
     */
    public function handOut(User $by, array $d): Sheet
    {
        $once = SupplyStore::slip($d['once'] ?? null);
        if ($done = Sheet::where('once', $once)->first()) {
            return $done;
        }
        [$type, $id, $name] = $this->shop->buyer($d['holder_type'] ?? null, $d['holder_id'] ?? null, $d['holder_name'] ?? null, __('Say who takes the items.'));
        $phone = trim((string) ($d['holder_phone'] ?? ''));
        if ($type === 'other' && (!$name || strlen(preg_replace('/\D/', '', $phone)) < 8)) {
            throw new DeskRefusal(__('For somebody who is not in the system, write the full name and the phone number.'));
        }
        $place = $this->store->place($d['place_id'] ?? null);
        $due = $this->date($d['due_on'] ?? null, __('Write the day they have to bring back the money and the rest.'));
        if ($due->lt(today()) || $due->gt(today()->addDays(self::LONGEST))) {
            throw new DeskRefusal(__('The day to bring it back must be between today and :n days from now.', ['n' => self::LONGEST]));
        }
        $rows = array_filter((array) ($d['rows'] ?? []), fn ($r) => !in_array(trim((string) ($r['quantity'] ?? '')), ['', '0'], true));
        if (!$rows) {
            throw new DeskRefusal(__('Write how many of at least one item.'));
        }
        $lines = $this->store->lines($rows);
        foreach ($lines as $n) {
            if ($n != (int) $n || $n > Shop::MOST_EACH) {
                throw new DeskRefusal(__('Write whole numbers, :most at most of one item.', ['most' => Shop::MOST_EACH]));
            }
        }

        return DB::transaction(function () use ($by, $d, $once, $type, $id, $name, $phone, $place, $due, $lines) {
            // Two presses at the same moment wait here for each other.
            User::whereKey($by->id)->lockForUpdate()->first();
            if ($done = Sheet::where('once', $once)->first()) {
                return $done;
            }
            $sheet = new Sheet(['once' => $once, 'place_id' => $place->id, 'holder_type' => $type, 'holder_id' => $id, 'holder_name' => $name,
                'holder_phone' => $phone !== '' ? Str::limit($phone, 28, '') : null, 'due_on' => $due, 'note' => trim((string) ($d['note'] ?? '')) ?: null, 'given_by' => $by->id]);
            $this->notOwn($by, $sheet);
            $items = Supply::with('product')->whereIn('id', array_keys($lines))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $write = [];
            foreach ($lines as $supplyId => $n) {
                $s = $items[$supplyId];
                if (!$s->for_sale || !$s->sale_price || !$s->product?->status) {
                    throw new DeskRefusal(__('The shop does not sell :item.', ['item' => $s->name]));
                }
                $write[] = ['supply_item_id' => $s->id, 'name' => Shop::label($s), 'price' => $s->sale_price, 'given' => (int) $n];
            }
            $total = round(collect($write)->sum(fn ($w) => $w['given'] * $w['price']), 2);
            if (abs($total - (float) (Shop::money($d['total'] ?? null, true) ?? -1)) > 0.001) {
                throw new DeskRefusal(__('A price has just changed: the total is now :total FCFA. Check the list, then try again.', ['total' => number_format($total)]));
            }
            $sheet->event_id = $this->event($d, $by)->id;
            $sheet->save();
            $sheet->lines()->createMany($write);
            $this->store->toSell($place, $lines, $once, $sheet->id, $type === 'other' ? null : $type, $id);
            $sheet->settle($by->id);

            return $sheet;
            // Two people writing the same new event at once: the second tries again and finds it.
        }, 3);
    }

    /**
     * Count what came back.
     *
     * @param array<int, array{back?: mixed, damaged?: mixed, free?: mixed}> $rows by sheet line id
     * @param bool $all that is everything: what is not here was sold
     */
    public function countBack(User $by, Sheet $sheet, array $rows, bool $all, ?string $reason, ?string $once = null): Sheet
    {
        $once = SupplyStore::slip($once);
        $reason = trim((string) $reason);

        return DB::transaction(function () use ($by, $sheet, $rows, $all, $reason, $once) {
            $sheet = Sheet::lockForUpdate()->findOrFail($sheet->id);
            $sheet->setRelation('lines', $sheet->lines()->lockForUpdate()->get());
            if (SheetBack::where('once', $once)->exists()) {
                throw new DeskRefusal(__('This was already saved. Look at the list below.'));
            }
            $this->notOwn($by, $sheet);
            $good = [];
            $any = false;
            foreach ($sheet->lines as $l) {
                $n = [];
                foreach (['back', 'damaged', 'free'] as $k) {
                    $v = trim((string) ($rows[$l->id][$k] ?? ''));
                    if ($v !== '' && (!ctype_digit($v) || strlen($v) > 6)) {
                        throw new DeskRefusal(__('For :item, write whole numbers only.', ['item' => $l->name]));
                    }
                    $n[$k] = (int) $v;
                }
                if (!array_sum($n)) {
                    continue;
                }
                if (array_sum($n) > $l->rest()) {
                    throw new DeskRefusal(__('Only :n of :item can still come back.', ['n' => $l->rest(), 'item' => $l->name]));
                }
                if ($n['damaged'] + $n['free'] > 0) {
                    if (!$by->can('shop-manage')) {
                        throw new DeskRefusal(__('Only the person who manages the shop can accept damaged, lost or free items. Save the rest first.'));
                    }
                    if ($reason === '') {
                        throw new DeskRefusal(__('Say why items are damaged, lost or given free.'));
                    }
                }
                $sheet->backs()->create($n + ['once' => $once, 'sheet_line_id' => $l->id, 'reason' => $reason ?: null, 'done_by' => $by->id]);
                $l->update(['back' => $l->back + $n['back'], 'damaged' => $l->damaged + $n['damaged'], 'free' => $l->free + $n['free']]);
                $n['back'] && $good[$l->supply_item_id] = $n['back'];
                $any = true;
            }
            if (!$any && (!$all || $sheet->counted_at)) {
                throw new DeskRefusal(__('Write what came back. If everything was sold, tick "That is everything".'));
            }
            if ($any && $sheet->paid(true) + $sheet->waived > $sheet->expected() + 0.001) {
                throw new DeskRefusal(__('More money was already handed in than these items leave to pay. Take back that receipt first, then count.'));
            }
            $good && $this->store->toSellBack($good, $sheet->place_id, $once, $sheet->id);
            if ($all && !$sheet->counted_at) {
                $sheet->fill(['counted_at' => now(), 'counted_by' => $by->id]);
            }
            $sheet->settle($by->id);

            return $sheet;
        });
    }

    /** A count written by mistake. What had gone back on the shelf leaves it again. */
    public function undoBack(User $by, SheetBack $back): Sheet
    {
        return DB::transaction(function () use ($by, $back) {
            $sheet = Sheet::with('place')->lockForUpdate()->findOrFail($back->sheet_id);
            $back = SheetBack::with('line')->lockForUpdate()->findOrFail($back->id);
            $this->notOwn($by, $sheet);
            if ($back->undone_at) {
                throw new DeskRefusal(__('This was already undone.'));
            }
            $l = $back->line;
            $l->update(['back' => $l->back - $back->back, 'damaged' => $l->damaged - $back->damaged, 'free' => $l->free - $back->free]);
            if ($back->back) {
                $this->store->toSell($sheet->place, [$l->supply_item_id => (float) $back->back], SupplyStore::slip(), $sheet->id, $sheet->holder_type === 'other' ? null : $sheet->holder_type, $sheet->holder_id);
            }
            $back->update(['undone_at' => now(), 'undone_by' => $by->id]);
            $sheet->settle($by->id);

            return $sheet;
        });
    }

    /** Who may cancel what is missing: not the holder, and not the one who gave the items out, so two people always know. */
    public static function mayWaive(User $by, Sheet $sheet): bool
    {
        return $by->can('shop-manage') && ($by->hasRole('Super Admin') || (!$sheet->isHolder($by) && (int) $sheet->given_by !== (int) $by->id));
    }

    public function waive(User $by, Sheet $sheet, ?string $reason): Sheet
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw new DeskRefusal(__('Say why the missing money does not have to be paid.'));
        }

        return DB::transaction(function () use ($by, $sheet, $reason) {
            $sheet = $this->forWaiving($by, $sheet);
            if ($sheet->state !== Sheet::OWES) {
                throw new DeskRefusal($sheet->state === Sheet::OUT ? __('Count what came back first.') : __('Nothing is missing on this sheet.'));
            }
            $sheet->fill(['waived' => $sheet->owed, 'waive_reason' => Str::limit($reason, 245), 'waived_by' => $by->id, 'waived_at' => now()])->settle($by->id);

            return $sheet;
        });
    }

    public function unwaive(User $by, Sheet $sheet): Sheet
    {
        return DB::transaction(function () use ($by, $sheet) {
            $sheet = $this->forWaiving($by, $sheet);
            if ($sheet->waived <= 0) {
                throw new DeskRefusal(__('Nothing was cancelled on this sheet.'));
            }
            $sheet->fill(['waived' => 0, 'waive_reason' => null, 'waived_by' => null, 'waived_at' => null])->settle($by->id);

            return $sheet;
        });
    }

    protected function forWaiving(User $by, Sheet $sheet): Sheet
    {
        $sheet = Sheet::lockForUpdate()->findOrFail($sheet->id);
        if (!self::mayWaive($by, $sheet)) {
            throw new DeskRefusal(__('Somebody who did not give out or take these items has to decide this.'));
        }

        return $sheet;
    }
}
