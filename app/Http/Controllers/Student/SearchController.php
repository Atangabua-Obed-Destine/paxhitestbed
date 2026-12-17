<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\EBook;
use App\Models\Notice;
use App\Models\StudentEnroll;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The part of the portal's search the page cannot do by itself.
 *
 * The screens are on the page already (StudentNav::searchable) and are found
 * as the student types. This looks in what the student has: the courses of the
 * enrolment they are looking at, the notices sent to them, and the e-library.
 */
class SearchController extends Controller
{
    private const PER_GROUP = 6;

    public function index(Request $request): JsonResponse
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 60));

        if (mb_strlen($q) < 2) {
            return response()->json(['groups' => []]);
        }

        $student = Auth::guard('student')->user();
        $enrollment = StudentEnroll::where('id', session('selected_enrollment_id'))
            ->where('student_id', $student->id)
            ->first();

        // Every word has to be there, in any order and in either column.
        $words = preg_split('/\s+/u', $q, 6, PREG_SPLIT_NO_EMPTY);
        $matching = function ($query, array $columns) use ($words) {
            foreach ($words as $word) {
                $like = '%' . addcslashes($word, '%_\\') . '%';
                $query->where(function ($w) use ($columns, $like) {
                    foreach ($columns as $column) {
                        $w->orWhere($column, 'like', $like);
                    }
                });
            }

            return $query;
        };

        $courses = $enrollment
            ? $matching($enrollment->subjects(), ['subjects.code', 'subjects.title'])
                ->orderBy('subjects.code')->limit(self::PER_GROUP)->get()
                ->map(fn ($s) => [
                    'label' => $s->code . ' ' . $s->title,
                    'note' => __('Past classes and what was taught'),
                    'icon' => 'fas fa-book',
                    'url' => route('student.class-hub.history', ['subject_id' => $s->id]),
                ])
            : collect();

        // The notice board's own rule: published, sent to this student, and
        // for this programme or for all.
        $notices = $matching(Notice::where('status', '1')->where('date', '<=', today()), ['title'])
            ->when($enrollment, fn ($n) => $n->where(fn ($w) => $w
                ->where('program_id', $enrollment->program_id)
                ->orWhereNull('program_id')
                ->orWhere('program_id', 0)))
            ->whereHas('students', fn ($s) => $s->where('noticeable_id', $student->id)
                ->where('noticeable_type', \App\Models\Student::class))
            ->orderByDesc('date')->limit(self::PER_GROUP)->get()
            ->map(fn ($n) => [
                'label' => $n->title,
                'note' => $n->date ? date('d/m/Y', strtotime($n->date)) : '',
                'icon' => 'fas fa-bullhorn',
                'url' => route('student.notice.show', $n->id),
            ]);

        $books = $matching(EBook::where('status', 1), ['title', 'authors'])
            ->orderBy('title')->limit(self::PER_GROUP)->get()
            ->map(fn ($b) => [
                'label' => $b->title,
                'note' => $b->authors_list,
                'icon' => 'fas fa-book-reader',
                'url' => route('student.e-library.show', $b->id),
            ]);

        $groups = collect([
            [__('My courses'), $courses],
            [trans_choice('module_notice', 2), $notices],
            [__('Library books'), $books],
        ])->filter(fn ($g) => $g[1]->isNotEmpty())
            ->map(fn ($g) => ['label' => $g[0], 'items' => $g[1]->values()])
            ->values();

        return response()->json(['groups' => $groups]);
    }
}
