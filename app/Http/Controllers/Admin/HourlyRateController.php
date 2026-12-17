<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DegreeType;
use App\Models\HourlyRate;
use App\Models\PayrollHourLine;
use App\Models\Program;
use App\Models\Subject;
use App\Services\HourlyRateResolver;
use App\Support\OwnRecord;
use App\User;
use Carbon\Carbon;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The hourly rate card: what staff are paid an hour, by staff member,
 * programme, level, year of study and activity. See HourlyRateResolver for
 * the order in which rates apply.
 */
class HourlyRateController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:payroll-setting');
    }

    public function index(Request $request)
    {
        $data['title'] = __('Hourly rate card');
        $data['route'] = 'admin.hourly-rate';

        $data['rates'] = HourlyRate::with(['user', 'program', 'degreeType'])
            ->orderByDesc('status')
            ->orderByRaw('user_id IS NULL')
            ->orderBy('user_id')
            ->orderBy('program_id')
            ->orderBy('degree_type_id')
            ->orderBy('study_year')
            ->orderBy('activity')
            ->orderByDesc('effective_from')
            ->get();

        $data['used'] = PayrollHourLine::whereIn('hourly_rate_id', $data['rates']->pluck('id'))
            ->selectRaw('hourly_rate_id, count(*) n')->groupBy('hourly_rate_id')->pluck('n', 'hourly_rate_id');

        $data['staff'] = User::where('status', 1)
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['Super Admin']))
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'staff_id', 'first_name', 'last_name', 'salary_type', 'basic_salary']);
        $data['hourlyStaff'] = $data['staff']->where('salary_type', 2)->values();
        $data['programs'] = Program::where('status', 1)->orderBy('title')->get(['id', 'title', 'shortcode', 'degree_type_id']);
        $data['degreeTypes'] = DegreeType::orderBy('sort_order')->orderBy('title')->get(['id', 'title', 'shortcode']);
        $data['activities'] = HourlyRate::ACTIVITIES;
        $data['subjects'] = Subject::where('status', 1)->orderBy('code')->get(['id', 'code', 'title']);
        $data['editing'] = $request->filled('edit') ? HourlyRate::find($request->edit) : null;

        // "Which rate applies?" — the same resolver the payroll uses.
        $data['check'] = null;
        if ($request->filled('check_staff')) {
            $user = User::find($request->check_staff);
            if ($user) {
                $month = Carbon::parse(($request->check_month ?: now()->format('Y-m')) . '-01')->startOfMonth();
                $activity = isset(HourlyRate::ACTIVITIES[$request->check_activity]) ? $request->check_activity : 'lecture';
                $resolver = app(HourlyRateResolver::class);
                $found = $resolver->resolve(
                    $user,
                    $request->check_subject ? (int) $request->check_subject : null,
                    $request->check_program ? (int) $request->check_program : null,
                    $activity,
                    $month
                );
                $data['check'] = $found + [
                    'user' => $user,
                    'month' => $month,
                    'year' => ($request->check_subject && $request->check_program)
                        ? $resolver->studyYear((int) $request->check_subject, (int) $request->check_program)
                        : null,
                ];
            }
        }

        return view('admin.hourly-rate.index', $data);
    }

    public function store(Request $request)
    {
        $values = $this->validated($request);
        $this->notOwn($values['user_id']);
        HourlyRate::create($values + ['status' => 1, 'created_by' => Auth::id()]);

        Flasher::addSuccess(__('The rate was added to the rate card.'), __('msg_success'));

        return redirect()->route('admin.hourly-rate.index');
    }

    public function update(Request $request, $id)
    {
        $rate = HourlyRate::findOrFail($id);
        $values = $this->validated($request, $rate);
        $this->notOwn($rate->user_id, $values['user_id']);

        // A rate already used by payrolls keeps its history: the saved lines
        // keep the rate they were paid at, and changing the conditions of a
        // used rate would make the history read wrongly. Add a new rate with
        // a start date instead.
        $used = PayrollHourLine::where('hourly_rate_id', $rate->id)->exists();
        $conditionsChanged = collect(['user_id', 'degree_type_id', 'program_id', 'study_year', 'activity'])
            ->contains(fn ($f) => (string) $rate->{$f} !== (string) ($values[$f] ?? ''));
        if ($used && $conditionsChanged) {
            Flasher::addError(__('This rate has been used on payrolls, so who it applies to cannot be changed. Add a new rate instead, and switch this one off.'), __('msg_error'));

            return redirect()->back()->withInput();
        }

        $rate->update($values + ['updated_by' => Auth::id()]);
        Flasher::addSuccess(__('The rate was updated. Payrolls already saved keep the rate they were generated with; generate an unpaid one again to use the new rate.'), __('msg_success'));

        return redirect()->route('admin.hourly-rate.index');
    }

    public function toggle($id)
    {
        $rate = HourlyRate::findOrFail($id);
        $this->notOwn($rate->user_id);
        $rate->update(['status' => !$rate->status, 'updated_by' => Auth::id()]);

        Flasher::addSuccess($rate->status ? __('The rate is in use again.') : __('The rate is switched off. Payrolls already saved keep their rates.'), __('msg_success'));

        return redirect()->route('admin.hourly-rate.index');
    }

    public function destroy($id)
    {
        $rate = HourlyRate::findOrFail($id);
        $this->notOwn($rate->user_id);

        if (PayrollHourLine::where('hourly_rate_id', $rate->id)->exists()) {
            Flasher::addError(__('This rate has been used on payrolls and cannot be deleted. Switch it off instead.'), __('msg_error'));

            return redirect()->back();
        }

        $rate->delete();
        Flasher::addSuccess(__('The rate was deleted.'), __('msg_success'));

        return redirect()->route('admin.hourly-rate.index');
    }

    /** A rate that names the signed-in person is their own pay: only a Super Admin sets it. */
    private function notOwn(...$userIds): void
    {
        foreach ($userIds as $userId) {
            if (OwnRecord::locked($userId)) {
                throw ValidationException::withMessages(['rate' => OwnRecord::message()]);
            }
        }
    }

    private function validated(Request $request, ?HourlyRate $current = null): array
    {
        $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'degree_type_id' => 'nullable|integer|exists:degree_types,id',
            'program_id' => 'nullable|integer|exists:programs,id',
            'study_year' => 'nullable|integer|between:1,8',
            'activity' => ['nullable', Rule::in(array_keys(HourlyRate::ACTIVITIES))],
            'rate' => 'required',
            'effective_from' => 'nullable|date',
            'note' => 'nullable|string|max:255',
        ]);

        $rate = str_replace([',', ' '], '', (string) $request->rate);
        if (!is_numeric($rate) || (float) $rate <= 0) {
            throw ValidationException::withMessages(['rate' => __('The rate must be an amount more than 0.')]);
        }

        if ($request->program_id && $request->degree_type_id) {
            throw ValidationException::withMessages(['program_id' => __('Choose a programme or a level, not both: a programme already has its level.')]);
        }

        $values = [
            'user_id' => $request->user_id ?: null,
            'degree_type_id' => $request->degree_type_id ?: null,
            'program_id' => $request->program_id ?: null,
            'study_year' => $request->study_year ?: null,
            'activity' => $request->activity ?: null,
            'rate' => round((float) $rate, 2),
            'effective_from' => $request->effective_from ?: null,
            'note' => trim((string) $request->note) ?: null,
        ];

        $same = HourlyRate::where('status', 1)
            ->when($current, fn ($q) => $q->where('id', '!=', $current->id));
        foreach (['user_id', 'degree_type_id', 'program_id', 'study_year', 'activity', 'effective_from'] as $field) {
            $values[$field] === null ? $same->whereNull($field) : $same->where($field, $values[$field]);
        }
        if ($same->exists()) {
            throw ValidationException::withMessages(['rate' => __('A rate with exactly these conditions and start date is already on the card. Change that one, or give this one a different start date.')]);
        }

        return $values;
    }
}
