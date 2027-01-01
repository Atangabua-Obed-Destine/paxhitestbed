<?php

namespace App\Services\Supply;

use App\Models\Department;
use App\Models\Equipment\Place;
use App\Models\ItemSupplier;
use App\Models\Student;
use App\Models\Supply\Ask;
use App\Models\Supply\Count;
use App\Models\Supply\Delivery;
use App\Models\Supply\Movement;
use App\Models\Supply\Stock;
use App\Models\Supply\Supply;
use App\Models\SupplierBill;
use App\Services\Accounting\SupplierPayables;
use App\Services\Equipment\DeskRefusal;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The store's book: everything that changes how much of a supply there is.
 *
 * Every change goes through write(), which locks the supply first, so two
 * people giving out the last box cannot both succeed, and stock is never below
 * zero. Refusals are DeskRefusals, in words for the person at the screen.
 * Nothing here touches the accounts: a delivery can prepare a supplier's bill,
 * which stays a draft until somebody approves it under Supplier bills.
 */
class SupplyStore
{
    public const MOST_LINES = 60;
    public const MOST = 1000000;

    // ── The one way stock changes ─────────────────────────────────────────

    /** Lock the supplies, always in the same order so two people never wait for each other. */
    protected function lock(iterable $ids)
    {
        return Supply::whereIn('id', collect($ids)->map(fn ($i) => (int) $i)->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Only inside a transaction, with the supply locked. */
    protected function write(Supply $supply, int $placeId, string $lot, string $kind, float $change, string $slip, array $more = []): Movement
    {
        $change = round($change, 2);
        $stock = Stock::where('supply_item_id', $supply->id)->where('place_id', $placeId)->where('lot', $lot)->lockForUpdate()->first()
            ?? new Stock(['supply_item_id' => $supply->id, 'place_id' => $placeId, 'lot' => $lot, 'quantity' => 0]);
        $new = round((float) $stock->quantity + $change, 2);
        if ($new < 0) {
            throw new DeskRefusal(__('There is not enough :item left: :have.', ['item' => $supply->name, 'have' => $supply->amount($stock->quantity)]));
        }
        $stock->quantity = $new;
        $stock->save();

        return Movement::create($more + [
            'supply_item_id' => $supply->id, 'place_id' => $placeId, 'lot' => $lot, 'kind' => $kind, 'change' => $change, 'slip' => $slip,
            'remaining' => (float) Stock::where('supply_item_id', $supply->id)->where('place_id', $placeId)->lockForUpdate()->sum('quantity'),
            'done_by' => auth('web')->id(),
        ]);
    }

    /**
     * Take from a room, what expires first going first. Expired things are never given out.
     *
     * @return array<string, float> lot => quantity
     */
    protected function take(Supply $supply, Place $place, float $quantity, string $kind, string $slip, array $more = []): array
    {
        $stocks = Stock::where('supply_item_id', $supply->id)->where('place_id', $place->id)->usable()
            // "none" sorts after every date, so dated things go first.
            ->orderBy('lot')->lockForUpdate()->get();
        $have = round($stocks->sum('quantity'), 2);
        if ($have < $quantity) {
            throw new DeskRefusal($have > 0
                ? __(':place has only :have of :item.', ['place' => $place->name, 'have' => $supply->amount($have), 'item' => $supply->name])
                : __(':place has no :item to give.', ['place' => $place->name, 'item' => $supply->name]));
        }
        $taken = [];
        $left = $quantity;
        foreach ($stocks as $s) {
            $n = round(min($left, $s->quantity), 2);
            if ($n <= 0) {
                break;
            }
            $this->write($supply, $place->id, $s->lot, $kind, -$n, $slip, $more);
            $taken[$s->lot] = $n;
            $left = round($left - $n, 2);
        }

        return $taken;
    }

    /** The button was pressed twice: the first press already did it. */
    protected function once(string $slip): void
    {
        if (Movement::where('slip', $slip)->exists()) {
            throw new DeskRefusal(__('This was already saved. Look at the history before doing it again.'));
        }
    }

    // ── Cleaning what a form sends ────────────────────────────────────────

    /** A slip number from the form's hidden field, or a new one. */
    public static function slip($given = null): string
    {
        return Str::isUuid((string) $given) ? strtolower((string) $given) : (string) Str::uuid();
    }

    /** @return float|null null when it is not a quantity above zero */
    public static function quantity($v): ?float
    {
        $v = str_replace([' ', "\u{00A0}"], '', (string) $v);
        // "2,5" is two and a half; "1,500" is fifteen hundred.
        $v = preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $v) ? str_replace(',', '', $v) : str_replace(',', '.', $v);
        if (!is_numeric($v) || $v < 0.01 || $v > self::MOST || round((float) $v, 2) != (float) $v) {
            return null;
        }

        return round((float) $v, 2);
    }

    /**
     * [['item' => id, 'quantity' => n, ...], ...] with empty rows dropped and doubles added together.
     *
     * @return array<int, float> supply id => quantity
     */
    public function lines(array $rows): array
    {
        $out = [];
        $names = Supply::whereIn('id', array_filter(array_map(fn ($r) => (int) ($r['item'] ?? 0), $rows)))->get()->keyBy('id');
        foreach ($rows as $r) {
            $id = (int) ($r['item'] ?? 0);
            $q = trim((string) ($r['quantity'] ?? ''));
            if (!$id && $q === '') {
                continue;
            }
            $supply = $names[$id] ?? null;
            if (!$supply) {
                throw new DeskRefusal(__('Choose what it is on every line, or empty the line.'));
            }
            if (!$supply->status) {
                throw new DeskRefusal(__(':item is no longer used.', ['item' => $supply->name]));
            }
            $n = self::quantity($q);
            if ($n === null) {
                throw new DeskRefusal(__('Write how many of :item, as a number above zero.', ['item' => $supply->name]));
            }
            $out[$id] = round(($out[$id] ?? 0) + $n, 2);
        }
        if (!$out) {
            throw new DeskRefusal(__('Write at least one supply and how many.'));
        }
        if (count($out) > self::MOST_LINES) {
            throw new DeskRefusal(__('Too many lines: :most at most.', ['most' => self::MOST_LINES]));
        }

        return $out;
    }

    /** An expiry date from a form: "none" when empty. */
    public function lot(Supply $supply, $date): string
    {
        $date = trim((string) $date);
        if ($date === '') {
            if ($supply->expires) {
                throw new DeskRefusal(__('Write the expiry date of :item. It is on the pack.', ['item' => $supply->name]));
            }

            return Stock::NONE;
        }
        try {
            $d = Carbon::createFromFormat('Y-m-d', $date);
        } catch (\Throwable $e) {
            $d = null;
        }
        if (!$d || $d->format('Y-m-d') !== $date || $d->year < 2000 || $d->year > 2100) {
            throw new DeskRefusal(__('The expiry date of :item is not a date.', ['item' => $supply->name]));
        }

        return $date;
    }

    public function place($id): Place
    {
        $place = Place::where('status', true)->find((int) $id);
        if (!$place) {
            throw new DeskRefusal(__('Choose the store or room.'));
        }

        return $place;
    }

    /** @return array{0:string,1:int} department | staff | student, and who */
    public function receiver(?string $type, $id): array
    {
        $ok = match ($type) {
            'department' => Department::where('id', (int) $id)->exists(),
            'staff' => User::where('id', (int) $id)->where('status', '1')->exists(),
            'student' => Student::where('id', (int) $id)->exists(),
            default => false,
        };
        if (!$ok) {
            throw new DeskRefusal(__('Say who receives it.'));
        }

        return [$type, (int) $id];
    }

    // ── The list ──────────────────────────────────────────────────────────

    /** What was already on the shelf when the supply was put in the system. */
    public function opening(Supply $supply, Place $place, float $quantity, string $lot, ?string $slip = null): void
    {
        DB::transaction(function () use ($supply, $place, $quantity, $lot, $slip) {
            $supply = $this->lock([$supply->id])[$supply->id];
            $this->write($supply, $place->id, $lot, 'opening', $quantity, $slip ?? self::slip());
        });
    }

    // ── Giving out ────────────────────────────────────────────────────────

    /** Give without a request. Returns the slip number. */
    public function give(int $placeId, array $receiver, array $rows, ?string $reason, ?string $collectedBy, ?string $once = null): string
    {
        $slip = self::slip($once);
        $lines = $this->lines($rows);
        $place = $this->place($placeId);
        [$type, $id] = $this->receiver($receiver[0] ?? null, $receiver[1] ?? null);

        DB::transaction(function () use ($slip, $lines, $place, $type, $id, $reason, $collectedBy) {
            $supplies = $this->lock(array_keys($lines));
            $this->once($slip);
            foreach ($lines as $supplyId => $n) {
                $this->take($supplies[$supplyId], $place, $n, 'issue', $slip, [
                    'to_type' => $type, 'to_id' => $id, 'reason' => $reason, 'collected_by' => $collectedBy,
                ]);
            }
        });

        return $slip;
    }

    /** Something given is brought back unused. */
    public function bringBack(Movement $issue, $quantity, ?string $reason, ?string $once = null): void
    {
        $slip = self::slip($once);
        $n = self::quantity($quantity);
        DB::transaction(function () use ($issue, $n, $reason, $slip) {
            $supply = $this->lock([$issue->supply_item_id])[$issue->supply_item_id];
            $this->once($slip);
            $out = $issue->stillOut();
            if ($issue->kind !== 'issue' || $out <= 0) {
                throw new DeskRefusal(__('Everything on this line was already brought back.'));
            }
            if ($n === null || $n > $out) {
                throw new DeskRefusal(__('At most :most can be brought back.', ['most' => $supply->amount($out)]));
            }
            $this->write($supply, $issue->place_id, $issue->lot, 'issue_back', $n, $slip, [
                'to_type' => $issue->to_type, 'to_id' => $issue->to_id, 'source_id' => $issue->id, 'reason' => $reason,
            ]);
        });
    }

    // ── The school shop ───────────────────────────────────────────────────

    /** Take what was sold. Inside the sale's transaction: no stock, no sale. @param array<int, float> $lines supply id => quantity */
    public function sold(Place $place, array $lines, string $slip, int $saleId, ?string $type, ?int $id): void
    {
        $supplies = $this->lock(array_keys($lines));
        foreach ($lines as $supplyId => $n) {
            $this->take($supplies[$supplyId], $place, $n, 'sale', $slip, ['to_type' => $type, 'to_id' => $id, 'source_id' => $saleId]);
        }
    }

    /** Something sold is put back on the shelf, with the expiry date it left with. */
    public function soldBack(int $supplyId, int $placeId, float $quantity, string $slip, int $saleId, string $reason): void
    {
        $supply = $this->lock([$supplyId])[$supplyId];
        $lot = Movement::where('kind', 'sale')->where('source_id', $saleId)->where('supply_item_id', $supplyId)->latest('id')->value('lot') ?? Stock::NONE;
        $this->write($supply, $placeId, $lot, 'sale_back', $quantity, $slip, ['source_id' => $saleId, 'reason' => $reason]);
    }

    /** Handed to somebody who sells for the school: out of the stock until it is counted back. @param array<int, float> $lines supply id => quantity */
    public function toSell(Place $place, array $lines, string $slip, int $sheetId, ?string $type, ?int $id): void
    {
        $supplies = $this->lock(array_keys($lines));
        foreach ($lines as $supplyId => $n) {
            $this->take($supplies[$supplyId], $place, $n, 'to_sell', $slip, ['to_type' => $type, 'to_id' => $id, 'source_id' => $sheetId]);
        }
    }

    /** What was not sold is put back, each with an expiry date it left with. @param array<int, int> $lines supply id => quantity */
    public function toSellBack(array $lines, int $placeId, string $slip, int $sheetId): void
    {
        $supplies = $this->lock(array_keys($lines));
        foreach ($lines as $supplyId => $n) {
            // What expires first was given first, so what is left is what expires last.
            $lots = Movement::whereIn('kind', ['to_sell', 'to_sell_back'])->where('source_id', $sheetId)->where('supply_item_id', $supplyId)
                ->groupBy('lot')->orderByDesc('lot')->pluck(DB::raw('-sum(`change`)'), 'lot');
            foreach ($lots as $lot => $out) {
                $part = min($n, (float) $out);
                if ($part > 0) {
                    $this->write($supplies[$supplyId], $placeId, (string) $lot, 'to_sell_back', $part, $slip, ['source_id' => $sheetId]);
                    $n -= $part;
                }
            }
            if ($n > 0) {
                throw new DeskRefusal(__('More :item came back than were given out.', ['item' => $supplies[$supplyId]->name]));
            }
        }
    }

    // ── Requests ──────────────────────────────────────────────────────────

    public function ask(User $by, array $rows, string $purpose, ?int $departmentId, ?string $neededOn, ?string $once = null): Ask
    {
        $lines = $this->lines($rows);
        $slip = self::slip($once);
        if (Ask::where('once', $slip)->exists()) {
            throw new DeskRefusal(__('This was already sent. You see it in the list.'));
        }

        return DB::transaction(function () use ($by, $lines, $purpose, $departmentId, $neededOn, $slip) {
            $ask = Ask::create([
                'once' => $slip, 'asked_by' => $by->id, 'department_id' => $departmentId, 'purpose' => $purpose, 'needed_on' => $neededOn, 'state' => Ask::WAITING,
            ]);
            foreach ($lines as $id => $n) {
                $ask->lines()->create(['supply_item_id' => $id, 'asked' => $n]);
            }

            return $ask;
        });
    }

    /** Nobody answers their own request, so two people always know. A Super Admin may, in a school where nobody else can. */
    public static function mayDecide(User $user, ?int $ownerId): bool
    {
        return $user->can('supply-approve') && ((int) $ownerId !== (int) $user->id || $user->hasRole('Super Admin'));
    }

    /** @param array<int, mixed> $approved request line id => quantity; 0 leaves that line out */
    public function approve(Ask $ask, User $by, array $approved, ?string $note): void
    {
        $this->decide($ask, $by, function (Ask $ask) use ($approved) {
            $any = false;
            foreach ($ask->lines as $line) {
                $v = trim((string) ($approved[$line->id] ?? $line->asked));
                $n = in_array($v, ['', '0', '0.0', '0.00'], true) ? 0.0 : self::quantity($v);
                if ($n === null || $n > $line->asked) {
                    throw new DeskRefusal(__('For :item, approve a number from 0 to :asked.', ['item' => $line->supply->name, 'asked' => Supply::number($line->asked)]));
                }
                $line->update(['approved' => $n]);
                $any = $any || $n > 0;
            }
            if (!$any) {
                throw new DeskRefusal(__('Nothing is approved on any line. To say no, press "Refuse" instead.'));
            }

            return Ask::APPROVED;
        }, $note);
    }

    public function refuse(Ask $ask, User $by, string $note): void
    {
        $this->decide($ask, $by, fn () => Ask::REFUSED, $note);
    }

    protected function decide(Ask $ask, User $by, callable $do, ?string $note): void
    {
        DB::transaction(function () use ($ask, $by, $do, $note) {
            $ask = Ask::with('lines.supply')->lockForUpdate()->findOrFail($ask->id);
            if ($ask->state !== Ask::WAITING) {
                throw new DeskRefusal(__('This request was already answered: :state.', ['state' => $ask->stateLabel()]));
            }
            if (!self::mayDecide($by, $ask->asked_by)) {
                throw new DeskRefusal(__('Somebody else has to answer your own request.'));
            }
            $ask->update(['state' => $do($ask), 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
    }

    /** The person who asked changes their mind, before anything is given. */
    public function cancel(Ask $ask, User $by): void
    {
        DB::transaction(function () use ($ask, $by) {
            $ask = Ask::with('lines')->lockForUpdate()->findOrFail($ask->id);
            if ((int) $ask->asked_by !== (int) $by->id || !in_array($ask->state, [Ask::WAITING, Ask::APPROVED], true) || $ask->lines->sum('given') > 0) {
                throw new DeskRefusal(__('This request can no longer be cancelled.'));
            }
            $ask->update(['state' => Ask::CANCELLED]);
        });
    }

    /**
     * Hand over what was approved, all of it or a part. Returns the slip number.
     *
     * @param array<int, mixed> $give request line id => quantity; empty or 0 leaves it for later
     */
    public function giveFor(Ask $ask, int $placeId, array $give, ?string $collectedBy, ?string $once = null): string
    {
        $slip = self::slip($once);
        $place = $this->place($placeId);
        DB::transaction(function () use ($ask, $place, $give, $collectedBy, $slip) {
            $ask = Ask::with('lines')->lockForUpdate()->findOrFail($ask->id);
            $supplies = $this->lock($ask->lines->pluck('supply_item_id'));
            $this->once($slip);
            if ($ask->state !== Ask::APPROVED) {
                throw new DeskRefusal(__('Only an approved request can be given: this one is ":state".', ['state' => $ask->stateLabel()]));
            }
            [$type, $id] = $ask->department_id ? ['department', $ask->department_id] : ['staff', $ask->asked_by];
            $any = false;
            foreach ($ask->lines as $line) {
                $v = trim((string) ($give[$line->id] ?? ''));
                if ($v === '' || (is_numeric($v) && (float) $v == 0.0)) {
                    continue;
                }
                $supply = $supplies[$line->supply_item_id];
                $n = self::quantity($v);
                if ($n === null || $n > $line->toGive()) {
                    throw new DeskRefusal(__('For :item, at most :most is left to give.', ['item' => $supply->name, 'most' => $supply->amount($line->toGive())]));
                }
                $this->take($supply, $place, $n, 'issue', $slip, [
                    'to_type' => $type, 'to_id' => $id, 'source_id' => $ask->id, 'reason' => Str::limit($ask->purpose, 240), 'collected_by' => $collectedBy,
                ]);
                $line->update(['given' => round($line->given + $n, 2)]);
                $any = true;
            }
            if (!$any) {
                throw new DeskRefusal(__('Write how many you are giving on at least one line.'));
            }
            if ($ask->lines->every(fn ($l) => $l->toGive() <= 0)) {
                $ask->update(['state' => Ask::GIVEN]);
            }
        });

        return $slip;
    }

    /** The rest will not come: stop waiting for it. */
    public function close(Ask $ask): void
    {
        DB::transaction(function () use ($ask) {
            $ask = Ask::lockForUpdate()->findOrFail($ask->id);
            if ($ask->state !== Ask::APPROVED) {
                throw new DeskRefusal(__('Only an approved request can be closed.'));
            }
            $ask->update(['state' => Ask::CLOSED]);
        });
    }

    // ── Deliveries ────────────────────────────────────────────────────────

    /** @param array $rows each with item, quantity, cost (of one) and expiry */
    public function receive(int $placeId, ?int $supplierId, string $receivedOn, array $rows, ?string $reference, ?string $notes, int $by, ?string $once = null): Delivery
    {
        $place = $this->place($placeId);
        $slip = self::slip($once);
        if ($supplierId && !ItemSupplier::whereKey($supplierId)->exists()) {
            throw new DeskRefusal(__('Choose the supplier.'));
        }
        $rows = array_values(array_filter($rows, fn ($r) => !empty($r['item']) || trim((string) ($r['quantity'] ?? '')) !== ''));
        // Says what is wrong with a line; the lines themselves are kept apart, for their dates and prices.
        $this->lines($rows);

        return DB::transaction(function () use ($place, $supplierId, $receivedOn, $rows, $reference, $notes, $by, $slip) {
            $supplies = $this->lock(array_column($rows, 'item'));
            if (Delivery::where('once', $slip)->exists()) {
                throw new DeskRefusal(__('This delivery was already saved. You see it in the list.'));
            }
            $delivery = Delivery::create([
                'once' => $slip, 'supplier_id' => $supplierId, 'place_id' => $place->id, 'received_on' => $receivedOn,
                'reference' => $reference, 'notes' => $notes, 'received_by' => $by,
            ]);
            foreach ($rows as $r) {
                $supply = $supplies[(int) $r['item']];
                $n = self::quantity($r['quantity']);
                $lot = $this->lot($supply, $r['expiry'] ?? '');
                if ($lot !== Stock::NONE && $lot < $receivedOn) {
                    throw new DeskRefusal(__(':item had already expired when it came. Do not accept it, or correct the date.', ['item' => $supply->name]));
                }
                $cost = trim((string) ($r['cost'] ?? ''));
                if ($cost !== '' && (!is_numeric($cost) || $cost < 0 || $cost > 1e9)) {
                    throw new DeskRefusal(__('The price of :item is not an amount.', ['item' => $supply->name]));
                }
                $delivery->lines()->create(['supply_item_id' => $supply->id, 'lot' => $lot, 'quantity' => $n, 'unit_cost' => $cost === '' ? null : round((float) $cost, 2)]);
                $this->write($supply, $place->id, $lot, 'delivery', $n, $slip, ['source_id' => $delivery->id, 'reason' => $reference]);
                if ($cost !== '') {
                    $supply->update(['last_cost' => round((float) $cost, 2)]);
                }
            }

            return $delivery;
        });
    }

    /** Entered by mistake: take it all out again, while it is all still there. */
    public function undoDelivery(Delivery $delivery, int $by, string $reason): void
    {
        DB::transaction(function () use ($delivery, $by, $reason) {
            $delivery = Delivery::with('lines', 'bill')->lockForUpdate()->findOrFail($delivery->id);
            if ($delivery->undone_at) {
                throw new DeskRefusal(__('This delivery was already cancelled.'));
            }
            if ($bill = $delivery->liveBill()) {
                throw new DeskRefusal(__('It has a supplier\'s bill, :number. Delete or void that bill first.', ['number' => $bill->number]));
            }
            $supplies = $this->lock($delivery->lines->pluck('supply_item_id'));
            $slip = self::slip();
            foreach ($delivery->lines as $l) {
                $this->write($supplies[$l->supply_item_id], $delivery->place_id, $l->lot, 'delivery_undone', -$l->quantity, $slip, ['source_id' => $delivery->id, 'reason' => $reason]);
            }
            $delivery->update(['undone_at' => now(), 'undone_by' => $by]);
        });
    }

    /**
     * Put the delivery on a supplier's bill, as a draft: nothing is posted here.
     *
     * @param array<int, mixed> $categories supply id => expense category id
     */
    public function prepareBill(Delivery $delivery, array $categories, int $by): SupplierBill
    {
        return DB::transaction(function () use ($delivery, $categories, $by) {
            $delivery = Delivery::with('lines.supply', 'bill')->lockForUpdate()->findOrFail($delivery->id);
            if ($delivery->undone_at) {
                throw new DeskRefusal(__('This delivery was cancelled.'));
            }
            if ($bill = $delivery->liveBill()) {
                throw new DeskRefusal(__('It is already on bill :number.', ['number' => $bill->number]));
            }
            if (!$delivery->supplier_id) {
                throw new DeskRefusal(__('This delivery has no supplier. Enter the payment under Expenses instead.'));
            }
            if ($delivery->lines->contains(fn ($l) => $l->unit_cost === null)) {
                throw new DeskRefusal(__('Some lines have no price, so the bill cannot be prepared from here. Enter it under Supplier bills.'));
            }
            $lines = $delivery->lines->filter(fn ($l) => $l->cost() > 0)->map(fn ($l) => [
                'description' => Str::limit($l->supply->name . ', ' . $l->supply->amount($l->quantity) . ' x ' . number_format($l->unit_cost, floor($l->unit_cost) == $l->unit_cost ? 0 : 2), 250),
                'expense_category_id' => $categories[$l->supply_item_id] ?? null,
                'amount' => $l->cost(),
            ])->values()->all();
            try {
                $bill = app(SupplierPayables::class)->saveDraft([
                    'supplier_id' => $delivery->supplier_id, 'supplier_reference' => $delivery->reference, 'bill_date' => $delivery->received_on->toDateString(),
                    'description' => __('Supplies received on :date', ['date' => $delivery->received_on->format('d/m/Y')]), 'lines' => $lines,
                ], $by);
            } catch (DeskRefusal $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new DeskRefusal($e->getMessage());
            }
            // Remembered, so the next delivery already has it.
            foreach ($delivery->lines as $l) {
                if (!empty($categories[$l->supply_item_id])) {
                    $l->supply->update(['expense_category_id' => (int) $categories[$l->supply_item_id]]);
                }
            }
            $delivery->update(['supplier_bill_id' => $bill->id]);

            return $bill;
        });
    }

    // ── Moving and throwing away ──────────────────────────────────────────

    public function move(int $fromId, int $toId, array $rows, ?string $reason, ?string $once = null): string
    {
        $slip = self::slip($once);
        $lines = $this->lines($rows);
        $from = $this->place($fromId);
        $to = $this->place($toId);
        if ($from->id === $to->id) {
            throw new DeskRefusal(__('Choose two different rooms.'));
        }
        DB::transaction(function () use ($slip, $lines, $from, $to, $reason) {
            $supplies = $this->lock(array_keys($lines));
            $this->once($slip);
            foreach ($lines as $id => $n) {
                foreach ($this->take($supplies[$id], $from, $n, 'move_out', $slip, ['reason' => $reason, 'source_id' => $to->id]) as $lot => $taken) {
                    $this->write($supplies[$id], $to->id, (string) $lot, 'move_in', $taken, $slip, ['reason' => $reason, 'source_id' => $from->id]);
                }
            }
        });

        return $slip;
    }

    /** Expired, broken or spoilt: out of the stock, with the reason. */
    public function throwAway(Stock $stock, $quantity, string $reason, ?string $once = null): void
    {
        $slip = self::slip($once);
        $n = self::quantity($quantity);
        DB::transaction(function () use ($stock, $n, $reason, $slip) {
            $supply = $this->lock([$stock->supply_item_id])[$stock->supply_item_id];
            $this->once($slip);
            if ($n === null) {
                throw new DeskRefusal(__('Write how many of :item, as a number above zero.', ['item' => $supply->name]));
            }
            $this->write($supply, $stock->place_id, $stock->lot, 'written_off', -$n, $slip, ['reason' => $reason]);
        });
    }

    // ── Counting ──────────────────────────────────────────────────────────

    public function startCount(int $placeId, int $by): Count
    {
        $place = $this->place($placeId);

        return DB::transaction(function () use ($place, $by) {
            Place::whereKey($place->id)->lockForUpdate()->first();
            if (Count::where('place_id', $place->id)->whereIn('state', [Count::COUNTING, Count::WAITING])->exists()) {
                throw new DeskRefusal(__('A count of :place is already going on. Finish that one first.', ['place' => $place->name]));
            }
            $count = Count::create(['place_id' => $place->id, 'state' => Count::COUNTING, 'counted_by' => $by]);
            foreach (Stock::where('place_id', $place->id)->there()->get() as $s) {
                $count->lines()->create(['supply_item_id' => $s->supply_item_id, 'lot' => $s->lot]);
            }

            return $count;
        });
    }

    /**
     * Keep what was counted so far. What the system had is noted at the moment a
     * number is written, so things given out later do not look missing.
     *
     * @param array<int, array{counted?:mixed, reason?:mixed}> $rows by count line id
     * @param array $found things on the shelf that are not in the list: item, quantity, expiry
     */
    public function saveCount(Count $count, array $rows, array $found, ?string $note): void
    {
        DB::transaction(function () use ($count, $rows, $found, $note) {
            $count = $this->counting($count);
            foreach ($count->lines()->with('supply')->get() as $line) {
                if (!array_key_exists($line->id, $rows)) {
                    continue;
                }
                $v = trim((string) ($rows[$line->id]['counted'] ?? ''));
                $n = null;
                if ($v !== '') {
                    $n = is_numeric($v) && (float) $v == 0.0 ? 0.0 : self::quantity($v);
                    if ($n === null) {
                        throw new DeskRefusal(__('Write how many of :item there are, or 0 if there is none.', ['item' => $line->supply->name]));
                    }
                }
                $reason = trim((string) ($rows[$line->id]['reason'] ?? ''));
                $line->reason = $reason !== '' ? mb_substr($reason, 0, 250) : null;
                if ($n !== $line->counted) {
                    $line->counted = $n;
                    $line->expected = $n === null ? null : $this->inSystem($line->supply_item_id, $count->place_id, $line->lot);
                }
                $line->save();
            }
            foreach ($found as $r) {
                if (empty($r['item']) && trim((string) ($r['quantity'] ?? '')) === '') {
                    continue;
                }
                $id = array_key_first($this->lines([$r]));
                $supply = Supply::find($id);
                $lot = $this->lot($supply, $r['expiry'] ?? '');
                if ($count->lines()->where('supply_item_id', $id)->where('lot', $lot)->exists()) {
                    throw new DeskRefusal(__(':item is already in the list above. Write the number there.', ['item' => $supply->name]));
                }
                $count->lines()->create(['supply_item_id' => $id, 'lot' => $lot, 'counted' => self::quantity($r['quantity']), 'expected' => $this->inSystem($id, $count->place_id, $lot)]);
            }
            $count->update(['note' => $note]);
        });
    }

    protected function inSystem(int $supplyId, int $placeId, string $lot): float
    {
        return (float) Stock::where('supply_item_id', $supplyId)->where('place_id', $placeId)->where('lot', $lot)->value('quantity');
    }

    protected function counting(Count $count): Count
    {
        $count = Count::lockForUpdate()->findOrFail($count->id);
        if ($count->state !== Count::COUNTING) {
            throw new DeskRefusal(__('This count was already handed in.'));
        }

        return $count;
    }

    public function handIn(Count $count): void
    {
        DB::transaction(function () use ($count) {
            $count = $this->counting($count);
            $empty = $count->lines()->whereNull('counted')->count();
            if ($empty) {
                throw new DeskRefusal(trans_choice(':count line has no number yet. Write 0 if there is none.|:count lines have no number yet. Write 0 where there is none.', $empty, ['count' => $empty]));
            }
            if (!$count->lines()->exists()) {
                throw new DeskRefusal(__('Nothing was counted.'));
            }
            $count->update(['state' => Count::WAITING, 'sent_at' => now()]);
        });
    }

    public function dropCount(Count $count): void
    {
        DB::transaction(function () use ($count) {
            $count = $this->counting($count);
            $count->lines()->delete();
            $count->delete();
        });
    }

    public function decideCount(Count $count, User $by, bool $yes, ?string $note): void
    {
        DB::transaction(function () use ($count, $by, $yes, $note) {
            $count = Count::with('lines')->lockForUpdate()->findOrFail($count->id);
            if ($count->state !== Count::WAITING) {
                throw new DeskRefusal(__('This count was already answered.'));
            }
            if (!self::mayDecide($by, $count->counted_by)) {
                throw new DeskRefusal(__('Somebody else has to approve your own count.'));
            }
            if ($yes) {
                $supplies = $this->lock($count->lines->pluck('supply_item_id'));
                $slip = self::slip();
                foreach ($count->lines as $l) {
                    // Only the difference: what was given or received since the count stays counted.
                    if ($l->difference() != 0.0) {
                        try {
                            $this->write($supplies[$l->supply_item_id], $count->place_id, $l->lot, 'count', $l->difference(), $slip, ['source_id' => $count->id, 'reason' => $l->reason]);
                        } catch (DeskRefusal $e) {
                            throw new DeskRefusal(__(':item was given out after it was counted, so this count no longer fits. Refuse it and count again.', ['item' => $supplies[$l->supply_item_id]->name]));
                        }
                    }
                }
            }
            $count->update(['state' => $yes ? Count::APPROVED : Count::REFUSED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
    }
}
