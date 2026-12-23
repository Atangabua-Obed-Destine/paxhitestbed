<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Accounting\EntryCheck;
use Illuminate\Http\Request;

/** Asked by the income and expense forms before the figures are confirmed. */
class EntryCheckController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:income-create|income-edit|expense-create|expense-edit');
    }

    public function show(Request $request, EntryCheck $check)
    {
        $data = $request->validate([
            'kind' => 'required|in:income,expense',
            'date' => 'nullable|date',
            'amount' => 'nullable|numeric',
            'title' => 'nullable|string|max:255',
            'category' => 'nullable|integer',
            'ignore' => 'nullable|integer',
        ]);

        // What is on the other side of the sheet is not this person's to see.
        $kind = $data['kind'];
        abort_unless($request->user()->canAny([$kind . '-create', $kind . '-edit']), 403);

        return response()->json($check->look($kind, $data['date'] ?? null, (float) ($data['amount'] ?? 0),
            (string) ($data['title'] ?? ''), isset($data['category']) ? (int) $data['category'] : null,
            isset($data['ignore']) ? (int) $data['ignore'] : null));
    }
}
