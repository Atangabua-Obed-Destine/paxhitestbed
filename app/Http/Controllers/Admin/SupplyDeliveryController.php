<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ItemSupplier;
use App\Models\Supply\Delivery;
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Accounting\SupplierPayables;
use App\Services\Supply\SupplyStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** What suppliers bring, and putting it on their bill. */
class SupplyDeliveryController extends Controller
{
    public function __construct(protected SupplyStore $store)
    {
        $this->middleware('permission:supply-store|supply-approve', ['only' => ['index', 'show']]);
        $this->middleware('permission:supply-store', ['only' => ['create', 'store', 'undo']]);
        $this->middleware('permission:supplier-bill-create', ['only' => ['bill']]);
    }

    public function index()
    {
        return view('admin.equipment.supplies.deliveries.index', [
            'title' => __('Deliveries'),
            'deliveries' => Delivery::with(['supplier', 'place', 'receiver', 'lines.supply', 'bill'])->latest('received_on')->latest('id')->paginate(30),
        ]);
    }

    public function create()
    {
        return view('admin.equipment.supplies.deliveries.create', [
            'title' => __('Receive a delivery'),
            'suppliers' => ItemSupplier::where('status', 1)->orderBy('title')->get(['id', 'title']),
        ] + SupplyController::lineData());
    }

    public function store(Request $request)
    {
        $request->validate([
            'place_id' => 'required|integer', 'supplier_id' => 'nullable|integer', 'received_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'reference' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:250', 'rows' => 'required|array|max:100',
        ], ['place_id.required' => __('Choose the store or room.'), 'received_on.before_or_equal' => __('The day it came cannot be in the future.')]);

        return SupplyController::attempt(
            fn () => $this->store->receive((int) $request->input('place_id'), $request->input('supplier_id') ? (int) $request->input('supplier_id') : null, $request->input('received_on'), $request->input('rows'),
                $request->input('reference'), $request->input('notes'), Auth::guard('web')->id(), $request->input('once')),
            fn ($d) => redirect()->route('admin.equipment.supplies.deliveries.show', $d->id), __('Received. The stock is up to date.'));
    }

    public function show(Delivery $delivery)
    {
        $delivery->load(['supplier', 'place', 'receiver', 'lines.supply', 'bill']);

        return view('admin.equipment.supplies.deliveries.show', [
            'title' => __('Delivery :n', ['n' => $delivery->id]),
            'd' => $delivery,
            'bill' => $delivery->liveBill(),
            'categories' => (new BudgetLineChoices())->categories(SupplierPayables::MAPPING_TYPE)->groupBy('heading_label'),
        ]);
    }

    public function undo(Request $request, Delivery $delivery)
    {
        $request->validate(['reason' => 'required|string|max:250'], ['reason.required' => __('Say why it is cancelled.')]);

        return SupplyController::attempt(fn () => $this->store->undoDelivery($delivery, Auth::guard('web')->id(), $request->input('reason')),
            fn () => redirect()->route('admin.equipment.supplies.deliveries.show', $delivery->id), __('Cancelled. It is out of the stock again.'));
    }

    /** A draft only: the bill page opens with its own review, and posts when somebody approves it there. */
    public function bill(Request $request, Delivery $delivery)
    {
        $request->validate(['categories' => 'required|array', 'categories.*' => 'nullable|integer']);

        return SupplyController::attempt(fn () => $this->store->prepareBill($delivery, $request->input('categories'), Auth::guard('web')->id()),
            fn ($bill) => redirect()->route('admin.supplier-bill.show', $bill->id), __('The bill is ready as a draft. Check it; nothing is in the accounts until it is approved.'));
    }
}
