<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Desk;
use App\Models\Equipment\Item;
use App\Models\Equipment\Place;
use App\Models\FixedAsset;
use App\Services\Equipment\DeskRefusal;
use App\Services\Equipment\PropertyRegister;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Flasher\Laravel\Facade\Flasher;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * The list of everything the school owns, and its stickers.
 *
 * A sticker code can never be the same as somebody's staff ID or matricule:
 * the desk would not know whether the scan was a person or a projector.
 */
class EquipmentItemController extends Controller
{
    public function __construct(protected PropertyRegister $register)
    {
        $this->middleware('permission:equipment-manage|equipment-view|equipment-desk', ['only' => ['index', 'export']]);
        $this->middleware('permission:equipment-manage', ['except' => ['index', 'export']]);
    }

    public function index(Request $request)
    {
        $items = $this->filtered($request)->with(['desk', 'openLoan', 'place.keeper', 'keeper'])->orderBy('code')->paginate(100)->withQueryString();

        return view('admin.equipment.items.index', [
            'title' => __('Property list'),
            'items' => $items,
            'desks' => Desk::orderBy('name')->get(),
            'places' => Place::orderBy('name')->get(['id', 'name']),
            'kinds' => Item::whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'states' => Item::stateLabels(),
            'filters' => $request->only(['desk', 'state', 'q', 'place', 'kind', 'missing', 'added', 'lendable']),
            'everything' => Item::count(),
        ]);
    }

    /** The list as asked for: the page, the Excel file and "all of these" all use it. */
    protected function filtered(Request $request)
    {
        $soon = [today()->toDateString(), today()->addDays(60)->toDateString()];

        return Item::query()
            ->when($request->filled('desk'), fn ($q) => $q->where('desk_id', $request->input('desk')))
            ->when($request->filled('state'), fn ($q) => $q->where('state', $request->input('state')))
            ->when($request->filled('place'), fn ($q) => $q->where('place_id', $request->input('place')))
            ->when((int) $request->input('keeper'), fn ($q, $id) => $q->held()->where('keeper_id', $id))
            ->when($request->filled('kind'), fn ($q) => $q->where('category', $request->input('kind')))
            ->when($request->filled('lendable'), fn ($q) => $q->where('lendable', $request->boolean('lendable')))
            ->when($request->input('missing') === 'place', fn ($q) => $q->held()->whereNull('place_id'))
            ->when($request->input('missing') === 'keeper', fn ($q) => $q->held()->whereNull('keeper_id')
                ->where(fn ($w) => $w->whereNull('place_id')->orWhereHas('place', fn ($p) => $p->whereNull('keeper_id'))))
            ->when($request->input('missing') === 'warranty', fn ($q) => $q->held()->whereBetween('warranty_until', $soon))
            ->when(preg_match('/^(\d+)-(\d+)$/', (string) $request->input('added'), $m), fn ($q) => $q->whereBetween('id', [(int) $m[1], (int) $m[2]]))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%' . trim((string) $request->input('q')) . '%';
                $q->where(fn ($w) => $w->where('code', 'like', $term)->orWhere('name', 'like', $term)->orWhere('category', 'like', $term)
                    ->orWhere('serial_number', 'like', $term)->orWhere('brand', 'like', $term)
                    ->orWhereHas('place', fn ($p) => $p->where('name', 'like', $term)));
            });
    }

    public function create(Request $request)
    {
        $item = new Item(['state' => Item::ACTIVE, 'lendable' => false, 'place_id' => (int) $request->input('place') ?: null]);

        return view('admin.equipment.items.form', $this->formData($item, __('Add items')));
    }

    public function store(Request $request)
    {
        $request->validate([
            'how_many' => 'nullable|integer|min:1|max:' . PropertyRegister::MOST_AT_ONCE,
            'serials' => 'nullable|string|max:20000',
        ], ['how_many.*' => __('Add between 1 and :most at a time.', ['most' => PropertyRegister::MOST_AT_ONCE])]);
        $data = $this->validated($request);
        $first = $data['code'];
        unset($data['code']);

        try {
            $items = $this->register->add($data, (int) ($request->input('how_many') ?: 1), $first,
                preg_split('/[\r\n]+/', (string) $request->input('serials')), Auth::guard('web')->id());
        } catch (DeskRefusal $e) {
            return back()->withInput()->withErrors(['code' => $e->getMessage()]);
        }

        Flasher::addSuccess($items->count() === 1
            ? __(':code added. Print its sticker from the list.', ['code' => $items->first()->code])
            : __(':count items added, :first to :last. Print their stickers from the list.', ['count' => $items->count(), 'first' => $items->first()->code, 'last' => $items->last()->code]), __('msg_success'));

        return redirect()->route('admin.equipment.items.index', ['added' => $items->min('id') . '-' . $items->max('id')]);
    }

    public function edit(Item $item)
    {
        return view('admin.equipment.items.form', $this->formData($item, __('Edit :code', ['code' => $item->code])));
    }

    public function update(Request $request, Item $item)
    {
        $data = $this->validated($request, $item);
        $out = $item->openLoan()->exists();
        if ($data['code'] !== $item->code && $out) {
            return back()->withInput()->withErrors(['code' => __('Check :code in before changing its code: its sticker is out with the borrower.', ['code' => $item->code])]);
        }
        if ($data['state'] !== $item->state) {
            if ($out) {
                return back()->withInput()->withErrors(['state' => __(':code is signed out. Check it in at the desk first.', ['code' => $item->code])]);
            }
            if ($item->openRepair()->exists()) {
                return back()->withInput()->withErrors(['state' => __(':code is away for repair. Close the repair on the Repairs page; its state changes by itself.', ['code' => $item->code])]);
            }
        }

        DB::transaction(function () use ($item, $data) {
            $by = Auth::guard('web')->id();
            // A new room or person goes through the register, so the history shows it.
            $this->register->relocate($item, ['place_id' => $data['place_id'], 'keeper_id' => $data['keeper_id']], __('Changed on the item\'s page'), $by);
            $item->update(collect($data)->except(['place_id', 'keeper_id'])->all() + ['updated_by' => $by]);
        });

        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->route('admin.equipment.history.item', $item->id);
    }

    /** The list as an Excel file, with the filters that are on. Costs only for those who manage property. */
    public function export(Request $request)
    {
        $costs = $request->user('web')->can('equipment-manage');
        $items = $this->filtered($request)->with(['place.keeper', 'keeper', 'desk', 'openLoan'])->orderBy('code')->get();
        $head = [__('Code'), __('Item'), __('Kind'), __('Room or lab'), __('Person responsible'), __('Brand and model'), __('Serial number'), __('Condition'), __('State'), __('Can be lent'), __('Date bought'), __('Warranty until'), __('Bought from')];
        if ($costs) {
            $head[] = __('Cost');
        }
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle(__('Property'));
        $sheet->fromArray($head, null, 'A1');
        foreach ($items as $r => $i) {
            $row = [$i->code, $i->name, $i->category, optional($i->place)->name, optional($i->answersFor())->name, $i->brand, $i->serial_number,
                Item::conditionLabels()[$i->condition] ?? '', $i->openLoan ? __('Signed out') : $i->stateLabel(), $i->lendable ? __('Yes') : __('No'),
                optional($i->bought_on)->format('d/m/Y'), optional($i->warranty_until)->format('d/m/Y'), $i->supplier];
            foreach ($row as $c => $v) {
                // Always as text: a name that starts with "=" must not become a formula.
                $sheet->setCellValueExplicitByColumnAndRow($c + 1, $r + 2, (string) $v, DataType::TYPE_STRING);
            }
            if ($costs && $i->cost !== null) {
                $sheet->setCellValueByColumnAndRow(count($row) + 1, $r + 2, (float) $i->cost);
            }
        }
        $last = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        foreach (range(1, count($head)) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => IOFactory::createWriter($book, 'Xlsx')->save('php://output'),
            'property-' . today()->format('Y-m-d') . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function destroy(Item $item)
    {
        if ($item->openLoan()->exists()) {
            Flasher::addError(__(':code is out. Check it in before removing it.', ['code' => $item->code]), __('msg_error'));

            return back();
        }
        if ($item->openRepair()->exists()) {
            Flasher::addError(__(':code is away for repair. Close the repair first.', ['code' => $item->code]), __('msg_error'));

            return back();
        }
        // Soft delete: its loans stay in the histories.
        $item->delete();
        Flasher::addSuccess(__(':code removed from the list. Its history is kept.', ['code' => $item->code]), __('msg_success'));

        return redirect()->route('admin.equipment.items.index');
    }

    /** A printable sheet of stickers: the chosen items, or all of them. */
    public function stickers(Request $request)
    {
        $ids = collect(explode(',', (string) $request->input('ids')))->map(fn ($v) => (int) $v)->filter()->all();
        $items = Item::with('desk')->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->whereIn('state', [Item::ACTIVE, Item::MAINTENANCE])->orderBy('code')->get();

        return view('admin.equipment.items.stickers', ['title' => __('Equipment stickers'), 'items' => $items]);
    }

    protected function formData(Item $item, string $title): array
    {
        return [
            'title' => $title,
            'item' => $item,
            'desks' => Desk::orderBy('name')->get(),
            'states' => Item::stateLabels(),
            'assets' => class_exists(FixedAsset::class)
                ? FixedAsset::orderBy('asset_code')->get(['id', 'asset_code', 'name'])
                : collect(),
            'places' => Place::where('status', true)->when($item->place_id, fn ($q) => $q->orWhere('id', $item->place_id))->orderBy('name')->get(),
            'staff' => PropertyPlaceController::staff($item->keeper_id),
            'conditions' => Item::conditionLabels(),
            'kinds' => Item::whereNotNull('category')->distinct()->orderBy('category')->pluck('category')
                ->merge([__('Laptop'), __('Projector'), __('Printer'), __('Microscope'), __('Chair'), __('Table')])->unique()->values(),
        ];
    }

    protected function validated(Request $request, ?Item $item = null): array
    {
        $request->merge(['code' => Item::normaliseCode($request->input('code'))]);

        $request->validate([
            // A new item may leave the code out: the next free one is given to it.
            'code' => [$item ? 'required' : 'nullable', 'string', function ($attribute, $value, $fail) use ($item) {
                if ($item && ($problem = $this->register->codeProblem([$value], $item->id))) {
                    $fail($problem);
                }
            }],
            'name' => 'required|string|max:150',
            'category' => 'nullable|string|max:80',
            'accessories' => 'nullable|string|max:1000',
            'students_may_borrow' => 'nullable|boolean',
            'desk_id' => 'nullable|integer|exists:equipment_desks,id',
            'fixed_asset_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:2000',
            'state' => ['required', Rule::in(Item::STATES)],
            'place_id' => 'nullable|integer|exists:equipment_places,id',
            'keeper_id' => 'nullable|integer|exists:users,id',
            'lendable' => 'nullable|boolean',
            'brand' => 'nullable|string|max:120',
            'serial_number' => ['nullable', 'string', 'max:120', function ($attribute, $value, $fail) use ($item) {
                if ($holder = $this->register->serialHolder($value, $item?->id)) {
                    $fail(__('Serial number :serial is already listed as :code (:name).', ['serial' => $value, 'code' => $holder->code, 'name' => $holder->name]));
                }
            }],
            'condition' => ['nullable', Rule::in(Item::CONDITIONS)],
            'bought_on' => 'nullable|date|before_or_equal:today',
            'cost' => 'nullable|numeric|min:0|max:999999999',
            'supplier' => 'nullable|string|max:150',
            'warranty_until' => 'nullable|date',
        ], [
            'code.required' => __('Every item needs a code.'),
            'name.required' => __('Say what it is.'),
            'bought_on.before_or_equal' => __('The date it was bought cannot be in the future.'),
        ]);

        $accessories = collect(preg_split('/[\r\n,]+/', (string) $request->input('accessories')))
            ->map(fn ($a) => trim($a))->filter()->unique()->take(20)->values()->all();

        return [
            'code' => $request->input('code'),
            'name' => trim($request->input('name')),
            'category' => $request->filled('category') ? trim($request->input('category')) : null,
            'accessories' => $accessories,
            'lendable' => $request->boolean('lendable'),
            'students_may_borrow' => $request->boolean('lendable') && $request->boolean('students_may_borrow'),
            'place_id' => $request->input('place_id') ?: null,
            'keeper_id' => $request->input('keeper_id') ?: null,
            'brand' => trim((string) $request->input('brand')) ?: null,
            'condition' => $request->input('condition') ?: null,
            'bought_on' => $request->input('bought_on') ?: null,
            'cost' => $request->filled('cost') ? $request->input('cost') : null,
            'supplier' => trim((string) $request->input('supplier')) ?: null,
            'warranty_until' => $request->input('warranty_until') ?: null,
            'desk_id' => $request->input('desk_id') ?: null,
            'fixed_asset_id' => $request->input('fixed_asset_id') ?: null,
            'notes' => $request->input('notes'),
            'state' => $request->input('state'),
        ] + ($item ? ['serial_number' => trim((string) $request->input('serial_number')) ?: null] : []);
    }
}
