<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Place;
use App\Models\Supply\Movement;
use App\Models\Supply\Stock;
use App\Models\Supply\Supply;
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Accounting\SupplierPayables;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\ScanResolver;
use App\Services\Mailbox\Members;
use App\Services\Supply\SupplyStore;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** The list of supplies, what is left of each, and the store's book. */
class SupplyController extends Controller
{
    protected const LOOK = ['index', 'show', 'history', 'export', 'slip'];

    public function __construct(protected SupplyStore $store)
    {
        $this->middleware('permission:supply-view|supply-store|supply-approve', ['only' => self::LOOK]);
        $this->middleware('permission:supply-approve', ['only' => ['throwAway']]);
        $this->middleware('permission:supply-store', ['except' => array_merge(self::LOOK, ['throwAway'])]);
    }

    public function index(Request $request)
    {
        $supplies = $this->filtered($request)->paginate(100)->withQueryString();
        $supplies->load(['stocks' => fn ($q) => $q->there()->orderBy('lot'), 'stocks.place:id,name']);

        return view('admin.equipment.supplies.index', [
            'title' => __('Supplies'),
            'supplies' => $supplies,
            'kinds' => Supply::whereNotNull('kind')->distinct()->orderBy('kind')->pluck('kind'),
            'places' => self::placesWithStock(),
            'any' => Supply::exists(),
            'n' => self::numbers(),
        ]);
    }

    /** The warnings, for this page, the start page and the activity bubble. */
    public static function numbers(): array
    {
        return [
            'supplies' => Supply::where('status', true)->count(),
            'low' => Supply::low()->count(),
            'expiring' => Stock::expiring()->distinct()->count('supply_item_id'),
            'expired' => Stock::expired()->distinct()->count('supply_item_id'),
        ];
    }

    protected function filtered(Request $request)
    {
        $place = (int) $request->input('place');
        $q = trim((string) $request->input('q'));

        return Supply::withUsable()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%' . addcslashes($q, '%_\\') . '%')->orWhere('kind', 'like', '%' . addcslashes($q, '%_\\') . '%')))
            ->when($request->input('kind'), fn ($w, $k) => $w->where('kind', $k))
            ->when($place, fn ($w) => $w->whereHas('stocks', fn ($s) => $s->there()->where('place_id', $place)))
            ->when($request->input('show') === 'low', fn ($w) => $w->low())
            ->when($request->input('show') === 'expiring', fn ($w) => $w->whereHas('stocks', fn ($s) => $s->expiring()))
            ->when($request->input('show') === 'expired', fn ($w) => $w->whereHas('stocks', fn ($s) => $s->expired()))
            ->when($request->input('show') === 'unused', fn ($w) => $w->where('status', false), fn ($w) => $w->where('status', true))
            ->orderBy('name');
    }

    public function create()
    {
        return view('admin.equipment.supplies.form', $this->formData(new Supply(['unit' => '', 'status' => true])) + ['title' => __('Add a supply')]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $request->validate(['place_id' => 'nullable|integer', 'quantity' => 'nullable|string|max:20', 'expiry' => 'nullable|date_format:Y-m-d']);
        try {
            $supply = DB::transaction(function () use ($request, $data) {
                $supply = Supply::create($data + ['status' => true, 'created_by' => Auth::guard('web')->id()]);
                if (trim((string) $request->input('quantity')) !== '' && (float) $request->input('quantity') != 0.0) {
                    $n = SupplyStore::quantity($request->input('quantity'));
                    if ($n === null) {
                        throw new DeskRefusal(__('The quantity on the shelf is not a number above zero.'));
                    }
                    $this->store->opening($supply, $this->store->place($request->input('place_id')), $n, $this->store->lot($supply, $request->input('expiry')));
                }

                return $supply;
            });
        } catch (DeskRefusal $e) {
            return back()->withInput()->withErrors(['quantity' => $e->getMessage()]);
        }
        Flasher::addSuccess(__(':name added.', ['name' => $supply->name]), __('msg_success'));

        return $request->boolean('another')
            ? redirect()->route('admin.equipment.supplies.create', ['place' => $request->input('place_id'), 'kind' => $supply->kind])
            : redirect()->route('admin.equipment.supplies.show', $supply->id);
    }

    public function edit(Supply $supply)
    {
        return view('admin.equipment.supplies.form', $this->formData($supply) + ['title' => __('Change :name', ['name' => $supply->name])]);
    }

    public function update(Request $request, Supply $supply)
    {
        $data = $this->validated($request, $supply) + ['status' => $request->boolean('status')];
        if (!$data['status'] && $supply->stocks()->there()->exists()) {
            return back()->withInput()->withErrors(['status' => __('There is still some in stock. Give it out or throw it away first.')]);
        }
        $supply->update($data);
        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->route('admin.equipment.supplies.show', $supply->id);
    }

    public function destroy(Supply $supply)
    {
        $gone = DB::transaction(function () use ($supply) {
            Supply::whereKey($supply->id)->lockForUpdate()->first();
            foreach (['supply_movements', 'supply_request_lines', 'supply_delivery_lines', 'supply_count_lines'] as $t) {
                if (DB::table($t)->where('supply_item_id', $supply->id)->exists()) {
                    return false;
                }
            }

            return $supply->delete();
        });
        if (!$gone) {
            Flasher::addError(__(':name is in the history, so it cannot be removed. Mark it as no longer used instead.', ['name' => $supply->name]), __('msg_error'));

            return back();
        }
        Flasher::addSuccess(__(':name removed.', ['name' => $supply->name]), __('msg_success'));

        return redirect()->route('admin.equipment.supplies.index');
    }

    public function show(Supply $supply)
    {
        return view('admin.equipment.supplies.show', [
            'title' => $supply->name,
            'supply' => Supply::withUsable()->findOrFail($supply->id),
            'stocks' => $supply->stocks()->there()->with('place')->orderBy('place_id')->orderBy('lot')->get(),
            'moves' => $supply->movements()->with(['place', 'doer', ...Movement::RECEIVERS])->latest('id')->paginate(30),
            'costs' => self::seesPrices(),
        ]);
    }

    public static function seesPrices(): bool
    {
        return (bool) Auth::guard('web')->user()?->canAny(['supply-store', 'supply-approve']);
    }

    /** The store's book: every change, newest first. */
    public function history(Request $request)
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);

        return view('admin.equipment.supplies.history', [
            'title' => __('Supplies history'),
            'moves' => $this->book($request)->with(['supply', 'place', 'doer', ...Movement::RECEIVERS])->latest('id')->paginate(50)->withQueryString(),
            'supplies' => Supply::orderBy('name')->get(['id', 'name']),
            'departments' => \App\Models\Department::orderBy('title')->get(['id', 'title']),
            'places' => self::placesWithStock(),
        ]);
    }

    protected function book(Request $request)
    {
        return Movement::query()
            ->when($request->input('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->when((int) $request->input('supply'), fn ($q, $id) => $q->where('supply_item_id', $id))
            ->when((int) $request->input('place'), fn ($q, $id) => $q->where('place_id', $id))
            ->when((int) $request->input('department'), fn ($q, $id) => $q->where('to_type', 'department')->where('to_id', $id))
            ->when($request->input('from'), fn ($q, $d) => $q->where('created_at', '>=', $d . ' 00:00:00'))
            ->when($request->input('to'), fn ($q, $d) => $q->where('created_at', '<=', $d . ' 23:59:59'));
    }

    /** ?what=history for the store's book, otherwise the list with what is left. */
    public function export(Request $request)
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $rows = [];
        if ($request->input('what') === 'history') {
            $head = [__('Date'), __('Supply'), __('What happened'), __('Quantity'), __('Counted in'), __('Room'), __('Left in that room'), __('Given to'), __('Collected by'), __('Reason'), __('Done by')];
            foreach ($this->book($request)->with(['supply', 'place', 'doer', ...Movement::RECEIVERS])->latest('id')->limit(20000)->get() as $m) {
                $rows[] = [$m->created_at->format('d/m/Y H:i'), $m->supply?->name, $m->kindLabel(), $m->change, $m->supply?->unit, $m->place?->name, $m->remaining, $m->toName(), $m->collected_by, $m->reason, $m->doer?->name];
            }
            $name = 'supplies-history';
        } else {
            $prices = self::seesPrices();
            $head = [__('Supply'), __('Kind'), __('Room'), __('Expiry date'), __('Quantity'), __('Counted in'), __('Warn me at')];
            $prices && $head[] = __('Last price of one');
            foreach ($this->filtered($request)->with(['stocks' => fn ($q) => $q->there()->orderBy('lot'), 'stocks.place'])->get() as $s) {
                foreach ($s->stocks->isEmpty() ? [null] : $s->stocks as $k) {
                    $row = [$s->name, $s->kind, $k?->place?->name, Stock::lotDate($k?->lot), $k ? $k->quantity : 0.0, $s->unit, $s->least];
                    $prices && $row[] = $s->last_cost;
                    $rows[] = $row;
                }
            }
            $name = 'supplies';
        }
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle(__('Supplies'));
        $sheet->fromArray($head, null, 'A1');
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                // Words always as text: a name that starts with "=" must not become a formula.
                is_float($v) ? $sheet->setCellValueByColumnAndRow($c + 1, $r + 2, $v) : $sheet->setCellValueExplicitByColumnAndRow($c + 1, $r + 2, (string) $v, DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        foreach (range(1, count($head)) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setWidth($c === 1 ? 26 : 18);
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => IOFactory::createWriter($book, 'Xlsx')->save('php://output'),
            $name . '-' . today()->format('Y-m-d') . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    // ── Giving out and moving ─────────────────────────────────────────────

    public function giveForm()
    {
        return view('admin.equipment.supplies.give', [
            'title' => __('Give out supplies'),
            'departments' => \App\Models\Department::where('status', 1)->orderBy('title')->get(['id', 'title']),
            'staff' => PropertyPlaceController::staff(),
        ] + self::lineData());
    }

    public function give(Request $request)
    {
        $request->validate([
            'place_id' => 'required|integer', 'to' => 'required|in:department,staff,student', 'department_id' => 'nullable|integer', 'staff_id' => 'nullable|integer',
            'student' => 'nullable|string|max:300', 'collected_by' => 'nullable|string|max:150', 'reason' => 'nullable|string|max:250', 'rows' => 'required|array|max:100',
        ], ['place_id.required' => __('Choose the store or room.')]);
        $to = $request->input('to');
        $id = $to === 'student' ? ($this->person($request->input('student'), Members::STUDENT)[1] ?? 0) : $request->input($to . '_id');
        if ($to === 'student' && !$id) {
            return back()->withInput()->withErrors(['student' => __('No student has this matricule. Scan the card, or type the matricule.')]);
        }

        return $this->attempt(fn () => $this->store->give((int) $request->input('place_id'), [$to, $id], $request->input('rows'), $request->input('reason'), $request->input('collected_by'), $request->input('once')),
            fn ($slip) => redirect()->route('admin.equipment.supplies.slip', $slip), __('Given out. The stock is up to date.'));
    }

    /** Who a card or a matricule belongs to, shown before anything is given. */
    public function who(Request $request)
    {
        $member = $this->person((string) $request->input('code'), Members::STUDENT);
        if (!$member) {
            return response()->json(['ok' => false, 'message' => __('No student has this matricule. Scan the card, or type the matricule.')], 404);
        }

        return response()->json(['ok' => true, 'name' => app(Members::class)->name($member), 'detail' => app(Members::class)->detail($member)]);
    }

    protected function person(?string $code, string $type): ?array
    {
        $hit = app(ScanResolver::class)->resolve($code, 'supplies');

        return $hit && $hit['kind'] === 'person' && $hit['member'][0] === $type ? $hit['member'] : null;
    }

    public function moveForm()
    {
        return view('admin.equipment.supplies.move', ['title' => __('Move supplies to another room')] + self::lineData());
    }

    public function move(Request $request)
    {
        $request->validate(['place_id' => 'required|integer', 'to_place_id' => 'required|integer', 'reason' => 'nullable|string|max:250', 'rows' => 'required|array|max:100']);

        return $this->attempt(fn () => $this->store->move((int) $request->input('place_id'), (int) $request->input('to_place_id'), $request->input('rows'), $request->input('reason'), $request->input('once')),
            fn ($slip) => redirect()->route('admin.equipment.supplies.slip', $slip), __('Moved. Both rooms are up to date.'));
    }

    /** One paper for one handing over: what, how many, to whom, and two signatures. */
    public function slip(string $slip)
    {
        abort_unless(\Illuminate\Support\Str::isUuid($slip), 404);
        $lines = Movement::where('slip', $slip)->whereIn('kind', ['issue', 'move_out'])->with(['supply', 'place', 'doer', ...Movement::RECEIVERS])->orderBy('id')->get();
        abort_if($lines->isEmpty(), 404);
        $first = $lines->first();

        return view('admin.equipment.supplies.slip', [
            'title' => $first->kind === 'issue' ? __('Supplies given out') : __('Supplies moved'),
            'lines' => $lines->groupBy('supply_item_id'),
            'first' => $first,
            'to' => $first->kind === 'issue' ? $first->toName() : Place::find($first->source_id)?->name,
        ]);
    }

    public function bringBack(Request $request, Movement $movement)
    {
        $request->validate(['quantity' => 'required|string|max:20', 'reason' => 'nullable|string|max:250']);

        return $this->attempt(fn () => $this->store->bringBack($movement, $request->input('quantity'), $request->input('reason'), $request->input('once')),
            fn () => back(), __('Put back in stock.'));
    }

    public function throwAway(Request $request, Stock $stock)
    {
        $request->validate(['quantity' => 'required|string|max:20', 'reason' => 'required|string|max:250'], ['reason.required' => __('Say why: expired, broken, spoilt...')]);

        return $this->attempt(fn () => $this->store->throwAway($stock, $request->input('quantity'), $request->input('reason'), $request->input('once')),
            fn () => back(), __('Taken out of the stock, with your reason.'));
    }

    // ── Shared with the other supply screens ──────────────────────────────

    /** Do it, or go back with the reason it was refused and everything still typed. */
    public static function attempt(callable $do, callable $then, string $done)
    {
        try {
            $result = $do();
        } catch (DeskRefusal $e) {
            Flasher::addError($e->getMessage(), __('msg_error'));

            return back()->withInput()->withErrors(['refused' => $e->getMessage()]);
        }
        Flasher::addSuccess($done, __('msg_success'));

        return $then($result);
    }

    /** What the lines of a form need: the supplies, the rooms, and how much is where. */
    public static function lineData(): array
    {
        $stock = [];
        foreach (Stock::usable()->groupBy('supply_item_id', 'place_id')->get(['supply_item_id', 'place_id', DB::raw('sum(quantity) as n')]) as $s) {
            $stock[$s->supply_item_id][$s->place_id] = (float) $s->n;
        }

        return [
            'supplies' => Supply::where('status', true)->orderBy('name')->get(['id', 'name', 'unit', 'expires', 'last_cost']),
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
            'stock' => $stock,
            'usual' => (int) Movement::where('done_by', Auth::guard('web')->id())->latest('id')->value('place_id') ?: null,
        ];
    }

    public static function placesWithStock()
    {
        return Place::whereIn('id', Stock::there()->select('place_id'))->orderBy('name')->get(['id', 'name']);
    }

    protected function formData(Supply $supply): array
    {
        return [
            'supply' => $supply,
            'kinds' => Supply::whereNotNull('kind')->distinct()->orderBy('kind')->pluck('kind'),
            'units' => Supply::distinct()->pluck('unit')->merge([__('piece'), __('box'), __('pack'), __('ream'), __('litre'), __('bottle'), __('kg'), __('roll')])->unique()->sort()->values(),
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
            'categories' => (new BudgetLineChoices())->categories(SupplierPayables::MAPPING_TYPE)->groupBy('heading_label'),
        ];
    }

    protected function validated(Request $request, ?Supply $supply = null): array
    {
        $request->merge(['name' => trim(preg_replace('/\s+/u', ' ', (string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('supply_items', 'name')->ignore($supply?->id)],
            'kind' => 'nullable|string|max:80',
            'unit' => 'required|string|max:40',
            'least' => 'nullable|numeric|min:0|max:1000000',
            'expense_category_id' => 'nullable|integer|exists:expense_categories,id',
            'last_cost' => 'nullable|numeric|min:0|max:1000000000',
            'notes' => 'nullable|string|max:500',
        ], ['name.unique' => __('This supply is already in the list.'), 'unit.required' => __('Say how it is counted: piece, box, ream, litre...')]);

        return array_merge(array_fill_keys(['kind', 'least', 'expense_category_id', 'last_cost', 'notes'], null), $data, ['expires' => $request->boolean('expires')]);
    }
}
