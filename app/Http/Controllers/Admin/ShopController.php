<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Loan;
use App\Models\Shop\Product;
use App\Models\Shop\Sale;
use App\Models\Shop\SaleLine;
use App\Models\Shop\Setting;
use App\Models\Shop\Sheet;
use App\Models\Shop\Till;
use App\Models\Supply\Stock;
use App\Models\Supply\Supply;
use App\Services\Equipment\ScanResolver;
use App\Services\Mailbox\Members;
use App\Services\Shop\Shop;
use App\Support\PaymentMethod;
use App\Support\SheetFile;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Selling, receipts, what comes back, and what was sold. */
class ShopController extends Controller
{
    public function __construct(protected Shop $shop)
    {
        $this->middleware('permission:shop-sell', ['only' => ['sell', 'store']]);
        $this->middleware('permission:shop-sell|shop-manage', ['only' => ['who']]);
        $this->middleware('permission:shop-sell|shop-manage|shop-cash', ['only' => ['sales', 'show', 'receipt']]);
        $this->middleware('permission:shop-sell', ['only' => ['takeBack']]);
        $this->middleware('permission:shop-manage|shop-cash', ['only' => ['report', 'export']]);
    }

    protected function me(): User
    {
        return Auth::guard('web')->user();
    }

    /** The selling screen; the form to open the till when it is closed. */
    public function sell()
    {
        $till = Till::openOf($this->me()->id);
        if (!$till || $till->isStale()) {
            return $till ? redirect()->route('admin.equipment.shop.tills.close') : redirect()->route('admin.equipment.shop.tills.open');
        }
        $left = Stock::usable()->where('place_id', $till->place_id)->groupBy('supply_item_id')->pluck(DB::raw('sum(quantity)'), 'supply_item_id');

        return view('admin.equipment.shop.sell', [
            'title' => __('Sell'),
            'till' => $till,
            'products' => Product::where('status', true)->whereHas('sizes', fn ($q) => $q->where('for_sale', true)->where('status', true))
                ->with(['sizes' => fn ($q) => $q->where('for_sale', true)->where('status', true)])->orderBy('name')->get()
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sizes' => $p->sizes->map(fn ($s) => [
                    'id' => $s->id, 'size' => $s->size, 'label' => $p->name . ($s->size ? ', ' . $s->size : ''), 'price' => $s->sale_price, 'left' => (int) ($left[$s->id] ?? 0)])->values()])->values(),
            'methods' => collect(Till::METHODS)->mapWithKeys(fn ($m) => [$m => PaymentMethod::label($m)])->all(),
            'buyer' => $this->oldBuyer(),
        ]);
    }

    /** After a refusal, the person chosen is still there. */
    protected function oldBuyer(): ?array
    {
        $m = [old('buyer_type'), (int) old('buyer_id')];

        return in_array($m[0], [Members::STAFF, Members::STUDENT], true) && $m[1] ? $this->card($m) : null;
    }

    /** Who a card or matricule belongs to, or the people with that name. Names only: no fees, no marks. */
    public function who(Request $request)
    {
        // One of the names listed below was pressed.
        $chosen = [$request->input('type'), (int) $request->input('id')];
        if ($chosen[1] && in_array($chosen[0], [Members::STAFF, Members::STUDENT], true) && app(Members::class)->record($chosen)) {
            return response()->json(['ok' => true, 'person' => $this->card($chosen)]);
        }
        $code = trim((string) $request->input('code'));
        $hit = app(ScanResolver::class)->resolve($code, 'shop');
        if ($hit && $hit['kind'] === 'person') {
            return response()->json(['ok' => true, 'person' => $this->card($hit['member'])]);
        }
        $people = [];
        $words = array_slice(array_filter(preg_split('/\s+/', $code), fn ($w) => mb_strlen($w) >= 2), 0, 4);
        if (mb_strlen($code) >= 3 && $words) {
            $named = function ($q) use ($words) {
                foreach ($words as $w) {
                    $q->where(fn ($x) => $x->where('first_name', 'like', '%' . addcslashes($w, '%_\\') . '%')->orWhere('last_name', 'like', '%' . addcslashes($w, '%_\\') . '%'));
                }
            };
            foreach (\App\Models\Student::where($named)->where('status', 1)->orderBy('first_name')->limit(8)->pluck('id') as $id) {
                $people[] = [Members::STUDENT, $id];
            }
            foreach (User::where($named)->where('status', '1')->orderBy('first_name')->limit(5)->pluck('id') as $id) {
                $people[] = [Members::STAFF, $id];
            }
        }
        if (!$people) {
            return response()->json(['ok' => false, 'message' => __('Nobody found. Scan the card, or type the matricule or the name.')], 404);
        }
        $members = app(Members::class);
        $members->load($people);

        return response()->json(['ok' => true, 'people' => array_map(fn ($m) => ['type' => $m[0], 'id' => $m[1], 'name' => $members->name($m), 'detail' => $members->detail($m)], $people)]);
    }

    /** The person, what they have to pay for, and what they bought before. */
    protected function card(array $m): array
    {
        return [
            'type' => $m[0], 'id' => $m[1], 'name' => app(Members::class)->name($m), 'detail' => app(Members::class)->detail($m),
            'charges' => Loan::with('item')->of($m)->unpaid()->get()->map(fn ($l) => [
                'id' => $l->id, 'amount' => $l->charge_amount, 'name' => ($l->status === Loan::LOST ? __('Lost item') : __('Damaged item')) . ': ' . $l->item?->code . ' ' . $l->item?->name])->values(),
            // Items taken to sell at an event, not accounted for yet.
            'owes' => (float) Sheet::of($m)->open()->sum('owed'),
            'sheets' => Sheet::of($m)->open()->with('event')->oldest('id')->limit(5)->get()->map(fn ($s) => ['text' => $s->event?->name . ', ' . $s->number(), 'owed' => $s->owed, 'url' => route('admin.equipment.shop.given.show', $s->id, false)])->values(),
            'before' => SaleLine::whereNull('sheet_id')->whereHas('sale', fn ($q) => $q->where('buyer_type', $m[0])->where('buyer_id', $m[1]))->whereColumn('returned', '<', 'quantity')->latest('id')->limit(3)->get()
                ->map(fn ($l) => $l->name . ' (' . $l->created_at->format('d/m/Y') . ')')->values(),
        ];
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'rows' => 'nullable|array|max:100', 'rows.*.item' => 'nullable|integer', 'rows.*.quantity' => 'nullable|string|max:10', 'charges' => 'nullable|array|max:20', 'charges.*' => 'integer',
            'buyer_type' => 'nullable|string|max:10', 'buyer_id' => 'nullable|integer', 'buyer_name' => 'nullable|string|max:150',
            'method' => 'nullable|integer', 'reference' => 'nullable|string|max:80', 'given' => 'nullable|string|max:20', 'total' => 'nullable|string|max:20', 'once' => 'nullable|string|max:40',
        ]);

        return SupplyController::attempt(fn () => $this->shop->sell($this->me(), $d), fn (Sale $s) => redirect()->route('admin.equipment.shop.receipt', ['sale' => $s->id, 'new' => 1]), __('Sold.'));
    }

    /** A page of its own to print: narrow enough for a receipt printer, fine on A4. */
    public function receipt(Sale $sale)
    {
        return view('admin.equipment.shop.receipt', [
            'title' => __('Receipt :n', ['n' => $sale->number]),
            'sale' => $sale->load('lines', 'returns.line', 'returns.newLine', 'seller'),
            'note' => Setting::current()->receipt_note,
            'school' => \App\Models\Setting::first(),
        ]);
    }

    /** One sale: what came back, and the form to take something back. */
    public function show(Sale $sale)
    {
        $sale->load('lines.supply', 'returns.line', 'returns.newLine', 'returns.doer', 'seller', 'till');
        $me = $this->me();
        $till = $me->can('shop-sell') ? Till::openOf($me->id) : null;
        $products = $sale->lines->pluck('supply.shop_product_id')->filter()->unique();

        return view('admin.equipment.shop.sale', [
            'title' => __('Receipt :n', ['n' => $sale->number]),
            'sale' => $sale,
            'till' => $till && !$till->isStale() ? $till : null,
            'may' => $me->can('shop-sell') && Shop::mayReturn($sale, $me),
            'days' => Setting::current()->return_days,
            'sizes' => Supply::whereIn('shop_product_id', $products)->where('for_sale', true)->where('status', true)->orderBy('size_order')->get()->groupBy('shop_product_id'),
        ]);
    }

    public function takeBack(Request $request, SaleLine $line)
    {
        $d = $request->validate(['what' => 'required|in:money,size', 'quantity' => 'required|string|max:6', 'new_id' => 'nullable|integer|required_if:what,size', 'state' => 'nullable|in:good,bad', 'reason' => 'required|string|max:250'],
            ['new_id.required_if' => __('Choose the new size.'), 'reason.required' => __('Say why it came back.')]);

        return SupplyController::attempt(
            fn () => $this->shop->takeBack($this->me(), $line, $d['quantity'], $d['what'] === 'size' ? (int) $d['new_id'] : null, ($d['state'] ?? 'good') === 'good', $d['reason'], $request->input('once')),
            fn () => redirect()->route('admin.equipment.shop.sales.show', $line->sale_id),
            $d['what'] === 'size' ? __('Exchanged. The stock of both sizes is up to date.') : __('Saved. Give the money back to the buyer now.'));
    }

    // ── What was sold ─────────────────────────────────────────────────────

    protected function seesAll(): bool
    {
        return $this->me()->canAny(['shop-manage', 'shop-cash']);
    }

    protected function filtered(Request $request)
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $q = trim((string) $request->input('q'));

        return Sale::query()
            // A seller sees their own sales; a receipt number or a card finds any, so somebody else's sale can come back.
            ->when(!$this->seesAll() && $q === '', fn ($w) => $w->where('sold_by', $this->me()->id))
            ->when(!$this->seesAll() && $q !== '', fn ($w) => $w->where(fn ($x) => $x->where('sold_by', $this->me()->id)->orWhere('number', $q)))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('number', 'like', '%' . addcslashes($q, '%_\\') . '%')->orWhere('buyer_name', 'like', '%' . addcslashes($q, '%_\\') . '%')->orWhere('reference', strtoupper($q))))
            ->when((int) $request->input('seller'), fn ($w, $id) => $w->where('sold_by', $id))
            ->when((int) $request->input('method'), fn ($w, $m) => $w->where('method', $m))
            ->when((int) $request->input('till'), fn ($w, $t) => $w->where('till_id', $t))
            ->when($request->input('from'), fn ($w, $d) => $w->where('created_at', '>=', $d . ' 00:00:00'))
            ->when($request->input('to'), fn ($w, $d) => $w->where('created_at', '<=', $d . ' 23:59:59'));
    }

    public function sales(Request $request)
    {
        $rows = $this->filtered($request);

        return view('admin.equipment.shop.sales', [
            'title' => $this->seesAll() ? __('Shop sales') : __('My sales'),
            'sales' => (clone $rows)->with('lines', 'returns', 'seller')->latest('id')->paginate(50)->withQueryString(),
            'sum' => (float) (clone $rows)->sum('total'),
            'back' => (float) DB::table('shop_returns')->whereIn('sale_id', (clone $rows)->select('id'))->sum('amount'),
            'sellers' => $this->seesAll() ? User::whereIn('id', Sale::select('sold_by'))->orderBy('first_name')->get(['id', 'first_name', 'last_name']) : collect(),
            'all' => $this->seesAll(),
        ]);
    }

    /** Item by item: how many, for how much, and what is left. Returned things are not counted. */
    protected function sold(Request $request): array
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $from = $request->input('from') ?: today()->startOfMonth()->toDateString();
        $to = $request->input('to') ?: today()->toDateString();
        $lines = DB::table('shop_sale_lines as l')->join('shop_sales as s', 's.id', '=', 'l.sale_id')->leftJoin('supply_items as i', 'i.id', '=', 'l.supply_item_id')
            ->whereNull('l.sheet_id')->whereBetween('s.created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])->whereRaw('l.quantity > l.returned')
            ->groupBy('l.supply_item_id', 'i.name', 'i.last_cost')->orderByRaw('sum((l.quantity - l.returned) * l.price) desc')
            ->get([DB::raw('l.supply_item_id as id'), 'i.name', 'i.last_cost', DB::raw('sum(l.quantity - l.returned) as n'), DB::raw('sum((l.quantity - l.returned) * l.price) as money')]);
        // Sold by people at events: counted the day their sheet was counted, at the price on it.
        $atEvents = DB::table('shop_sheet_lines as l')->join('shop_sheets as s', 's.id', '=', 'l.sheet_id')->join('supply_items as i', 'i.id', '=', 'l.supply_item_id')
            ->whereBetween('s.counted_at', [$from . ' 00:00:00', $to . ' 23:59:59'])->whereRaw('l.given > l.back + l.damaged + l.free')
            ->groupBy('l.supply_item_id', 'i.name', 'i.last_cost')
            ->get([DB::raw('l.supply_item_id as id'), 'i.name', 'i.last_cost', DB::raw('sum(l.given - l.back - l.damaged - l.free) as n'), DB::raw('sum((l.given - l.back - l.damaged - l.free) * l.price) as money')]);
        $lines = $lines->concat($atEvents)->groupBy(fn ($l) => (int) $l->id)->map(fn ($g) => (object) [
            'id' => $g[0]->id, 'name' => $g[0]->name, 'last_cost' => $g[0]->last_cost, 'n' => $g->sum('n'), 'money' => $g->sum('money'), 'events' => $atEvents->where('id', $g[0]->id)->sum('n')])->sortByDesc('money')->values();
        $left = Stock::usable()->whereIn('supply_item_id', $lines->pluck('id')->filter())->groupBy('supply_item_id')->pluck(DB::raw('sum(quantity)'), 'supply_item_id');

        return [$from, $to, $lines->map(fn ($l) => (object) [
            'id' => $l->id, 'name' => $l->id ? $l->name : __('Lost and damaged items paid for'), 'n' => (float) $l->n, 'events' => (float) $l->events, 'money' => (float) $l->money, 'left' => $l->id ? (float) ($left[$l->id] ?? 0) : null,
            // Only when the price the school paid is known.
            'gain' => $l->last_cost !== null ? round($l->money - $l->n * $l->last_cost, 2) : null,
        ])];
    }

    public function report(Request $request)
    {
        [$from, $to, $rows] = $this->sold($request);

        $sheets = Sheet::whereBetween('counted_at', [$from . ' 00:00:00', $to . ' 23:59:59']);

        return view('admin.equipment.shop.report', ['title' => __('What the shop sold'), 'from' => $from, 'to' => $to, 'rows' => $rows,
            'owed' => (float) (clone $sheets)->sum('owed'), 'waived' => (float) $sheets->sum('waived')]);
    }

    /** ?what=sales for every receipt line, otherwise item by item. */
    public function export(Request $request)
    {
        if ($request->input('what') === 'sales') {
            $head = [__('Receipt'), __('Date'), __('Buyer'), __('Item'), __('Quantity'), __('Price'), __('Brought back'), __('Amount'), __('Paid by'), __('Transaction number'), __('Sold by')];
            $rows = [];
            foreach ($this->filtered($request)->with('lines', 'seller')->latest('id')->limit(10000)->get() as $s) {
                foreach ($s->lines as $l) {
                    $rows[] = [$s->number, $s->created_at->format('d/m/Y H:i'), $s->buyer(), $l->name, (float) $l->quantity, $l->price, (float) $l->returned, $l->kept() * $l->price, $s->methodLabel(), $s->reference, $s->seller?->name];
                }
            }
            $name = 'shop-sales';
        } else {
            [$from, $to, $lines] = $this->sold($request);
            $head = [__('Item'), __('Sold'), __('Money'), __('More than it cost'), __('Left')];
            $rows = $lines->map(fn ($l) => [$l->name, $l->n, $l->money, $l->gain, $l->left])->all();
            $name = "shop-$from-to-$to";
        }

        return SheetFile::download($head, $rows, $name, __('School shop'));
    }
}
