<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClassRoom;
use App\Models\Equipment\Check;
use App\Models\Equipment\Item;
use App\Models\Equipment\Move;
use App\Models\Equipment\Place;
use App\User;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Labs, classrooms, offices and stores, and what is kept in each. */
class PropertyPlaceController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage', ['only' => ['index', 'show', 'sheet']]);
        $this->middleware('permission:equipment-manage', ['except' => ['index', 'show', 'sheet']]);
    }

    public function index()
    {
        $places = Place::with('keeper')->withCount(['items' => fn ($q) => $q->held()])->orderByDesc('status')->orderBy('name')->get();
        $names = $places->map(fn ($p) => mb_strtolower($p->name));

        return view('admin.equipment.places.index', [
            'title' => __('Rooms and labs'),
            'places' => $places,
            'kinds' => Place::kindLabels(),
            'staff' => self::staff(),
            'classrooms' => ClassRoom::where('status', 1)->orderBy('title')->get(['id', 'title'])
                ->reject(fn ($r) => $places->contains('class_room_id', $r->id) || $names->contains(mb_strtolower($r->title)))->values(),
        ]);
    }

    public function show(Place $place)
    {
        return view('admin.equipment.places.show', [
            'title' => $place->name,
            'place' => $place->load('keeper'),
            'checked' => Check::where('place_id', $place->id)->where('state', Check::APPROVED)->latest('id')->first(),
            'checking' => Check::where('place_id', $place->id)->whereIn('state', [Check::COUNTING, Check::WAITING])->first(),
            'supplies' => auth('web')->user()->canAny(['supply-view', 'supply-store', 'supply-approve']) ? $place->supplies()->there()->with('supply')->get()->groupBy('supply_item_id')->sortBy(fn ($g) => mb_strtolower($g->first()->supply->name)) : collect(),
            'items' => $place->items()->with(['keeper', 'openLoan', 'openRepair'])->orderBy('category')->orderBy('code')->get(),
        ]);
    }

    /** The room's list on paper, to hang behind the door and to sign for. */
    public function sheet(Place $place)
    {
        $items = $place->items()->held()->with('keeper')->orderBy('category')->orderBy('code')->get();

        return view('admin.equipment.places.sheet', [
            'title' => __('Items in :room', ['room' => $place->name]),
            'place' => $place->load('keeper'),
            'items' => $items,
            'kinds' => $items->groupBy(fn (Item $i) => $i->category ?: __('Other'))->map->count(),
        ]);
    }

    public function store(Request $request)
    {
        $place = Place::create($this->validated($request) + ['status' => true]);
        Flasher::addSuccess(__(':room added.', ['room' => $place->name]), __('msg_success'));

        return redirect()->route('admin.equipment.places.index');
    }

    public function edit(Place $place)
    {
        return view('admin.equipment.places.edit', [
            'title' => __('Change :room', ['room' => $place->name]),
            'place' => $place->loadCount('items'),
            'kinds' => Place::kindLabels(),
            'staff' => self::staff($place->keeper_id),
        ]);
    }

    public function update(Request $request, Place $place)
    {
        $data = $this->validated($request, $place) + ['status' => $request->boolean('status')];
        if (!$data['status'] && ($n = $place->items()->held()->count())) {
            return back()->withInput()->withErrors(['status' => trans_choice('Move its :count item to another room first.|Move its :count items to another room first.', $n, ['count' => $n])]);
        }
        if (!$data['status'] && $place->supplies()->there()->exists()) {
            return back()->withInput()->withErrors(['status' => __('Move its supplies to another room first.')]);
        }
        $place->update($data);
        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->route('admin.equipment.places.show', $place->id);
    }

    public function destroy(Place $place)
    {
        $used = $place->items()->withTrashed()->exists()
            || Move::where('from_place_id', $place->id)->orWhere('to_place_id', $place->id)->exists()
            || \App\Models\Supply\Movement::where('place_id', $place->id)->exists() || \App\Models\Supply\Count::where('place_id', $place->id)->exists()
            || Check::where('place_id', $place->id)->exists();
        if ($used) {
            Flasher::addError(__(':room is in the history of some items, so it cannot be removed. Mark it as not in use instead.', ['room' => $place->name]), __('msg_error'));

            return back();
        }
        $place->delete();
        Flasher::addSuccess(__(':room removed.', ['room' => $place->name]), __('msg_success'));

        return redirect()->route('admin.equipment.places.index');
    }

    /** Take over the classrooms the timetable already knows, the ones ticked. */
    public function fromClassrooms(Request $request)
    {
        $request->validate(['rooms' => 'required|array', 'rooms.*' => 'integer'], ['rooms.required' => __('Tick at least one classroom.')]);
        $added = 0;
        foreach (ClassRoom::whereIn('id', $request->input('rooms'))->get() as $room) {
            $place = Place::firstOrCreate(['name' => mb_substr($room->title, 0, 120)], [
                'kind' => preg_match('/\blab/i', $room->title . ' ' . $room->type) ? 'lab' : 'classroom', 'class_room_id' => $room->id, 'status' => true,
            ]);
            $added += $place->wasRecentlyCreated ? 1 : 0;
        }
        Flasher::addSuccess(trans_choice(':count room added.|:count rooms added.', $added, ['count' => $added]), __('msg_success'));

        return redirect()->route('admin.equipment.places.index');
    }

    /** Active staff for a dropdown, with whoever is already chosen. */
    public static function staff(?int $keep = null)
    {
        return User::where(fn ($q) => $q->where('status', '1')->when($keep, fn ($w) => $w->orWhere('id', $keep)))
            ->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'staff_id']);
    }

    protected function validated(Request $request, ?Place $place = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('equipment_places', 'name')->ignore($place?->id)],
            'kind' => ['required', Rule::in(Place::KINDS)],
            'keeper_id' => 'nullable|integer|exists:users,id',
            'notes' => 'nullable|string|max:500',
        ], ['name.unique' => __('There is already a room with this name.')]);

        return ['name' => $data['name'], 'kind' => $data['kind'], 'keeper_id' => $data['keeper_id'] ?? null, 'notes' => $data['notes'] ?? null];
    }
}
