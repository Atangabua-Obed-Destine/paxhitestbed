<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Check;
use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Move;
use App\Models\Equipment\Place;
use App\Models\Equipment\Repair;
use App\Models\Supply\Ask;
use App\Models\Supply\Count;
use App\Models\Supply\Supply;
use App\Support\PropertyGuide;
use Illuminate\Support\Facades\Auth;

/** The front page of Stores and property, and its guide. */
class PropertyController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage|supply-view|supply-request|supply-store|supply-approve|shop-sell|shop-manage|shop-cash|clearance-view|clearance-give|clearance-manage');
    }

    public function home()
    {
        $me = Auth::guard('web')->user();
        $supplies = [
            'property' => $me->canAny(['equipment-view', 'equipment-desk', 'equipment-manage']),
            's' => $me->canAny(['supply-view', 'supply-store', 'supply-approve']) ? SupplyController::numbers() + [
                'waiting' => Ask::where('state', Ask::WAITING)->count(),
                'to_give' => Ask::where('state', Ask::APPROVED)->count(),
                'counts' => Count::where('state', Count::WAITING)->count(),
            ] : null,
            'mine' => $me->canAny(['supply-request', 'supply-store', 'supply-approve'])
                ? Ask::with('lines.supply')->where('asked_by', $me->id)->latest('id')->limit(5)->get() : null,
        ];
        $supplies['shop'] = $me->canAny(['shop-sell', 'shop-manage', 'shop-cash']) ? ShopTillController::numbers() + [
            'events' => ShopEventController::numbers(),
            'till' => $me->can('shop-sell') ? \App\Models\Shop\Till::openOf($me->id) : null,
            'today' => $me->canAny(['shop-manage', 'shop-cash']) ? (float) \App\Models\Shop\Sale::where('created_at', '>=', today())->sum('total') - (float) \App\Models\Shop\Giveback::where('created_at', '>=', today())->sum('amount') : null,
            'items' => \App\Models\Shop\Product::where('status', true)->count(),
            'not_ready' => $me->canAny(['shop-manage', 'shop-cash']) ? \App\Services\Shop\Shop::notReady() : null,
        ] : null;
        $supplies['clearance'] = $me->canAny(['clearance-view', 'clearance-give', 'clearance-manage']) ? count(app(\App\Services\Clearance\Clearances::class)->goneWithThings()) : null;
        if (!$supplies['property']) {
            return view('admin.equipment.home', $supplies + ['title' => __('Stores and property')]);
        }

        $held = Item::held();
        $numbers = [
            'items' => (clone $held)->count(),
            'out' => Loan::open()->count(),
            'overdue' => Loan::overdue()->count(),
            'repair' => Item::where('state', Item::MAINTENANCE)->count(),
            'repair_late' => Repair::open()->whereDate('expected_on', '<', today())->count(),
            'warranty' => (clone $held)->whereBetween('warranty_until', [today()->toDateString(), today()->addDays(60)->toDateString()])->count(),
            'no_place' => (clone $held)->whereNull('place_id')->count(),
            'no_keeper' => (clone $held)->whereNull('keeper_id')
                ->where(fn ($q) => $q->whereNull('place_id')->orWhereHas('place', fn ($p) => $p->whereNull('keeper_id')))->count(),
            'follow' => Loan::where('follow_up', true)->whereNull('follow_up_cleared_at')->count(),
            'lost' => Item::where('state', Item::LOST)->count(),
            'checks' => Check::where('state', Check::WAITING)->count(),
            'unchecked' => RoomCheckController::rooms()->filter(fn ($p) => $p->items_count && !$p->last_check?->gt(now()->subYear()))->count(),
        ];

        // Ticked off by what is really in the system, not by clicking.
        $steps = [
            ['done' => Place::exists(), 'topic' => 'rooms', 'title' => __('Add your labs, classrooms and offices'), 'text' => __('So every item has a place, and somebody who answers for it.'), 'to' => route('admin.equipment.places.index'), 'go' => __('Add rooms')],
            ['done' => Item::exists(), 'topic' => 'add', 'title' => __('Add what the school owns'), 'text' => __('Type items one kind at a time, or bring your whole list in from Excel.'), 'to' => route('admin.equipment.items.create'), 'go' => __('Add items'), 'also' => [route('admin.equipment.import'), __('Bring in an Excel list')]],
            ['done' => Item::whereNotNull('place_id')->exists() && $numbers['no_place'] === 0, 'topic' => 'move', 'title' => __('Give every item a room'), 'text' => $numbers['no_place'] ? trans_choice(':count item has no room yet.|:count items have no room yet.', $numbers['no_place'], ['count' => $numbers['no_place']]) : __('Items without a room show up here.'), 'to' => route('admin.equipment.items.index', ['missing' => 'place']), 'go' => __('Show them')],
            ['done' => Loan::exists(), 'topic' => 'lend', 'title' => __('Print the stickers and lend the first item'), 'text' => __('Stick a code on each item. Then scan an ID card and a sticker to sign it out.'), 'to' => route('admin.equipment.items.index'), 'go' => __('Print stickers')],
        ];

        if ($me->can('supply-store')) {
            $steps[] = ['done' => Supply::exists(), 'topic' => 'supply-add', 'title' => __('List what is used up: paper, chalk, gloves'), 'text' => __('Say how many are left today. The system then counts for you and warns you in time.'), 'to' => route('admin.equipment.supplies.create'), 'go' => __('Add supplies'), 'also' => [route('admin.equipment.supplies.import'), __('Bring in an Excel list')]];
        }

        return view('admin.equipment.home', $supplies + [
            'title' => __('Stores and property'),
            'n' => $numbers,
            'steps' => $steps,
            'left' => collect($steps)->where('done', false)->count(),
            'moves' => Move::with('item', 'toPlace', 'toKeeper', 'mover')->latest('id')->limit(6)->get(),
            'places' => Place::with('keeper')->withCount(['items' => fn ($q) => $q->held()])->where('status', true)->orderByDesc('items_count')->orderBy('name')->limit(8)->get(),
        ]);
    }

    public function guide()
    {
        return view('admin.equipment.guide', [
            'title' => __('Guide to stores and property'),
            'topics' => PropertyGuide::topicsFor(Auth::guard('web')->user()),
        ]);
    }
}
