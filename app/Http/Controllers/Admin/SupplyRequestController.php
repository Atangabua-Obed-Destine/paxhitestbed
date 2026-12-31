<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Supply\Ask;
use App\Models\Supply\Movement;
use App\Services\Supply\SupplyStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Asking for supplies, answering, and handing over what was approved. */
class SupplyRequestController extends Controller
{
    /** Those who see everybody's requests, not only their own. */
    public const ALL = ['supply-view', 'supply-store', 'supply-approve'];

    public function __construct(protected SupplyStore $store)
    {
        $this->middleware('permission:supply-request|supply-view|supply-store|supply-approve', ['only' => ['index', 'show']]);
        $this->middleware('permission:supply-request|supply-store|supply-approve', ['only' => ['create', 'store', 'cancel']]);
        $this->middleware('permission:supply-approve', ['only' => ['approve', 'refuse']]);
        $this->middleware('permission:supply-store', ['only' => ['give', 'close']]);
    }

    public function index(Request $request)
    {
        $me = Auth::guard('web')->user();
        $all = $me->canAny(self::ALL);
        $mine = !$all || $request->boolean('mine');
        $scope = fn () => Ask::query()->when($mine, fn ($q) => $q->where('asked_by', $me->id));
        $state = array_key_exists((string) $request->input('state'), Ask::stateLabels()) ? $request->input('state') : null;

        return view('admin.equipment.supplies.requests.index', [
            'title' => __('Requests for supplies'),
            'asks' => $scope()->with(['asker', 'department', 'lines.supply'])->when($state, fn ($q) => $q->where('state', $state))
                // What needs somebody comes first.
                ->orderByRaw("field(state, 'approved', 'waiting') desc")->latest('id')->paginate(30)->withQueryString(),
            'n' => $scope()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state'),
            'all' => $all, 'mine' => $mine, 'state' => $state,
        ]);
    }

    public function create()
    {
        return view('admin.equipment.supplies.requests.create', [
            'title' => __('Ask for supplies'),
            'departments' => Department::where('status', 1)->orderBy('title')->get(['id', 'title']),
            'me' => Auth::guard('web')->user(),
        ] + SupplyController::lineData());
    }

    public function store(Request $request)
    {
        $request->validate([
            'purpose' => 'required|string|max:250', 'department_id' => 'nullable|integer|exists:departments,id',
            'needed_on' => 'nullable|date_format:Y-m-d|after_or_equal:today', 'rows' => 'required|array|max:100',
        ], ['purpose.required' => __('Say what it is for.'), 'needed_on.after_or_equal' => __('The day you need it has already passed.')]);

        return SupplyController::attempt(fn () => $this->store->ask(Auth::guard('web')->user(), $request->input('rows'), $request->input('purpose'), $request->input('department_id') ? (int) $request->input('department_id') : null, $request->input('needed_on'), $request->input('once')),
            fn ($ask) => redirect()->route('admin.equipment.supplies.requests.show', $ask->id), __('Your request was sent. You see here when it is answered.'));
    }

    public function show(Ask $ask)
    {
        $me = Auth::guard('web')->user();
        abort_unless((int) $ask->asked_by === (int) $me->id || $me->canAny(self::ALL), 403);

        return view('admin.equipment.supplies.requests.show', [
            'title' => __('Request :n', ['n' => $ask->id]),
            'ask' => $ask->load(['asker', 'department', 'decider', 'lines.supply']),
            'given' => Movement::where('kind', 'issue')->where('source_id', $ask->id)->with(['supply', 'place', 'doer'])->orderBy('id')->get()->groupBy('slip'),
            'mayDecide' => $ask->state === Ask::WAITING && SupplyStore::mayDecide($me, $ask->asked_by),
            'own' => (int) $ask->asked_by === (int) $me->id,
        ] + SupplyController::lineData());
    }

    public function approve(Request $request, Ask $ask)
    {
        $request->validate(['approved' => 'nullable|array', 'note' => 'nullable|string|max:250']);

        return SupplyController::attempt(fn () => $this->store->approve($ask, Auth::guard('web')->user(), (array) $request->input('approved'), $request->input('note')),
            fn () => redirect()->route('admin.equipment.supplies.requests.show', $ask->id), __('Approved. The store can now give it.'));
    }

    public function refuse(Request $request, Ask $ask)
    {
        $request->validate(['note' => 'required|string|max:250'], ['note.required' => __('Say why, so the person knows.')]);

        return SupplyController::attempt(fn () => $this->store->refuse($ask, Auth::guard('web')->user(), $request->input('note')),
            fn () => redirect()->route('admin.equipment.supplies.requests.show', $ask->id), __('Refused. The person sees your reason.'));
    }

    public function give(Request $request, Ask $ask)
    {
        $request->validate(['place_id' => 'required|integer', 'give' => 'required|array', 'collected_by' => 'nullable|string|max:150'], ['place_id.required' => __('Choose the store or room.')]);

        return SupplyController::attempt(fn () => $this->store->giveFor($ask, (int) $request->input('place_id'), $request->input('give'), $request->input('collected_by'), $request->input('once')),
            fn ($slip) => redirect()->route('admin.equipment.supplies.slip', $slip), __('Given out. The stock is up to date.'));
    }

    public function close(Ask $ask)
    {
        return SupplyController::attempt(fn () => $this->store->close($ask), fn () => redirect()->route('admin.equipment.supplies.requests.show', $ask->id), __('Closed. The rest will not be given.'));
    }

    public function cancel(Ask $ask)
    {
        return SupplyController::attempt(fn () => $this->store->cancel($ask, Auth::guard('web')->user()), fn () => redirect()->route('admin.equipment.supplies.requests.show', $ask->id), __('Your request was cancelled.'));
    }
}
