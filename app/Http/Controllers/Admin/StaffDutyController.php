<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StaffDuty;
use App\Services\Academic\StaffDuties;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Duties on other lecturers' courses, given on the Staff Assignment page:
 * the records office typing marks, someone filling exam codes, taking exam
 * or class attendance. See App\Services\Academic\StaffDuties.
 */
class StaffDutyController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:staff-assignment-create', ['only' => ['store']]);
        $this->middleware('permission:staff-assignment-delete', ['only' => ['destroy']]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'duties' => 'required|array|min:1',
            'duties.*' => ['required', Rule::in(array_keys(StaffDuties::all()))],
            'faculty_id' => 'required|exists:faculties,id',
            'program_ids' => 'nullable|array',
            'program_ids.*' => 'integer|exists:programs,id',
            'course_ids' => 'nullable|array',
            'course_ids.*' => 'integer|exists:subjects,id',
            'lecturer_keeps_entry' => 'nullable|boolean',
        ]);

        // The narrowest level chosen is what the duty reaches.
        $courses = array_values(array_filter(array_map('intval', $data['course_ids'] ?? [])));
        $programs = array_values(array_filter(array_map('intval', $data['program_ids'] ?? [])));
        if ($courses) {
            $scopes = array_map(fn ($id) => ['subject', $id], $courses);
        } elseif ($programs) {
            $scopes = array_map(fn ($id) => ['program', $id], $programs);
        } else {
            $scopes = [['faculty', (int) $data['faculty_id']]];
        }
        $keeps = $request->boolean('lecturer_keeps_entry');

        DB::transaction(function () use ($data, $scopes, $keeps) {
            foreach ($data['duties'] as $duty) {
                foreach ($scopes as [$type, $id]) {
                    StaffDuty::updateOrCreate(
                        ['user_id' => $data['user_id'], 'duty' => $duty, 'scope_type' => $type, 'scope_id' => $id],
                        ['lecturer_keeps_entry' => $duty === StaffDuties::MARKS ? $keeps : true, 'created_by' => Auth::guard('web')->id()]
                    );
                }
            }
        });
        StaffDuties::flush();

        Flasher::addSuccess(__('Duty given.'), __('msg_success'));
        $this->warnOverlap((int) $data['user_id']);

        return redirect()->route('admin.staff-assignment.index');
    }

    public function destroy(StaffDuty $staffDuty)
    {
        $staffDuty->delete();
        StaffDuties::flush();
        Flasher::addSuccess(__('Duty removed.'), __('msg_success'));

        return redirect()->route('admin.staff-assignment.index');
    }

    /** Filling exam codes and typing final marks for the same courses lets one person tell whose script is whose. */
    protected function warnOverlap(int $userId): void
    {
        $overlap = StaffDuties::codesAndMarksOverlap($userId);
        if ($overlap) {
            Flasher::addWarning(__('This person now fills exam codes and types marks for :what. The codes keep final scripts anonymous; with both duties they can tell whose script is whose.', ['what' => implode(__(' and '), $overlap)]), __('msg_warning'));
        }
    }
}
