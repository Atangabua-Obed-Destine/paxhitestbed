<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Equipment\PropertyReports;
use App\Support\SheetFile;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** What the school has, what went wrong with it, and who used the supplies. */
class PropertyReportController extends Controller
{
    public function __construct(protected PropertyReports $reports)
    {
        $this->middleware('permission:equipment-view|equipment-desk|equipment-manage|supply-view|supply-store|supply-approve');
    }

    public function show(Request $request)
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'what' => 'nullable|string|max:20', 'file' => 'nullable']);
        $me = Auth::guard('web')->user();
        $tabs = array_filter([
            'property' => $me->canAny(['equipment-view', 'equipment-desk', 'equipment-manage']) ? __('What the school has') : null,
            'events' => $me->canAny(['equipment-view', 'equipment-desk', 'equipment-manage']) ? __('Lost, repaired and lent') : null,
            'supplies' => $me->canAny(['supply-view', 'supply-store', 'supply-approve']) ? __('Supplies used') : null,
        ]);
        $what = isset($tabs[$request->input('what')]) ? $request->input('what') : array_key_first($tabs);
        $to = Carbon::parse($request->input('to') ?: today())->endOfDay();
        $from = Carbon::parse($request->input('from') ?: $to->copy()->subYear()->addDay())->startOfDay();
        $tables = $this->reports->{$what}($from, $to, $me);

        if ($request->filled('file')) {
            $t = $tables[(int) $request->input('file')] ?? abort(404);

            return SheetFile::download($t['head'], array_map(fn ($r) => array_map(fn ($v) => is_int($v) ? (float) $v : $v, $r), $t['rows']), $t['file'] . '-' . today()->format('Y-m-d'), $t['title']);
        }

        return view('admin.equipment.reports', [
            'title' => __('Property reports'), 'tabs' => $tabs, 'what' => $what, 'from' => $from, 'to' => $to, 'tables' => $tables,
        ]);
    }
}
