<?php

namespace App\Services\Equipment;

use App\Models\Equipment\Check;
use App\Models\Equipment\CheckLine;
use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Place;
use App\Models\Equipment\Repair;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The yearly check of a room: scan what is there, hand it in, and somebody
 * else decides what happens to what is missing or in the wrong room.
 */
class RoomChecks
{
    public function __construct(protected PropertyRegister $register, protected LoanDesk $desk)
    {
    }

    /** Nobody approves their own check. A Super Admin may, in a school where nobody else can. */
    public static function mayDecide(User $user, Check $check): bool
    {
        return $user->can('equipment-manage') && ((int) $check->counted_by !== (int) $user->id || $user->hasRole('Super Admin'));
    }

    public function start(int $placeId, int $by): Check
    {
        return DB::transaction(function () use ($placeId, $by) {
            $place = Place::whereKey($placeId)->where('status', true)->lockForUpdate()->first();
            if (!$place) {
                throw new DeskRefusal(__('That room is not in use. Choose another.'));
            }
            if (Check::where('place_id', $place->id)->whereIn('state', [Check::COUNTING, Check::WAITING])->lockForUpdate()->exists()) {
                throw new DeskRefusal(__('A check of :place is already going on. Finish that one first.', ['place' => $place->name]));
            }
            $check = Check::create(['place_id' => $place->id, 'state' => Check::COUNTING, 'counted_by' => $by]);
            foreach (Item::held()->where('place_id', $place->id)->pluck('id') as $id) {
                $check->lines()->create(['equipment_item_id' => $id, 'listed' => true]);
            }

            return $check;
        });
    }

    protected function counting(Check $check): Check
    {
        $check = Check::whereKey($check->id)->lockForUpdate()->first();
        if (!$check || $check->state !== Check::COUNTING) {
            throw new DeskRefusal(__('This check was already handed in.'));
        }

        return $check;
    }

    /** One item seen in the room. Seeing it twice changes nothing. */
    public function see(Check $check, Item $item, int $by): CheckLine
    {
        return DB::transaction(function () use ($check, $item, $by) {
            $check = $this->counting($check);
            $line = $check->lines()->where('equipment_item_id', $item->id)->first()
                ?? $check->lines()->make(['equipment_item_id' => $item->id, 'listed' => false]);
            if (!$line->seen_at) {
                $line->fill(['seen_at' => now(), 'seen_by' => $by])->save();
            }

            return $line;
        });
    }

    /** It was ticked by mistake. */
    public function unsee(Check $check, CheckLine $line): void
    {
        DB::transaction(function () use ($check, $line) {
            $this->counting($check);
            $line->listed ? $line->update(['seen_at' => null, 'seen_by' => null, 'condition' => null]) : $line->delete();
        });
    }

    public function condition(Check $check, CheckLine $line, string $condition): void
    {
        DB::transaction(function () use ($check, $line, $condition) {
            $this->counting($check);
            if (!$line->seen_at) {
                throw new DeskRefusal(__('First say that you see it.'));
            }
            $line->update(['condition' => $condition]);
        });
    }

    public function drop(Check $check): void
    {
        DB::transaction(function () use ($check) {
            $check = $this->counting($check);
            $check->lines()->delete();
            $check->delete();
        });
    }

    /**
     * Where the items of a check are, by item id: signed out, being repaired,
     * or listed in another room. Empty for an item that should simply be here.
     *
     * @return array<int, array{0: string, 1: string}> away | extra, and the words
     */
    public function whereabouts(Check $check, Collection $lines): array
    {
        $ids = $lines->pluck('equipment_item_id');
        $loans = Loan::whereIn('equipment_item_id', $ids)->open()->get()->keyBy('equipment_item_id');
        $repairs = Repair::whereIn('equipment_item_id', $ids)->open()->get()->keyBy('equipment_item_id');
        $out = [];
        foreach ($lines as $l) {
            $i = $l->item;
            if ($loan = $loans->get($i->id)) {
                $out[$i->id] = ['away', __('Signed out to :name', ['name' => $this->desk->describe($loan->borrower())['name']])];
            } elseif ($repair = $repairs->get($i->id)) {
                $out[$i->id] = ['away', $repair->sent_to ? __('Being repaired by :who', ['who' => $repair->sent_to]) : __('Being repaired')];
            } elseif ($i->trashed()) {
                $out[$i->id] = ['extra', __('Was removed from the property list')];
            } elseif (in_array($i->state, [Item::LOST, Item::RETIRED], true)) {
                // A borrower may still be asked to pay for it: whoever approves should know.
                $by = $i->state === Item::LOST ? Loan::where('equipment_item_id', $i->id)->where('status', Loan::LOST)->latest('id')->first() : null;
                $out[$i->id] = ['extra', $by ? __('The list says: lost by :name', ['name' => $this->desk->describe($by->borrower())['name']]) : __('The list says: :state', ['state' => $i->stateLabel()])];
            } elseif ((int) $i->place_id !== (int) $check->place_id) {
                $out[$i->id] = ['extra', $i->place ? __('Listed in :room', ['room' => $i->place->name]) : __('Has no room yet')];
            }
        }

        return $out;
    }

    public function handIn(Check $check, ?string $note): void
    {
        DB::transaction(function () use ($check, $note) {
            $check = $this->counting($check);
            $lines = $check->lines()->with('item.place')->get();
            if ($lines->isEmpty()) {
                throw new DeskRefusal(__('Nothing was checked. Scan what you see, or drop this check.'));
            }
            if ($lines->whereNotNull('seen_at')->isEmpty() && mb_strlen(trim((string) $note)) < 5) {
                throw new DeskRefusal(__('You did not see one single item. If that is right, say what happened in the note.'));
            }
            $where = $this->whereabouts($check, $lines);
            foreach ($lines as $l) {
                [$kind, $words] = $where[$l->equipment_item_id] ?? [null, null];
                if ($l->seen_at) {
                    // Signed out and yet here: nobody checked it in. The words tell the approver.
                    $result = $l->listed && $kind !== 'extra' ? CheckLine::SEEN : CheckLine::EXTRA;
                } else {
                    // Moved to another room or written off while the check went on: not missing here.
                    $result = $kind ? CheckLine::AWAY : CheckLine::MISSING;
                }
                $l->update(['result' => $result, 'where_now' => $words ? mb_substr($words, 0, 190) : null]);
            }
            $check->update(['state' => Check::WAITING, 'sent_at' => now(), 'note' => trim((string) $note) ?: null]);
        });
    }

    /**
     * @param array<int, string> $actions by line id: lost or looking for what is missing, moved or left for what is extra
     */
    public function decide(Check $check, User $by, bool $yes, array $actions, ?string $note): void
    {
        DB::transaction(function () use ($check, $by, $yes, $actions, $note) {
            $check = Check::with('place')->lockForUpdate()->findOrFail($check->id);
            if ($check->state !== Check::WAITING) {
                throw new DeskRefusal(__('This check was already answered.'));
            }
            if (!self::mayDecide($by, $check)) {
                throw new DeskRefusal(__('Somebody else has to approve your own check.'));
            }
            if ($yes) {
                $lines = $check->lines()->get();
                $items = Item::withTrashed()->whereKey($lines->pluck('equipment_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                // Read with a lock: an item lent a moment ago must not be marked as lost.
                $out = Loan::whereIn('equipment_item_id', $items->keys())->open()->lockForUpdate()->pluck('equipment_item_id')->flip();
                $why = __('Check of :room, :date', ['room' => $check->place->name, 'date' => $check->created_at->format('d/m/Y')]);
                foreach ($lines as $l) {
                    $this->settle($check, $l, $items[$l->equipment_item_id], $actions[$l->id] ?? null, $out->has($l->equipment_item_id), $why, $by->id);
                }
            }
            $check->update(['state' => $yes ? Check::APPROVED : Check::REFUSED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => trim((string) $note) ?: null]);
        });
    }

    protected function settle(Check $check, CheckLine $line, Item $item, ?string $action, bool $out, string $why, int $by): void
    {
        $change = $line->condition && $line->condition !== $item->condition && !$item->trashed() ? ['condition' => $line->condition] : [];
        if ($line->result === CheckLine::MISSING) {
            if ($action === 'lost') {
                // Since the check it was lent, moved, sent for repair or written off: then it is not missing.
                if ($out || $item->trashed() || !in_array($item->state, [Item::ACTIVE, Item::MAINTENANCE], true) || $item->openRepair()->lockForUpdate()->exists() || (int) $item->place_id !== (int) $check->place_id) {
                    $action = 'changed';
                } else {
                    $change['state'] = Item::LOST;
                }
            } else {
                $action = 'looking';
            }
        } elseif ($line->result === CheckLine::EXTRA) {
            if ($action === 'moved' && !$item->trashed()) {
                if (in_array($item->state, [Item::LOST, Item::RETIRED], true)) {
                    $change['state'] = Item::ACTIVE;
                }
                $this->register->relocate($item, ['place_id' => $check->place_id], $why, $by);
            } else {
                $action = 'left';
            }
        } else {
            $action = null;
        }
        if ($change) {
            $item->update($change + ['updated_by' => $by]);
        }
        $line->update(['action' => $action]);
    }
}
