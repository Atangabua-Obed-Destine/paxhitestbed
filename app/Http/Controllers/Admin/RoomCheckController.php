<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Check;
use App\Models\Equipment\CheckLine;
use App\Models\Equipment\Item;
use App\Models\Equipment\Place;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\RoomChecks;
use App\Services\Equipment\ScanResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Checking a room against its list by scanning the stickers. */
class RoomCheckController extends Controller
{
    public function __construct(protected RoomChecks $checks)
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage', ['only' => ['index', 'show']]);
        $this->middleware('permission:equipment-desk|equipment-manage', ['only' => ['store', 'scan', 'tick', 'condition', 'handIn', 'destroy']]);
        $this->middleware('permission:equipment-manage', ['only' => ['decide']]);
    }

    public function index()
    {
        return view('admin.equipment.checks.index', [
            'title' => __('Check the rooms'),
            'checks' => Check::with(['place', 'counter', 'decider'])->withCount(['lines', 'lines as missing_count' => fn ($q) => $q->where('result', CheckLine::MISSING), 'lines as extra_count' => fn ($q) => $q->where('result', CheckLine::EXTRA)])
                ->latest('id')->paginate(30),
            'rooms' => self::rooms(),
        ]);
    }

    /** Rooms in use with what they hold and when they were last checked, the longest ago first. */
    public static function rooms()
    {
        $last = Check::where('state', Check::APPROVED)->groupBy('place_id')->selectRaw('place_id, max(created_at) as at')->pluck('at', 'place_id');

        return Place::where('status', true)->with('keeper')->withCount(['items' => fn ($q) => $q->held()])->get()
            ->each(fn ($p) => $p->last_check = isset($last[$p->id]) ? \Carbon\Carbon::parse($last[$p->id]) : null)
            ->sortBy(fn ($p) => [$p->items_count ? 0 : 1, $p->last_check?->timestamp ?? 0, mb_strtolower($p->name)])->values();
    }

    public function store(Request $request)
    {
        $request->validate(['place_id' => 'required|integer'], ['place_id.required' => __('Choose the room.')]);

        return SupplyController::attempt(fn () => $this->checks->start((int) $request->input('place_id'), Auth::guard('web')->id()),
            fn ($c) => redirect()->route('admin.equipment.checks.show', $c->id), __('The check is open. Scan everything you see in the room.'));
    }

    public function show(Check $check)
    {
        $lines = $check->lines()->with(['item.place', 'seer'])->get()->sortBy(fn ($l) => mb_strtolower($l->item->category . '|' . $l->item->code))->values();
        $me = Auth::guard('web')->user();

        return view('admin.equipment.checks.show', [
            'title' => __('Check of :room', ['room' => $check->place?->name]),
            'check' => $check->load(['place', 'counter', 'decider']),
            'lines' => $lines,
            'where' => $check->state === Check::COUNTING ? $this->checks->whereabouts($check, $lines) : [],
            'writing' => $check->state === Check::COUNTING && $me->canAny(['equipment-desk', 'equipment-manage']),
            'mayDecide' => $check->state === Check::WAITING && RoomChecks::mayDecide($me, $check),
        ]);
    }

    public function scan(Request $request, Check $check)
    {
        $hit = app(ScanResolver::class)->resolve($request->input('code'), ScanResolver::EQUIPMENT);
        $item = $hit['item'] ?? null;
        // An item taken off the list whose sticker is still on something in the room.
        $item ??= Item::withTrashed()->where('code', Item::normaliseCode($request->input('code')))->first();
        if (!$item) {
            return response()->json(['ok' => false, 'message' => $hit ? __('That is an ID card. Scan the sticker on an item.') : __('No item carries this code. Put it aside and write it in the note.')], 404);
        }

        return $this->json(fn () => $this->card($check, $this->checks->see($check, $item, Auth::guard('web')->id())));
    }

    /** Seen or not, by hand: for a sticker that does not scan, or a wrong tick. */
    public function tick(Request $request, Check $check, CheckLine $line)
    {
        abort_unless((int) $line->equipment_check_id === (int) $check->id, 404);

        return $this->json(function () use ($request, $check, $line) {
            if ($request->boolean('seen')) {
                return $this->card($check, $this->checks->see($check, $line->item, Auth::guard('web')->id()));
            }
            $this->checks->unsee($check, $line);

            return $line->listed ? $this->card($check, $line->fresh()) : ['id' => $line->id, 'gone' => true];
        });
    }

    public function condition(Request $request, Check $check, CheckLine $line)
    {
        abort_unless((int) $line->equipment_check_id === (int) $check->id, 404);
        $request->validate(['condition' => ['required', Rule::in(Item::CONDITIONS)]]);

        return $this->json(function () use ($request, $check, $line) {
            $this->checks->condition($check, $line, $request->input('condition'));

            return $this->card($check, $line->fresh());
        });
    }

    protected function json(callable $do)
    {
        try {
            return response()->json(['ok' => true, 'line' => $do()]);
        } catch (DeskRefusal $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    protected function card(Check $check, CheckLine $line): array
    {
        $line->load('item.place');
        $where = $this->checks->whereabouts($check, collect([$line]))[$line->equipment_item_id] ?? null;

        return ['id' => $line->id, 'code' => $line->item->code, 'name' => $line->item->name, 'kind' => $line->item->category, 'listed' => $line->listed,
            'seen' => (bool) $line->seen_at, 'condition' => $line->condition ?: $line->item->condition, 'where' => $where[1] ?? null];
    }

    public function handIn(Request $request, Check $check)
    {
        $request->validate(['note' => 'nullable|string|max:250']);

        return SupplyController::attempt(fn () => $this->checks->handIn($check, $request->input('note')),
            fn () => redirect()->route('admin.equipment.checks.show', $check->id), __('Handed in. The property list changes when somebody approves it.'));
    }

    public function destroy(Check $check)
    {
        return SupplyController::attempt(fn () => $this->checks->drop($check), fn () => redirect()->route('admin.equipment.checks.index'), __('The check was dropped. Nothing changed.'));
    }

    public function decide(Request $request, Check $check)
    {
        $yes = $request->input('answer') === 'yes';
        $request->validate([
            'answer' => 'required|in:yes,no',
            'actions' => 'nullable|array',
            'actions.*' => 'in:lost,looking,moved,left',
            'note' => ($yes ? 'nullable' : 'required') . '|string|max:250',
        ], ['note.required' => __('Say why, so the person knows.')]);

        return SupplyController::attempt(fn () => $this->checks->decide($check, Auth::guard('web')->user(), $yes, (array) $request->input('actions'), $request->input('note')),
            fn () => redirect()->route('admin.equipment.checks.show', $check->id), $yes ? __('Approved. The property list is up to date.') : __('Refused. The property list did not change.'));
    }
}
