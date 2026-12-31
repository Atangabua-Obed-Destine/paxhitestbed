<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Place;
use App\Models\Supply\Count;
use App\Models\Supply\Supply;
use App\Services\Supply\SupplyStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Counting the shelves. The stock changes only when somebody else has approved the count. */
class SupplyCountController extends Controller
{
    public function __construct(protected SupplyStore $store)
    {
        $this->middleware('permission:supply-store|supply-approve', ['only' => ['index', 'show', 'sheet']]);
        $this->middleware('permission:supply-store', ['only' => ['store', 'update', 'destroy']]);
        $this->middleware('permission:supply-approve', ['only' => ['decide']]);
    }

    public function index()
    {
        return view('admin.equipment.supplies.counts.index', [
            'title' => __('Count the stock'),
            'counts' => Count::with(['place', 'counter', 'decider'])->withCount('lines')->latest('id')->paginate(30),
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['place_id' => 'required|integer'], ['place_id.required' => __('Choose the store or room.')]);

        return SupplyController::attempt(fn () => $this->store->startCount((int) $request->input('place_id'), Auth::guard('web')->id()),
            fn ($c) => redirect()->route('admin.equipment.supplies.counts.show', $c->id), __('The count is open. Write what you see on the shelves.'));
    }

    public function show(Count $count)
    {
        return view('admin.equipment.supplies.counts.show', [
            'title' => __('Count of :place', ['place' => $count->place?->name]),
            'count' => $count->load(['place', 'counter', 'decider']),
            'lines' => $this->sorted($count),
            'mayDecide' => $count->state === Count::WAITING && SupplyStore::mayDecide(Auth::guard('web')->user(), $count->counted_by),
            'supplies' => Supply::where('status', true)->orderBy('name')->get(['id', 'name', 'unit', 'expires', 'last_cost']),
        ]);
    }

    /** The list on paper, to walk along the shelves with. It does not say what the system has. */
    public function sheet(Count $count)
    {
        return view('admin.equipment.supplies.counts.sheet', ['title' => __('Count of :place', ['place' => $count->place?->name]), 'count' => $count->load('place'), 'lines' => $this->sorted($count)]);
    }

    protected function sorted(Count $count)
    {
        return $count->lines()->with('supply')->get()->sortBy(fn ($l) => mb_strtolower($l->supply->kind . '|' . $l->supply->name . '|' . $l->lot))->values();
    }

    public function update(Request $request, Count $count)
    {
        $request->validate(['lines' => 'nullable|array', 'rows' => 'nullable|array|max:100', 'note' => 'nullable|string|max:250']);
        $send = $request->input('do') === 'send';

        return SupplyController::attempt(fn () => DB::transaction(function () use ($request, $count, $send) {
            $this->store->saveCount($count, (array) $request->input('lines'), (array) $request->input('rows'), $request->input('note'));
            if ($send) {
                $this->store->handIn($count);
            }
        }), fn () => redirect()->route('admin.equipment.supplies.counts.show', $count->id), $send ? __('Handed in. The stock changes when somebody approves it.') : __('Saved. You can go on later.'));
    }

    public function destroy(Count $count)
    {
        return SupplyController::attempt(fn () => $this->store->dropCount($count), fn () => redirect()->route('admin.equipment.supplies.counts.index'), __('The count was dropped. Nothing changed.'));
    }

    public function decide(Request $request, Count $count)
    {
        $yes = $request->input('answer') === 'yes';
        $request->validate(['answer' => 'required|in:yes,no', 'note' => ($yes ? 'nullable' : 'required') . '|string|max:250'], ['note.required' => __('Say why, so the person knows.')]);

        return SupplyController::attempt(fn () => $this->store->decideCount($count, Auth::guard('web')->user(), $yes, $request->input('note')),
            fn () => redirect()->route('admin.equipment.supplies.counts.show', $count->id), $yes ? __('Approved. The stock now agrees with the shelves.') : __('Refused. The stock did not change.'));
    }
}
