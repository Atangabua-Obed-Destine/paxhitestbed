<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Item;
use App\Models\Equipment\Repair;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\PropertyRegister;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Items away for repair, and how each repair ended. */
class PropertyRepairController extends Controller
{
    public function __construct(protected PropertyRegister $register)
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage', ['only' => ['index']]);
        $this->middleware('permission:equipment-manage', ['except' => ['index']]);
    }

    public function index()
    {
        return view('admin.equipment.repairs.index', [
            'title' => __('Repairs'),
            'open' => Repair::with('item.place', 'opener')->open()->orderBy('sent_on')->get(),
            'closed' => Repair::with('item', 'closer')->whereNotNull('finished_on')->orderByDesc('finished_on')->orderByDesc('id')->limit(100)->get(),
            // Marked "being repaired" on the item itself, with no repair written down.
            'unwritten' => Item::where('state', Item::MAINTENANCE)->whereDoesntHave('openRepair')->orderBy('code')->get(),
        ]);
    }

    public function create(Request $request)
    {
        return view('admin.equipment.repairs.create', [
            'title' => __('Send for repair'),
            'items' => Item::held()->whereDoesntHave('openRepair')->whereDoesntHave('openLoan')->orderBy('code')->get(['id', 'code', 'name']),
            'chosen' => (int) $request->input('item'),
        ]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'item_id' => 'required|integer|exists:equipment_items,id',
            'problem' => 'required|string|max:500',
            'sent_to' => 'nullable|string|max:150',
            'sent_on' => 'required|date|before_or_equal:today',
            'expected_on' => 'nullable|date|after_or_equal:sent_on',
        ], [
            'item_id.required' => __('Choose the item.'),
            'problem.required' => __('Say what is wrong with it.'),
            'sent_on.before_or_equal' => __('The day it went cannot be in the future.'),
            'expected_on.after_or_equal' => __('It cannot be expected back before it goes.'),
        ]);
        $item = Item::findOrFail($d['item_id']);
        try {
            $this->register->sendForRepair($item, collect($d)->except('item_id')->all(), Auth::guard('web')->id());
        } catch (DeskRefusal $e) {
            return back()->withInput()->withErrors(['item_id' => $e->getMessage()]);
        }
        Flasher::addSuccess(__(':code is marked as being repaired. It cannot be lent until it is back.', ['code' => $item->code]), __('msg_success'));

        return redirect()->route('admin.equipment.repairs.index');
    }

    public function finish(Request $request, Repair $repair)
    {
        $d = $request->validateWithBag('repair' . $repair->id, [
            'outcome' => ['required', Rule::in([Repair::FIXED, Repair::BEYOND_REPAIR])],
            'finished_on' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:' . $repair->sent_on->toDateString()],
            'cost' => 'nullable|numeric|min:0|max:999999999',
            'result_note' => 'nullable|string|max:500',
        ], [
            'finished_on.after_or_equal' => __('It cannot be back before :day, the day it went.', ['day' => $repair->sent_on->format('d/m/Y')]),
            'finished_on.before_or_equal' => __('The day it came back cannot be in the future.'),
        ]);
        try {
            $this->register->finishRepair($repair, $d, Auth::guard('web')->id());
        } catch (DeskRefusal $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return back();
        }
        Flasher::addSuccess($d['outcome'] === Repair::FIXED
            ? __(':code is back in use.', ['code' => $repair->item->code])
            : __(':code is out of service. If it is in the asset register, tell the accountant so it can be written off.', ['code' => $repair->item->code]), __('msg_success'));

        return redirect()->route('admin.equipment.repairs.index');
    }
}
