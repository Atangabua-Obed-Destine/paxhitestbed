<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Item;
use App\Models\Equipment\Place;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\PropertyRegister;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Moving items to another room, or into another person's care. */
class PropertyMoveController extends Controller
{
    public function __construct(protected PropertyRegister $register)
    {
        $this->middleware('permission:equipment-manage');
    }

    public function create(Request $request)
    {
        $items = $this->chosen($request);
        if ($items->isEmpty()) {
            Flasher::addInfo(__('Tick the items to move in the list, then press "Move".'), __('Move items'));

            return redirect()->route('admin.equipment.items.index');
        }

        return view('admin.equipment.move', [
            'title' => trans_choice('Move :count item|Move :count items', $items->count(), ['count' => $items->count()]),
            'items' => $items,
            'places' => Place::where('status', true)->orderBy('name')->get(),
            'staff' => PropertyPlaceController::staff(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
            'place_id' => 'nullable|integer',
            'keeper' => 'nullable|string|max:20',
            'reason' => 'nullable|string|max:250',
        ]);
        $to = [];
        if ($request->filled('place_id')) {
            $to['place_id'] = (int) $request->input('place_id');
        }
        // "none" hands the item back to whoever looks after its room.
        if ($request->filled('keeper')) {
            $to['keeper_id'] = $request->input('keeper') === 'none' ? null : (int) $request->input('keeper');
        }

        try {
            $n = $this->register->move($this->chosen($request), $to, $request->input('reason'), Auth::guard('web')->id());
        } catch (DeskRefusal $e) {
            return back()->withInput()->withErrors(['place_id' => $e->getMessage()]);
        }
        $n ? Flasher::addSuccess(trans_choice(':count item moved. The move is in its history.|:count items moved. Each move is in the item\'s history.', $n, ['count' => $n]), __('msg_success'))
            : Flasher::addInfo(__('Nothing changed: they were already there.'), __('Move items'));

        return isset($to['place_id'])
            ? redirect()->route('admin.equipment.places.show', $to['place_id'])
            : redirect()->route('admin.equipment.items.index');
    }

    protected function chosen(Request $request)
    {
        $ids = collect(explode(',', (string) $request->input('ids')))->map(fn ($v) => (int) $v)->filter()->unique()->take(2000)->all();

        return Item::with(['place', 'keeper', 'openLoan'])->held()->whereIn('id', $ids)->orderBy('code')->get();
    }
}
