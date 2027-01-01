<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Place;
use App\Models\PaymentAccount;
use App\Models\Shop\Till;
use App\Models\Supply\Supply;
use App\Services\Equipment\DeskRefusal;
use App\Services\Shop\Shop;
use App\Support\PaymentMethod;
use App\User;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Opening and closing a till, and receiving its money into the accounts. */
class ShopTillController extends Controller
{
    public function __construct(protected Shop $shop)
    {
        $this->middleware('permission:shop-sell', ['only' => ['openForm', 'open', 'closeForm', 'close']]);
        $this->middleware('permission:shop-sell|shop-manage|shop-cash', ['only' => ['index', 'show']]);
        $this->middleware('permission:shop-cash', ['only' => ['check', 'receive', 'undo']]);
    }

    protected function me(): User
    {
        return Auth::guard('web')->user();
    }

    protected function seesAll(): bool
    {
        return $this->me()->canAny(['shop-manage', 'shop-cash']);
    }

    public function openForm()
    {
        if (Till::openOf($this->me()->id)) {
            return redirect()->route('admin.equipment.shop.sell');
        }

        return view('admin.equipment.shop.open', [
            'title' => __('Open the till'),
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
            'usual' => Till::where('seller_id', $this->me()->id)->latest('id')->value('place_id'),
            'items' => Supply::where('for_sale', true)->where('status', true)->exists(),
        ]);
    }

    public function open(Request $request)
    {
        $request->validate(['place_id' => 'nullable|integer', 'opening_change' => 'nullable|string|max:20']);

        return SupplyController::attempt(fn () => $this->shop->open($this->me(), $request->input('place_id'), $request->input('opening_change')), fn () => redirect()->route('admin.equipment.shop.sell'), __('The till is open. You can sell.'));
    }

    public function closeForm()
    {
        $till = Till::openOf($this->me()->id);

        return $till ? view('admin.equipment.shop.close', ['title' => __('Close the till'), 'till' => $till, 'count' => $till->sales()->count()])
            : redirect()->route('admin.equipment.shop.tills.open');
    }

    public function close(Request $request)
    {
        $d = $request->validate(['notes' => 'nullable|array|max:20', 'counted_cash' => 'nullable|string|max:20', 'close_note' => 'nullable|string|max:500']);

        return SupplyController::attempt(fn () => $this->shop->close($this->me(), $d['notes'] ?? [], $d['counted_cash'] ?? null, $d['close_note'] ?? null),
            fn (Till $t) => redirect()->route('admin.equipment.shop.tills.show', $t->id), __('The till is closed. Hand the money over now.'));
    }

    public function index(Request $request)
    {
        $state = in_array($request->input('state'), [Till::OPEN, Till::CLOSED, Till::RECEIVED], true) ? $request->input('state') : null;

        return view('admin.equipment.shop.tills', [
            'title' => $this->seesAll() ? __('Tills and money received') : __('My tills'),
            'tills' => Till::with('seller', 'receiver', 'money', 'place')->withCount('sales')->when(!$this->seesAll(), fn ($q) => $q->where('seller_id', $this->me()->id))
                ->when($state, fn ($q) => $q->where('state', $state))->when((int) $request->input('seller'), fn ($q, $id) => $q->where('seller_id', $id))
                ->latest('id')->paginate(40)->withQueryString(),
            'sellers' => $this->seesAll() ? User::whereIn('id', Till::select('seller_id'))->orderBy('first_name')->get(['id', 'first_name', 'last_name']) : collect(),
            'state' => $state,
            'all' => $this->seesAll(),
        ]);
    }

    protected function page(Till $till, ?array $plan = null, array $typed = [])
    {
        $me = $this->me();
        abort_unless($this->seesAll() || (int) $till->seller_id === (int) $me->id, 403);
        $till->load('seller', 'receiver', 'place', 'money.income');

        return view('admin.equipment.shop.till', [
            'title' => __('Till no. :n', ['n' => $till->id]),
            'till' => $till,
            'sales' => $till->sales()->with('lines')->latest('id')->get(),
            'returns' => $till->returns()->with('line', 'newLine', 'sale', 'doer')->latest('id')->get(),
            // While it is open its seller is not told what the drawer should hold.
            'blind' => $till->state === Till::OPEN && (int) $till->seller_id === (int) $me->id,
            'may' => $till->state === Till::CLOSED && Shop::mayReceive($me, $till),
            'mayUndo' => $till->state === Till::RECEIVED && Shop::mayReceive($me, $till),
            'notReady' => Shop::notReady(),
            'accounts' => PaymentAccount::where('status', 1)->orderBy('title')->get(['id', 'title']),
            'plan' => $plan,
            'typed' => $typed,
        ]);
    }

    public function show(Till $till)
    {
        return $this->page($till);
    }

    /** Step one of receiving: what was typed, and exactly what would be written. Nothing is saved. */
    public function check(Request $request, Till $till)
    {
        $d = $this->typed($request);
        try {
            if ($till->state !== Till::CLOSED || !Shop::mayReceive($this->me(), $till)) {
                throw new DeskRefusal($till->state === Till::CLOSED ? __('Somebody else has to receive the money of your own till.') : __('There is no money to receive on this till.'));
            }
            $plan = $this->shop->plan($till->load('money'), $d['received'], $d['accounts']);
        } catch (DeskRefusal $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.equipment.shop.tills.show', $till->id)->withInput()->withErrors(['refused' => $e->getMessage()]);
        }

        return $this->page($till, $plan, $d);
    }

    public function receive(Request $request, Till $till)
    {
        $d = $this->typed($request);
        try {
            $this->shop->receive($till, $this->me(), $d['received'], $d['accounts'], $d['note']);
            Flasher::addSuccess(__('Received. The money is now in the accounts.'), __('msg_success'));
        } catch (DeskRefusal $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return redirect()->route('admin.equipment.shop.tills.show', $till->id)->withInput()->withErrors(['refused' => $e->getMessage()]);
        }

        return redirect()->route('admin.equipment.shop.tills.show', $till->id);
    }

    protected function typed(Request $request): array
    {
        $d = $request->validate(['received' => 'nullable|array|max:5', 'received.*' => 'nullable|string|max:20', 'accounts' => 'nullable|array|max:5', 'accounts.*' => 'nullable|integer', 'note' => 'nullable|string|max:500']);

        return ['received' => $d['received'] ?? [], 'accounts' => $d['accounts'] ?? [], 'note' => $d['note'] ?? null];
    }

    public function undo(Till $till)
    {
        return SupplyController::attempt(fn () => $this->shop->undoReceive($till, $this->me()), fn () => redirect()->route('admin.equipment.shop.tills.show', $till->id), __('Cancelled. The money waits to be received again.'));
    }

    /** For the start page and the activity bubble. */
    public static function numbers(): array
    {
        return [
            'waiting' => Till::where('state', Till::CLOSED)->count(),
            'open' => Till::where('state', Till::OPEN)->count(),
        ];
    }
}
