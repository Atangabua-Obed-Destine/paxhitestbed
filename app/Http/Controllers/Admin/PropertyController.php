<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Move;
use App\Models\Equipment\Place;
use App\Models\Equipment\Repair;
use App\Support\PropertyGuide;
use Illuminate\Support\Facades\Auth;

/** The front page of Stores and property, and its guide. */
class PropertyController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage');
    }

    public function home()
    {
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
        ];

        // Ticked off by what is really in the system, not by clicking.
        $steps = [
            ['done' => Place::exists(), 'topic' => 'rooms', 'title' => __('Add your labs, classrooms and offices'), 'text' => __('So every item has a place, and somebody who answers for it.'), 'to' => route('admin.equipment.places.index'), 'go' => __('Add rooms')],
            ['done' => Item::exists(), 'topic' => 'add', 'title' => __('Add what the school owns'), 'text' => __('Type items one kind at a time, or bring your whole list in from Excel.'), 'to' => route('admin.equipment.items.create'), 'go' => __('Add items'), 'also' => [route('admin.equipment.import'), __('Bring in an Excel list')]],
            ['done' => Item::whereNotNull('place_id')->exists() && $numbers['no_place'] === 0, 'topic' => 'move', 'title' => __('Give every item a room'), 'text' => $numbers['no_place'] ? trans_choice(':count item has no room yet.|:count items have no room yet.', $numbers['no_place'], ['count' => $numbers['no_place']]) : __('Items without a room show up here.'), 'to' => route('admin.equipment.items.index', ['missing' => 'place']), 'go' => __('Show them')],
            ['done' => Loan::exists(), 'topic' => 'lend', 'title' => __('Print the stickers and lend the first item'), 'text' => __('Stick a code on each item. Then scan an ID card and a sticker to sign it out.'), 'to' => route('admin.equipment.items.index'), 'go' => __('Print stickers')],
        ];

        return view('admin.equipment.home', [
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
