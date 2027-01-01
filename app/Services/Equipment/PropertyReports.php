<?php

namespace App\Services\Equipment;

use App\Http\Controllers\Admin\RoomCheckController;
use App\Models\Department;
use App\Models\Equipment\CheckLine;
use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Repair;
use App\Models\Supply\Movement;
use App\Models\Supply\Supply;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Each report is a list of tables: title, a sentence, headings, rows, and the
 * totals line. The page and the Excel files both read the same tables. Numbers
 * stay numbers; what an item cost is only there for those who manage property.
 */
class PropertyReports
{
    public function property(Carbon $from, Carbon $to, User $me): array
    {
        $money = $me->can('equipment-manage');
        $sum = fn (string $state) => "sum(state = '$state')";
        $cols = implode(', ', [$sum('active') . ' as used', $sum('maintenance') . ' as repair', $sum('lost') . ' as lost', $sum('retired') . ' as gone',
            "sum(case when state in ('active','maintenance') then coalesce(cost,0) else 0 end) as worth", "sum(state in ('active','maintenance') and cost is null) as no_cost"]);

        $rows = Item::selectRaw("coalesce(nullif(trim(category),''), '') as k, $cols")->groupBy('k')->orderBy('k')->get();
        $kinds = $rows->map(fn ($r) => array_merge([$r->k ?: __('No kind written'), (int) $r->used, (int) $r->repair, (int) $r->lost, (int) $r->gone], $money ? [(int) round($r->worth)] : []))->all();
        $noCost = (int) $rows->sum('no_cost');

        $byRoom = Item::held()->groupBy('place_id')->selectRaw('place_id, count(*) n, sum(coalesce(cost,0)) worth')->get()->keyBy('place_id');
        $rooms = RoomCheckController::rooms()->sortBy(fn ($p) => mb_strtolower($p->name))->map(fn ($p) => array_merge(
            [$p->name, $p->kindLabel(), optional($p->keeper)->name ?? __('Nobody yet'), (int) $p->items_count],
            $money ? [(int) round($byRoom->get($p->id)->worth ?? 0)] : [],
            [$p->last_check ? $p->last_check->format('d/m/Y') : __('Never')]
        ))->values()->all();
        // Items without a room, or in a room no longer in use, so the two tables agree.
        $inRooms = array_sum(array_column($rooms, 3));
        $all = (int) $byRoom->sum('n');
        if ($all > $inRooms) {
            $worth = (int) round($byRoom->sum('worth')) - ($money ? array_sum(array_column($rooms, 4)) : 0);
            $rooms[] = array_merge([__('No room yet'), '', '', $all - $inRooms], $money ? [$worth] : [], ['']);
        }

        return [
            $this->table('property-by-kind', __('By kind'), $money && $noCost ? trans_choice('Cost is what was paid, as written on the items. :count item has no cost written.|Cost is what was paid, as written on the items. :count items have no cost written.', $noCost, ['count' => $noCost]) : ($money ? __('Cost is what was paid, as written on the items.') : ''),
                array_merge([__('Kind'), __('In use'), __('Being repaired'), __('Lost'), __('Out of service')], $money ? [__('Cost, FCFA')] : []), $kinds),
            $this->table('property-by-room', __('By room'), __('What each room should hold today, and when it was last checked.'),
                array_merge([__('Room'), __('Sort'), __('Looked after by'), __('Items')], $money ? [__('Cost, FCFA')] : [], [__('Last checked')]), $rooms),
        ];
    }

    public function events(Carbon $from, Carbon $to, User $me): array
    {
        $money = $me->can('equipment-manage');
        $desk = app(LoanDesk::class);
        $lost = [];
        // Lost by a borrower.
        foreach (Loan::with('item')->where('status', Loan::LOST)->whereBetween('lost_at', [$from, $to])->orderBy('lost_at')->get() as $l) {
            $pay = $l->charge_amount === null ? ($l->follow_up_note ?: __('Not decided yet')) : ($l->charge_sale_id ? __('Paid: :n FCFA', ['n' => number_format($l->charge_amount)]) : __('To pay: :n FCFA', ['n' => number_format($l->charge_amount)]));
            $lost[] = array_merge([$l->lost_at->format('d/m/Y'), $l->item->code, $l->item->name, $desk->describe($l->borrower())['name'], $pay], $money ? [(int) round((float) $l->item->cost)] : []);
        }
        // Found missing by a room check.
        foreach (CheckLine::with('item', 'check.place')->where('action', 'lost')->whereHas('check', fn ($q) => $q->whereBetween('decided_at', [$from, $to]))->get() as $c) {
            $lost[] = array_merge([$c->check->decided_at->format('d/m/Y'), $c->item->code, $c->item->name, __('Missing in :room', ['room' => $c->check->place?->name]), $c->item->state === Item::LOST ? '' : __('Found again')], $money ? [(int) round((float) $c->item->cost)] : []);
        }

        $repairs = Repair::with('item')->where(fn ($q) => $q->whereBetween('sent_on', [$from->toDateString(), $to->toDateString()])->orWhereBetween('finished_on', [$from->toDateString(), $to->toDateString()]))->orderBy('sent_on')->get()
            ->map(fn ($r) => array_merge([$r->sent_on->format('d/m/Y'), optional($r->item)->code, optional($r->item)->name, $r->problem, $r->finished_on ? ($r->outcome === Repair::FIXED ? __('Fixed') : __('Could not be repaired')) : __('Not back yet')], $money ? [(int) round((float) $r->cost)] : []))->all();

        $lent = Loan::whereBetween('lent_at', [$from, $to])->groupBy('equipment_item_id')
            ->selectRaw('equipment_item_id, count(*) n, sum(coalesce(returned_at, now()) > due_at) late, sum(return_condition in (?, ?)) bad', [Loan::DAMAGED, Loan::MISSING])
            ->orderByDesc('n')->with('item')->get()
            ->map(fn ($l) => [$l->item->code, $l->item->name, (int) $l->n, (int) $l->late, (int) $l->bad])->all();

        return [
            $this->table('lost-items', __('Lost'), '', array_merge([__('Date'), __('Code'), __('Item'), __('By whom or where'), __('What happened')], $money ? [__('Cost, FCFA')] : []), $lost),
            $this->table('repairs', __('Repairs'), '', array_merge([__('Sent on'), __('Code'), __('Item'), __('Problem'), __('Result')], $money ? [__('Paid for it, FCFA')] : []), $repairs),
            $this->table('lending', __('Lent'), __('The items asked for most come first: these may be worth buying more of.'), [__('Code'), __('Item'), __('Times lent'), __('Back late'), __('Damaged or incomplete')], $lent),
        ];
    }

    /** What was given out less what was brought back. An issue to a member of staff counts for their department. */
    public function supplies(Carbon $from, Carbon $to, User $me): array
    {
        $prices = $me->canAny(['supply-store', 'supply-approve']);
        $moves = Movement::whereIn('kind', ['issue', 'issue_back'])->whereBetween('created_at', [$from, $to])
            ->groupBy('supply_item_id', 'to_type', 'to_id')->selectRaw('supply_item_id, to_type, to_id, -sum(`change`) as n')->get();
        $supplies = Supply::whereKey($moves->pluck('supply_item_id')->unique())->get()->keyBy('id');
        $of = DB::table('users')->whereIn('id', $moves->where('to_type', 'staff')->pluck('to_id'))->pluck('department_id', 'id');
        $departments = Department::pluck('title', 'id');

        $sum = [];
        foreach ($moves as $m) {
            $who = match ($m->to_type) {
                'department' => $departments[$m->to_id] ?? __('No department'),
                'staff' => $departments[$of[$m->to_id] ?? 0] ?? __('Staff without a department'),
                'student' => __('Students'),
                default => __('Others'),
            };
            $sum[$who][$m->supply_item_id] = ($sum[$who][$m->supply_item_id] ?? 0) + (float) $m->n;
        }
        ksort($sum, SORT_NATURAL | SORT_FLAG_CASE);
        $lines = $totals = [];
        foreach ($sum as $who => $things) {
            $worth = 0;
            $many = 0;
            foreach (collect($things)->sortBy(fn ($n, $id) => mb_strtolower($supplies[$id]->name)) as $id => $n) {
                if (abs($n) < 0.005) {
                    continue;
                }
                $s = $supplies[$id];
                $cost = (int) round($n * (float) $s->last_cost);
                $worth += $cost;
                $many++;
                $lines[] = array_merge([$who, $s->name, round($n, 2), $s->unit], $prices ? [$cost] : []);
            }
            $many && $totals[] = array_merge([$who, $many], $prices ? [$worth] : []);
        }
        $note = __('Given out less what was brought back. What a member of staff took counts for their department.');

        return [
            $this->table('supplies-by-department', __('By department'), $note . ($prices ? ' ' . __('The cost uses the last price paid for each supply.') : ''),
                array_merge([__('Department'), __('Different supplies')], $prices ? [__('Cost, FCFA')] : []), $totals, [1]),
            $this->table('supplies-used', __('What each department used'), '',
                array_merge([__('Department'), __('Supply'), __('Quantity'), __('Counted in')], $prices ? [__('Cost, FCFA')] : []), $lines, [2]),
        ];
    }

    /** @param int[] $noTotal columns with numbers that make no sense added together */
    protected function table(string $file, string $title, string $note, array $head, array $rows, array $noTotal = []): array
    {
        $total = [];
        foreach ($head as $c => $h) {
            $column = array_column($rows, $c);
            $number = $column && count(array_filter($column, fn ($v) => is_int($v) || is_float($v))) === count($column);
            $total[$c] = $number && !in_array($c, $noTotal, true) ? array_sum($column) : null;
        }

        return compact('file', 'title', 'note', 'head', 'rows', 'total');
    }
}
