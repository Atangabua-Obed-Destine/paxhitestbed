<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Place;
use App\Models\Shop\Event;
use App\Models\Shop\Product;
use App\Models\Shop\Sale;
use App\Models\Shop\Sheet;
use App\Models\Shop\SheetBack;
use App\Models\Shop\Till;
use App\Models\Supply\Stock;
use App\Services\Mailbox\Members;
use App\Services\Shop\EventSales;
use App\Services\Shop\Shop;
use App\Support\PaymentMethod;
use App\Support\SheetFile;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Items given to people who sell at a ceremony, what came back, and the money. */
class ShopEventController extends Controller
{
    public function __construct(protected EventSales $events, protected Shop $shop)
    {
        $this->middleware('permission:shop-sell|shop-manage|shop-cash', ['only' => ['index', 'show', 'sheet', 'event', 'export']]);
        $this->middleware('permission:shop-sell|shop-manage', ['only' => ['create', 'store', 'back']]);
        $this->middleware('permission:shop-sell', ['only' => ['pay']]);
        $this->middleware('permission:shop-manage', ['only' => ['undoBack', 'waive', 'unwaive']]);
    }

    protected function me(): User
    {
        return Auth::guard('web')->user();
    }

    protected function to(Sheet $s)
    {
        return redirect()->route('admin.equipment.shop.given.show', $s->id);
    }

    public function index(Request $request)
    {
        $state = in_array($request->input('state'), [Sheet::OUT, Sheet::OWES, Sheet::DONE, 'late'], true) ? $request->input('state') : null;
        $q = trim((string) $request->input('q'));

        return view('admin.equipment.shop.given', [
            'title' => __('Items given out to sell'),
            'sheets' => Sheet::with('event', 'lines', 'giver')
                ->when($state === 'late', fn ($w) => $w->late())->when($state && $state !== 'late', fn ($w) => $w->where('state', $state))
                ->when((int) $request->input('event'), fn ($w, $id) => $w->where('event_id', $id))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('holder_name', 'like', '%' . addcslashes($q, '%_\\') . '%')->orWhere('id', (int) preg_replace('/\D/', '', $q))))
                // What still needs somebody comes first.
                ->orderByRaw("state = 'done'")->latest('id')->paginate(40)->withQueryString(),
            'events' => Event::orderByDesc('held_on')->limit(200)->get(),
            'state' => $state,
            'numbers' => self::numbers(),
        ]);
    }

    public function create(Request $request)
    {
        $left = [];
        foreach (Stock::usable()->groupBy('place_id', 'supply_item_id')->get(['place_id', 'supply_item_id', DB::raw('sum(quantity) as n')]) as $s) {
            $left[$s->place_id][$s->supply_item_id] = (int) $s->n;
        }
        $holder = [old('holder_type'), (int) old('holder_id')];

        return view('admin.equipment.shop.give', [
            'title' => __('Give items out to sell'),
            'products' => Product::where('status', true)->whereHas('sizes', fn ($q) => $q->where('for_sale', true)->where('status', true))
                ->with(['sizes' => fn ($q) => $q->where('for_sale', true)->where('status', true)])->orderBy('name')->get(),
            'left' => $left,
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
            'usual' => Till::openOf($this->me()->id)?->place_id ?? Sheet::where('given_by', $this->me()->id)->latest('id')->value('place_id') ?? Till::where('seller_id', $this->me()->id)->latest('id')->value('place_id'),
            'events' => Event::where('held_on', '>=', today()->subDays(30))->orderByDesc('held_on')->get(),
            'event' => (int) $request->input('event'),
            'holder' => in_array($holder[0], [Members::STAFF, Members::STUDENT], true) && $holder[1] && app(Members::class)->record($holder)
                ? ['type' => $holder[0], 'id' => $holder[1], 'name' => app(Members::class)->name($holder), 'detail' => app(Members::class)->detail($holder)] : null,
        ]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'rows' => 'nullable|array|max:200', 'rows.*.item' => 'nullable|integer', 'rows.*.quantity' => 'nullable|string|max:6',
            'event_id' => 'nullable|integer', 'event_name' => 'nullable|string|max:115', 'event_on' => 'nullable|string|max:10', 'place_id' => 'nullable|integer',
            'holder_type' => 'nullable|string|max:10', 'holder_id' => 'nullable|integer', 'holder_name' => 'nullable|string|max:145', 'holder_phone' => 'nullable|string|max:28',
            'due_on' => 'nullable|string|max:10', 'note' => 'nullable|string|max:250', 'total' => 'nullable|string|max:20', 'once' => 'nullable|string|max:40',
        ]);

        return SupplyController::attempt(fn () => $this->events->handOut($this->me(), $d), fn (Sheet $s) => redirect()->route('admin.equipment.shop.given.sheet', ['sheet' => $s->id, 'new' => 1]), __('Saved. Print the sheet and have it signed.'));
    }

    public function show(Sheet $sheet)
    {
        $me = $this->me();
        $till = $me->can('shop-sell') ? Till::openOf($me->id) : null;
        $sheet->load('event', 'place', 'lines', 'backs.line', 'backs.doer', 'backs.undoer', 'giver', 'waiver', 'payments.sale.seller', 'payments.sale.till');

        return view('admin.equipment.shop.given-one', [
            'title' => __('Sheet :n', ['n' => $sheet->number()]),
            'sheet' => $sheet,
            'paid' => $sheet->paid(),
            'own' => EventSales::isOwn($me, $sheet),
            'till' => $till && !$till->isStale() ? $till : null,
            'mayWaive' => EventSales::mayWaive($me, $sheet),
            'methods' => collect(Till::METHODS)->mapWithKeys(fn ($m) => [$m => PaymentMethod::label($m)])->all(),
        ]);
    }

    /** The paper both people sign. */
    public function sheet(Sheet $sheet)
    {
        return view('admin.equipment.shop.given-sheet', [
            'title' => __('Sheet :n', ['n' => $sheet->number()]),
            'sheet' => $sheet->load('event', 'place', 'lines', 'giver'),
            'school' => \App\Models\Setting::first(),
        ]);
    }

    public function back(Request $request, Sheet $sheet)
    {
        $d = $request->validate(['rows' => 'nullable|array|max:200', 'rows.*' => 'array', 'rows.*.*' => 'nullable|string|max:6', 'all' => 'nullable|boolean', 'reason' => 'nullable|string|max:250']);

        return SupplyController::attempt(fn () => $this->events->countBack($this->me(), $sheet, $d['rows'] ?? [], !empty($d['all']), $d['reason'] ?? null, $request->input('once')),
            fn (Sheet $s) => $this->to($s), __('Saved. What came back is in the stock again.'));
    }

    public function undoBack(SheetBack $back)
    {
        return SupplyController::attempt(fn () => $this->events->undoBack($this->me(), $back), fn (Sheet $s) => $this->to($s), __('Undone.'));
    }

    public function pay(Request $request, Sheet $sheet)
    {
        $d = $request->validate(['amount' => 'nullable|string|max:20', 'method' => 'nullable|integer', 'reference' => 'nullable|string|max:80', 'once' => 'nullable|string|max:40']);

        return SupplyController::attempt(fn () => $this->shop->payForSheet($this->me(), $sheet, $d), fn (Sale $s) => redirect()->route('admin.equipment.shop.receipt', ['sale' => $s->id, 'new' => 1, 'sheet' => $sheet->id]), __('Money taken.'));
    }

    public function waive(Request $request, Sheet $sheet)
    {
        $d = $request->validate(['reason' => 'nullable|string|max:245']);

        return SupplyController::attempt(fn () => $this->events->waive($this->me(), $sheet, $d['reason'] ?? null), fn (Sheet $s) => $this->to($s), __('The missing money was cancelled.'));
    }

    public function unwaive(Sheet $sheet)
    {
        return SupplyController::attempt(fn () => $this->events->unwaive($this->me(), $sheet), fn (Sheet $s) => $this->to($s), __('The money is asked for again.'));
    }

    // ── One event ─────────────────────────────────────────────────────────

    /** Who took what, item by item, and where the money is. */
    protected function result(Event $event): array
    {
        $sheets = $event->sheets()->with('lines', 'event')->get();
        $paid = DB::table('shop_sale_lines as l')->join('shop_sales as s', 's.id', '=', 'l.sale_id')->join('shop_tills as t', 't.id', '=', 's.till_id')
            ->whereIn('l.sheet_id', $sheets->pluck('id'))->groupBy('l.sheet_id', 't.state')
            ->get(['l.sheet_id', 't.state', DB::raw('sum((l.quantity - l.returned) * l.price) as money')]);
        $people = $sheets->map(fn (Sheet $s) => (object) [
            'sheet' => $s, 'given' => $s->given(), 'expected' => $s->expected(), 'paid' => (float) $paid->where('sheet_id', $s->id)->sum('money'), 'waived' => $s->waived, 'owed' => $s->owed,
        ]);
        $items = $sheets->flatMap(fn ($s) => $s->lines->map(fn ($l) => [$s, $l]))->groupBy(fn ($x) => $x[1]->supply_item_id)->map(fn ($g) => (object) [
            'name' => $g->last()[1]->name, 'given' => $g->sum(fn ($x) => $x[1]->given), 'back' => $g->sum(fn ($x) => $x[1]->back), 'damaged' => $g->sum(fn ($x) => $x[1]->damaged), 'free' => $g->sum(fn ($x) => $x[1]->free),
            'sold' => $g->sum(fn ($x) => $x[0]->counted_at ? $x[1]->rest() : 0), 'out' => $g->sum(fn ($x) => $x[0]->counted_at ? 0 : $x[1]->rest()),
            'money' => $g->sum(fn ($x) => $x[0]->counted_at ? $x[1]->value() : 0),
        ])->sortBy('name')->values();

        return [$people, $items, (float) $paid->where('state', Till::RECEIVED)->sum('money')];
    }

    public function event(Event $event)
    {
        [$people, $items, $booked] = $this->result($event);

        return view('admin.equipment.shop.event', ['title' => $event->name, 'event' => $event, 'people' => $people, 'items' => $items, 'booked' => $booked]);
    }

    public function export(Event $event)
    {
        [$people, $items] = $this->result($event);
        $rows = $people->map(fn ($p) => [$p->sheet->number(), $p->sheet->holder(), $p->sheet->holder_phone, $p->sheet->stateLabel(), $p->given, $p->expected, $p->paid, $p->waived, $p->owed])->all();
        $rows[] = [''];
        $rows[] = [__('Item'), __('Given out'), __('Brought back'), __('Damaged or lost'), __('Free'), __('Still out'), __('Sold'), __('Money')];
        foreach ($items as $i) {
            $rows[] = [$i->name, (float) $i->given, (float) $i->back, (float) $i->damaged, (float) $i->free, (float) $i->out, (float) $i->sold, (float) $i->money];
        }

        return SheetFile::download([__('Sheet'), __('Person'), __('Phone'), __('State'), __('Price of what was taken'), __('To hand in'), __('Handed in'), __('Cancelled'), __('Still to account for')], $rows, 'event-' . \Illuminate\Support\Str::slug($event->name), __('Event'));
    }

    /** For the start page and the activity bubble. */
    public static function numbers(): array
    {
        return [
            'out' => Sheet::where('state', Sheet::OUT)->count(), 'late' => Sheet::late()->count(),
            'owes' => Sheet::where('state', Sheet::OWES)->count(), 'owed' => (float) Sheet::where('state', Sheet::OWES)->sum('owed'),
        ];
    }
}
