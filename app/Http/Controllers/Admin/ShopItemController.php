<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Place;
use App\Models\Shop\Product;
use App\Models\Shop\Setting;
use App\Models\Supply\Supply;
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Shop\Shop;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** What the shop sells and for how much, and the shop's settings. */
class ShopItemController extends Controller
{
    public function __construct(protected Shop $shop)
    {
        $this->middleware('permission:shop-manage', ['only' => ['index', 'create', 'store', 'edit', 'update', 'destroy']]);
        // The accountant chooses where the money is filed.
        $this->middleware('permission:shop-manage|shop-cash', ['only' => ['settings', 'saveSettings']]);
    }

    public function index()
    {
        return view('admin.equipment.shop.items', [
            'title' => __('Items and prices'),
            'products' => Product::with(['sizes' => fn ($q) => $q->withUsable()])->orderByDesc('status')->orderBy('name')->get(),
        ]);
    }

    protected function form(?Product $product)
    {
        $rows = $product ? $product->sizes()->withUsable()->get()->map(fn (Supply $s) => ['id' => $s->id, 'size' => $s->size, 'price' => (int) $s->sale_price, 'sell' => $s->for_sale ? 1 : 0, 'left' => $s->amount($s->usable), 'new' => false])->all() : [];

        return view('admin.equipment.shop.item', [
            'title' => $product ? __('Change :name', ['name' => $product->name]) : __('Add an item to sell'),
            'product' => $product,
            'rows' => old('rows') ? array_map(fn ($r) => $r + (collect($rows)->firstWhere('id', (int) ($r['id'] ?? 0)) ?? []), array_values((array) old('rows'))) : ($rows ?: [[]]),
            'least' => $product?->sizes->first()?->least,
            'places' => Place::where('status', true)->orderByRaw("kind = 'store' desc")->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create()
    {
        return $this->form(null);
    }

    public function edit(Product $product)
    {
        return $this->form($product);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, Product $product)
    {
        return $this->save($request, $product);
    }

    protected function save(Request $request, ?Product $product)
    {
        $request->merge(['name' => trim(preg_replace('/\s+/u', ' ', (string) $request->input('name')))]);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:110', Rule::unique('shop_products', 'name')->ignore($product?->id)],
            'rows' => 'required|array|max:30', 'rows.*.id' => 'nullable|integer', 'rows.*.size' => 'nullable|string|max:30', 'rows.*.price' => 'nullable|string|max:20', 'rows.*.quantity' => 'nullable|string|max:10',
            'least' => 'nullable|numeric|min:0|max:1000000', 'place_id' => 'nullable|integer',
        ], ['name.unique' => __('The shop already has an item with this name.')]);

        return SupplyController::attempt(
            fn () => $this->shop->saveProduct($product, $d['name'], $product ? $request->boolean('status') : true, $request->input('rows'), $d['least'] ?? null, $d['place_id'] ?? null, Auth::guard('web')->user()),
            fn () => redirect()->route('admin.equipment.shop.items.index'), __(':name saved.', ['name' => $d['name']]));
    }

    /** Only what was never sold; its supplies stay in the store. */
    public function destroy(Product $product)
    {
        $gone = DB::transaction(function () use ($product) {
            $ids = Supply::where('shop_product_id', $product->id)->lockForUpdate()->pluck('id');
            if (DB::table('shop_sale_lines')->whereIn('supply_item_id', $ids)->exists()) {
                return false;
            }
            Supply::whereIn('id', $ids)->update(['shop_product_id' => null, 'for_sale' => false, 'sale_price' => null, 'size' => null]);

            return $product->delete();
        });
        $gone ? Flasher::addSuccess(__(':name removed from the shop.', ['name' => $product->name]), __('msg_success'))
            : Flasher::addError(__(':name was already sold, so it stays in the list. Untick "The shop sells it" instead.', ['name' => $product->name]), __('msg_error'));

        return $gone ? redirect()->route('admin.equipment.shop.items.index') : back();
    }

    public function settings()
    {
        $choices = (new BudgetLineChoices())->categories(BudgetLineChoices::INCOME);

        return view('admin.equipment.shop.settings', [
            'title' => __('Shop settings'),
            'setting' => Setting::current()->load('category'),
            // Only categories whose money would really reach the accounts.
            'categories' => $choices->filter(fn ($c) => Shop::notReady((int) $c['id']) === null)->groupBy('heading_label'),
            'notReady' => Shop::notReady(),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $d = $request->validate(['income_category_id' => 'nullable|integer', 'return_days' => 'required|integer|min:0|max:365', 'receipt_note' => 'nullable|string|max:200']);
        if (!empty($d['income_category_id']) && ($why = Shop::notReady((int) $d['income_category_id']))) {
            return back()->withInput()->withErrors(['income_category_id' => $why]);
        }
        Setting::current()->update(['income_category_id' => $d['income_category_id'] ?? null, 'return_days' => $d['return_days'], 'receipt_note' => $d['receipt_note'] ?? null, 'updated_by' => Auth::guard('web')->id()]);
        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->route('admin.equipment.shop.settings');
    }
}
