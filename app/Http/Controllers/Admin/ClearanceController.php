<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Clearance;
use App\Models\Student;
use App\Services\Clearance\Clearances;
use App\Services\Equipment\LoanDesk;
use App\Services\Equipment\ScanResolver;
use App\Services\Mailbox\Members;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Somebody leaves: what they still have, and the paper that says they may go. */
class ClearanceController extends Controller
{
    public function __construct(protected Clearances $clearances, protected Members $members, protected LoanDesk $desk)
    {
        $this->middleware('permission:clearance-view|clearance-give|clearance-manage', ['only' => ['index', 'person', 'paper']]);
        $this->middleware('permission:clearance-give|clearance-manage', ['only' => ['store']]);
        $this->middleware('permission:clearance-manage', ['only' => ['undo']]);
    }

    public function index(Request $request)
    {
        $q = mb_substr(trim((string) $request->input('q')), 0, 100);
        $people = [];
        if ($q !== '') {
            $people = $this->find($q);
            if (count($people) === 1) {
                return redirect()->route('admin.equipment.clearance.person', $people[0]);
            }
            $this->members->load($people);
        }
        $gone = $this->clearances->goneWithThings();
        $recent = Clearance::with('giver', 'undoer')->latest('id')->paginate(25)->withQueryString();
        $this->members->load(array_merge(array_column($gone, 'member'), $recent->map(fn ($c) => $c->person())->all()));

        return view('admin.equipment.clearance.index', [
            'title' => __('Clearance'), 'q' => $q, 'members' => $this->members,
            'people' => $people, 'gone' => $gone, 'recent' => $recent,
        ]);
    }

    /** By card, matricule or name; people who already left as well, since they are the ones who come. */
    protected function find(string $q): array
    {
        $hit = app(ScanResolver::class)->resolve($q, 'clearance');
        if ($hit && $hit['kind'] === 'person') {
            return [$hit['member']];
        }
        $words = array_slice(array_filter(preg_split('/\s+/', $q), fn ($w) => mb_strlen($w) >= 2), 0, 4);
        if (mb_strlen($q) < 3 || !$words) {
            return [];
        }
        $named = function ($query) use ($words) {
            foreach ($words as $w) {
                $like = '%' . addcslashes($w, '%_\\') . '%';
                $query->where(fn ($x) => $x->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like));
            }
        };

        return array_merge(
            Student::where($named)->orderByRaw('status = 1 desc')->orderBy('first_name')->limit(20)->pluck('id')->map(fn ($id) => [Members::STUDENT, $id])->all(),
            User::where($named)->orderByRaw('status = 1 desc')->orderBy('first_name')->limit(10)->pluck('id')->map(fn ($id) => [Members::STAFF, $id])->all()
        );
    }

    public function person(string $type, int $id)
    {
        $person = $this->desk->describe([$type, $id]);
        abort_unless($person['found'], 404);
        $me = Auth::guard('web')->user();
        $open = $this->clearances->open([$type, $id]);
        $last = $this->clearances->last([$type, $id]);

        return view('admin.equipment.clearance.person', [
            'title' => __('Clearance of :name', ['name' => $person['name']]),
            'person' => $person,
            'open' => $this->clearances->readableBy($me, $open),
            'last' => $last,
            'fresh' => Clearances::fresh($last),
            'self' => $type === Members::STAFF && $id === (int) $me->id,
            'reasons' => Clearance::reasonsFor($type),
            'before' => Clearance::with('giver', 'undoer')->of([$type, $id])->latest('id')->get(),
        ]);
    }

    public function store(Request $request, string $type, int $id)
    {
        $request->validate([
            'reason' => ['required', Rule::in(array_keys(Clearance::reasonsFor($type)))],
            'note' => 'nullable|string|max:250',
            'because' => 'nullable|string|max:250',
        ], ['reason.required' => __('Choose why this person leaves.')]);

        return SupplyController::attempt(
            fn () => $this->clearances->give([$type, $id], $request->input('reason'), $request->input('note'), $request->input('because'), Auth::guard('web')->user()),
            fn ($c) => redirect()->route('admin.equipment.clearance.person', [$type, $id]), __('Clearance given. Print the paper and sign it.'));
    }

    public function paper(Clearance $clearance)
    {
        return view('admin.equipment.clearance.paper', [
            'title' => __('Clearance :no', ['no' => $clearance->number()]),
            'c' => $clearance->load('giver', 'undoer'),
            'person' => $this->desk->describe($clearance->person()),
            'school' => \App\Models\Setting::where('status', '1')->first(),
        ]);
    }

    public function undo(Request $request, Clearance $clearance)
    {
        $request->validate(['why' => 'required|string|min:5|max:250'], ['why.*' => __('Say why this clearance is cancelled.')]);

        return SupplyController::attempt(fn () => $this->clearances->undo($clearance, trim($request->input('why')), Auth::guard('web')->user()),
            fn () => redirect()->route('admin.equipment.clearance.person', $clearance->person()), __('Clearance :no is cancelled. The paper is no longer good.', ['no' => $clearance->number()]));
    }
}
