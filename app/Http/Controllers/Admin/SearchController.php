<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Student;
use App\Models\Subject;
use App\Services\StaffAssignmentService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * The part of the staff search the page cannot do by itself.
 *
 * The screens are in the sidebar already and are found as the person types
 * (public/dashboard/js/workspace.js). This looks for people and courses.
 *
 * Nothing is shown here that the person could not find in the list it comes
 * from: each kind asks for the permission its own screen asks for, and keeps
 * to the rows that screen shows.
 */
class SearchController extends Controller
{
    private const PER_GROUP = 6;

    /** What each kind's own list and record screens ask for. */
    private const STUDENT = ['student-view', 'student-create', 'student-edit', 'student-delete'];
    private const STAFF = ['user-view', 'user-create', 'user-edit', 'user-delete'];
    private const COURSE = ['subject-view', 'subject-create', 'subject-edit', 'subject-delete'];
    private const APPLICATION = ['application-view', 'application-create', 'application-edit', 'application-delete'];

    /**
     * The kinds of record this person can look for, named for the search box.
     *
     * @return array<string, string>
     */
    public static function kinds(?User $user): array
    {
        if (!$user) {
            return [];
        }

        return array_filter([
            'students' => $user->canAny(self::STUDENT) || $user->can('fees-student-report')
                ? trans_choice('module_student', 2) : null,
            'staff' => $user->canAny(self::STAFF) ? trans_choice('module_staff', 1) : null,
            // A course opens on the course list, which asks for the import right as well.
            'courses' => $user->canAny(self::COURSE) && $user->can('subject-import') ? trans_choice('module_subject', 2) : null,
            'applications' => $user->canAny(self::APPLICATION) ? trans_choice('module_application', 2) : null,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 60));

        if (mb_strlen($q) < 2) {
            return response()->json(['groups' => []]);
        }

        $words = preg_split('/\s+/u', $q, 6, PREG_SPLIT_NO_EMPTY);

        $groups = collect(self::kinds(Auth::guard('web')->user()))
            ->map(fn ($label, $kind) => ['label' => $label, 'items' => $this->{$kind}($words)->values()])
            ->filter(fn ($group) => $group['items']->isNotEmpty())
            ->values();

        return response()->json(['groups' => $groups]);
    }

    /** Every word has to be there, in any order and in any of the columns. */
    private function matching($query, array $words, array $columns, ?callable $also = null)
    {
        foreach ($words as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $query->where(function ($w) use ($columns, $like, $also) {
                foreach ($columns as $column) {
                    $w->orWhere($column, 'like', $like);
                }
                if ($also) {
                    $also($w, $like);
                }
            });
        }

        return $query;
    }

    private function students(array $words): Collection
    {
        $record = Auth::guard('web')->user()->canAny(self::STUDENT);

        // Someone who may see a student's fees but not the student's record
        // finds them by name or matricule, and opens the fees.
        $columns = $record
            ? ['first_name', 'last_name', 'student_id', 'email', 'phone']
            : ['first_name', 'last_name', 'student_id'];

        return $this->matching(
            Student::where('status', '1'),
            $words,
            $columns,
            fn ($w, $like) => $w->orWhereHas('studentEnrolls', fn ($e) => $e->where('matricule', 'like', $like))
        )
            ->with(['studentEnrolls' => fn ($e) => $e->with('program:id,title,shortcode')->orderByDesc('id')])
            ->orderBy('first_name')->orderBy('last_name')->limit(self::PER_GROUP)->get()
            ->map(function (Student $s) use ($record) {
                $latest = $s->studentEnrolls->first();
                $matricule = $latest?->matricule ?: $s->student_id;

                return [
                    'label' => trim($s->first_name . ' ' . $s->last_name),
                    'note' => implode(' · ', array_filter([$matricule, $latest?->program?->shortcode ?: $latest?->program?->title])),
                    'url' => $record
                        ? route('admin.student.show', $s->id)
                        : route('admin.fees-student.report', ['student_id' => $matricule]),
                ];
            });
    }

    private function staff(array $words): Collection
    {
        // The staff list leaves these accounts out; so does this.
        return $this->matching(
            User::whereDoesntHave('roles', fn ($r) => $r->whereIn('name', ['Super Admin', 'Admin'])),
            $words,
            ['first_name', 'last_name', 'staff_id', 'email', 'phone']
        )
            ->with(['designation:id,title', 'department:id,title'])
            ->orderByDesc('status')->orderBy('first_name')->orderBy('last_name')->limit(self::PER_GROUP)->get()
            ->map(fn (User $u) => [
                'label' => $u->name,
                'note' => implode(' · ', array_filter([$u->staff_id, $u->designation?->title ?: $u->department?->title])),
                'url' => route('admin.user.show', $u->id),
            ]);
    }

    private function courses(array $words): Collection
    {
        // A course has no page of its own: the course list opens on it.
        return $this->matching(StaffAssignmentService::filterCourses(Subject::query()), $words, ['code', 'title'])
            ->orderBy('code')->limit(self::PER_GROUP)->get()
            ->map(fn (Subject $s) => [
                'label' => trim($s->code . ' ' . $s->title),
                'note' => $s->credit_hour ? $s->credit_hour . ' ' . mb_strtolower(__('field_credits')) : '',
                'url' => route('admin.subject.index', ['find' => $s->code]),
            ]);
    }

    private function applications(array $words): Collection
    {
        return $this->matching(Application::query(), $words, ['first_name', 'last_name', 'registration_no', 'email', 'phone'])
            ->with('program:id,title,shortcode')
            ->orderByDesc('id')->limit(self::PER_GROUP)->get()
            ->map(fn (Application $a) => [
                'label' => trim($a->first_name . ' ' . $a->last_name),
                'note' => implode(' · ', array_filter([$a->registration_no, $a->program?->shortcode ?: $a->program?->title])),
                'url' => route('admin.application.show', $a->id),
            ]);
    }
}
