<?php

namespace App\Services\Equipment;

use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Move;
use App\Models\Equipment\Place;
use App\Models\Equipment\Repair;
use App\Models\FixedAsset;
use App\Models\Student;
use App\Models\StudentEnroll;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the school owns: adding it, moving it, and sending it for repair.
 *
 * Refusals are DeskRefusals, written for the person at the screen. Nothing here
 * touches the accounts: what an item cost is a note, not a payment.
 */
class PropertyRegister
{
    /** The most identical items one form or one line of a file may add. */
    public const MOST_AT_ONCE = 300;

    private const PREFIXES = [
        'laptop' => 'LAP', 'projector' => 'PRJ', 'desktop' => 'COM', 'computer' => 'COM', 'printer' => 'PRT',
        'microscope' => 'MIC', 'chair' => 'CHR', 'table' => 'TAB', 'desk' => 'DSK', 'bench' => 'BEN',
        'speaker' => 'SPK', 'camera' => 'CAM', 'screen' => 'SCR', 'monitor' => 'MON', 'cupboard' => 'CUP',
        'shelf' => 'SHF', 'fan' => 'FAN', 'fridge' => 'FRG', 'generator' => 'GEN', 'bed' => 'BED', 'scanner' => 'SCN',
        'router' => 'RTR', 'ups' => 'UPS', 'tablet' => 'TBL', 'vehicle' => 'VEH', 'mannequin' => 'MAN',
    ];

    // ── Codes ─────────────────────────────────────────────────────────────

    /** "Laptop" gives LAP, "Epson projector" gives PRJ, anything else its first three letters. */
    public function prefixFor(?string $kind, string $name): string
    {
        foreach ([$kind, $name] as $text) {
            $words = preg_split('/[^a-z]+/', Str::lower(Str::ascii((string) $text)), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($words as $word) {
                $hit = self::PREFIXES[$word] ?? self::PREFIXES[Str::singular($word)] ?? null;
                if ($hit) {
                    return $hit;
                }
            }
        }
        $letters = preg_replace('/[^A-Z]/', '', Str::upper(Str::ascii($kind ?: $name)));

        return strlen($letters) >= 2 ? substr($letters, 0, 3) : 'ITM';
    }

    /**
     * The next free codes, in order. Codes of removed items are never used
     * again: their old stickers may still be on something.
     *
     * @param string|null $first the first code wanted; the rest count up from it
     * @param string[]    $taken codes promised to other lines of the same file
     * @return string[]
     */
    public function codes(int $many, ?string $first, ?string $kind, string $name, array $taken = []): array
    {
        $first = Item::normaliseCode($first);
        if ($first !== '') {
            if ($many === 1) {
                return [$first];
            }
            if (!preg_match('/^(.*?)(\d+)$/', $first, $m) || strlen($m[2]) > 9) {
                throw new DeskRefusal(__('To add several at once, the first code has to end with a number, like :code-001.', ['code' => rtrim($first, '-.')]));
            }

            return array_map(fn ($i) => $m[1] . str_pad((string) ((int) $m[2] + $i), strlen($m[2]), '0', STR_PAD_LEFT), range(0, $many - 1));
        }

        $prefix = $this->prefixFor($kind, $name) . '-';
        $highest = 0;
        $known = Item::withTrashed()->where('code', 'like', $prefix . '%')->pluck('code')->merge($taken);
        foreach ($known as $code) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d{1,9})$/', $code, $m)) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return array_map(fn ($i) => $prefix . str_pad((string) ($highest + $i), 3, '0', STR_PAD_LEFT), range(1, $many));
    }

    /** Why these codes cannot be used; null when they can. */
    public function codeProblem(array $codes, ?int $exceptId = null): ?string
    {
        foreach ($codes as $code) {
            if (strlen($code) < 2 || strlen($code) > 40 || !preg_match('/^[A-Z0-9][A-Z0-9\-.]*$/', $code)) {
                return __('":code" cannot go on a sticker. Use only letters, numbers, dashes and dots, for example PRJ-003.', ['code' => $code]);
            }
        }
        $old = Item::withTrashed()->whereIn('code', $codes)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->orderBy('code')->first();
        if ($old) {
            return $old->trashed()
                ? __(':code belonged to an item that was removed. Use a new code, so its old sticker cannot be confused with this one.', ['code' => $old->code])
                : __(':code is already used, for :name.', ['code' => $old->code, 'name' => $old->name]);
        }
        $person = User::whereIn('staff_id', $codes)->value('staff_id')
            ?? StudentEnroll::whereIn('matricule', $codes)->value('matricule')
            ?? Student::whereIn('student_id', $codes)->value('student_id');

        return $person ? __('":code" is somebody\'s ID number. Choose a code like PRJ-003 so scans cannot be confused.', ['code' => $person]) : null;
    }

    /** The item that already carries this serial number. */
    public function serialHolder(?string $serial, ?int $exceptId = null): ?Item
    {
        $serial = trim((string) $serial);

        return $serial === '' ? null : Item::where('serial_number', $serial)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->first();
    }

    // ── Adding ────────────────────────────────────────────────────────────

    /**
     * Add one item, or several alike, each with its own code.
     *
     * @param string[] $serials one for each item, as far as they are known
     * @return Collection<int, Item>
     */
    public function add(array $data, int $many, ?string $firstCode, array $serials, int $by): Collection
    {
        if ($many < 1 || $many > self::MOST_AT_ONCE) {
            throw new DeskRefusal(__('Add between 1 and :most at a time.', ['most' => self::MOST_AT_ONCE]));
        }
        $serials = array_values(array_filter(array_map('trim', $serials), fn ($s) => $s !== ''));
        if (count($serials) > $many) {
            throw new DeskRefusal(__('There are :serials serial numbers for :many items.', ['serials' => count($serials), 'many' => $many]));
        }
        if (count(array_unique(array_map('mb_strtolower', $serials))) < count($serials)) {
            throw new DeskRefusal(__('The same serial number is there twice.'));
        }
        foreach ($serials as $serial) {
            if ($holder = $this->serialHolder($serial)) {
                throw new DeskRefusal(__('Serial number :serial is already listed as :code (:name).', ['serial' => $serial, 'code' => $holder->code, 'name' => $holder->name]));
            }
        }

        return DB::transaction(function () use ($data, $many, $firstCode, $serials, $by) {
            $codes = $this->codes($many, $firstCode, $data['category'] ?? null, $data['name']);
            if ($problem = $this->codeProblem($codes)) {
                throw new DeskRefusal($problem);
            }

            return collect($codes)->map(fn ($code, $i) => Item::create([
                'code' => $code,
                'serial_number' => $serials[$i] ?? null,
                'created_by' => $by,
            ] + $data));
        });
    }

    // ── Moving ────────────────────────────────────────────────────────────

    /**
     * Put items in another room, or in another person's care.
     *
     * @param array{place_id?:?int, keeper_id?:?int} $to only what is being changed
     * @return int how many really changed
     */
    public function move(Collection $items, array $to, ?string $reason, int $by): int
    {
        $to = array_intersect_key($to, ['place_id' => 1, 'keeper_id' => 1]);
        if (!$to) {
            throw new DeskRefusal(__('Choose the new room, or the new person responsible.'));
        }
        if (!empty($to['place_id']) && !Place::whereKey($to['place_id'])->where('status', true)->exists()) {
            throw new DeskRefusal(__('That room is not in use. Choose another.'));
        }
        if (!empty($to['keeper_id']) && !User::whereKey($to['keeper_id'])->where('status', '1')->exists()) {
            throw new DeskRefusal(__('That member of staff is no longer active. Choose another.'));
        }

        return DB::transaction(function () use ($items, $to, $reason, $by) {
            $changed = 0;
            foreach (Item::whereKey($items->pluck('id'))->orderBy('id')->lockForUpdate()->get() as $item) {
                $changed += $this->relocate($item, $to, $reason, $by) ? 1 : 0;
            }

            return $changed;
        });
    }

    /** One item's change of room or person, written in its history. */
    public function relocate(Item $item, array $to, ?string $reason, int $by): bool
    {
        $place = array_key_exists('place_id', $to) ? ($to['place_id'] ?: null) : $item->place_id;
        $keeper = array_key_exists('keeper_id', $to) ? ($to['keeper_id'] ?: null) : $item->keeper_id;
        if ((int) $place === (int) $item->place_id && (int) $keeper === (int) $item->keeper_id) {
            return false;
        }

        Move::create([
            'equipment_item_id' => $item->id,
            'from_place_id' => $item->place_id, 'to_place_id' => $place,
            'from_keeper_id' => $item->keeper_id, 'to_keeper_id' => $keeper,
            'reason' => trim((string) $reason) ?: null, 'moved_by' => $by,
        ]);
        $item->update(['place_id' => $place, 'keeper_id' => $keeper, 'updated_by' => $by]);
        $this->tellTheAssetRegister($item->fresh(['place', 'keeper']));

        return true;
    }

    /** The accountant's register follows the item, when its entry is for this item alone. */
    protected function tellTheAssetRegister(Item $item): void
    {
        if (!$item->fixed_asset_id || Item::where('fixed_asset_id', $item->fixed_asset_id)->count() !== 1) {
            return;
        }
        FixedAsset::whereKey($item->fixed_asset_id)->where('status', '<>', FixedAsset::STATUS_DISPOSED)->first()?->update([
            'location' => optional($item->place)->name,
            'custodian_id' => optional($item->answersFor())->id,
        ]);
    }

    // ── Repairs ───────────────────────────────────────────────────────────

    public function sendForRepair(Item $item, array $d, int $by): Repair
    {
        return DB::transaction(function () use ($item, $d, $by) {
            $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (Loan::where('equipment_item_id', $item->id)->open()->exists()) {
                throw new DeskRefusal(__(':code is signed out. Check it in at the desk first.', ['code' => $item->code]));
            }
            if ($item->openRepair()->exists()) {
                throw new DeskRefusal(__(':code is already being repaired.', ['code' => $item->code]));
            }
            if (!in_array($item->state, [Item::ACTIVE, Item::MAINTENANCE], true)) {
                throw new DeskRefusal(__(':code is marked ":state", so it cannot be sent for repair.', ['code' => $item->code, 'state' => $item->stateLabel()]));
            }
            $item->update(['state' => Item::MAINTENANCE, 'updated_by' => $by]);

            return Repair::create(['equipment_item_id' => $item->id, 'opened_by' => $by] + $d);
        });
    }

    public function finishRepair(Repair $repair, array $d, int $by): Repair
    {
        return DB::transaction(function () use ($repair, $d, $by) {
            $repair = Repair::whereKey($repair->id)->lockForUpdate()->firstOrFail();
            if ($repair->finished_on) {
                throw new DeskRefusal(__('This repair is already closed.'));
            }
            $repair->update(['closed_by' => $by] + $d);
            Item::withTrashed()->whereKey($repair->equipment_item_id)->first()?->update([
                'state' => $d['outcome'] === Repair::FIXED ? Item::ACTIVE : Item::RETIRED,
                'updated_by' => $by,
            ]);

            return $repair;
        });
    }
}
