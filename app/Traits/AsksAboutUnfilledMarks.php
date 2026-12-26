<?php

namespace App\Traits;

use App\Services\Academic\UnfilledMarks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Before results move on (submitted, checked, approved, published): if students
 * have no mark, nothing is changed and the answer is a page with their names
 * (exam-publishing/unfilled-review). The person then fills the marks, leaves
 * those courses out, or goes on and says why. The names and the reason stay in
 * the course's workflow history. The page is the answer itself, not a message
 * kept for the next page: a background request could use that up first.
 */
trait AsksAboutUnfilledMarks
{
    /** null: go on. Otherwise the answer to send back. */
    protected function askAboutUnfilled(Request $request, string $to, Collection $rows, int $typeId, int $courses = 1, int $open = 1): ?Response
    {
        $back = $this->wayBack($request);
        if ($rows->isEmpty()) {
            return null;
        }
        $sign = UnfilledMarks::sign($rows, $to);
        $reason = $this->unfilledReason($request);
        $asked = (string) $request->input('unfilled_ok');
        if ($asked !== '' && hash_equals($sign, $asked) && mb_strlen($reason) >= 5) {
            return null;
        }
        $problem = $asked === '' ? null : (hash_equals($sign, $asked) ? __('Say in a few words why the results go on without these marks.') : __('The list of students without a mark has changed. Look at it again.'));

        $programs = DB::table('programs')->whereIn('id', $rows->pluck('program')->unique())->get(['id', 'title', 'faculty_id'])->keyBy('id');
        $semesters = DB::table('semesters')->whereIn('id', $rows->pluck('semester')->unique())->pluck('title', 'id');
        $list = $rows->groupBy(fn ($r) => $r->subject . ':' . $r->program . ':' . $r->semester)->map(function ($of) use ($programs, $semesters, $typeId) {
            $r = $of->first();
            $sheet = $of->flatMap(fn ($x) => array_column($x->missing, 'id'))->unique();

            return [
                'code' => $r->code, 'title' => $r->title, 'class' => trim(optional($programs->get($r->program))->title . ' · ' . ($semesters[$r->semester] ?? ''), ' ·'), 'count' => $of->count(),
                'students' => $of->map(fn ($x) => ['name' => $x->name, 'matricule' => $x->matricule, 'missing' => array_map(fn ($m) => $m->title . ': ' . $m->why, $x->missing)])->all(),
                'sheet' => route('admin.exam-marking.index', ['faculty' => optional($programs->get($r->program))->faculty_id ?: 0, 'program' => $r->program, 'session' => $r->session,
                    'semester' => $r->semester, 'section' => 0, 'subject' => $r->subject, 'type' => $sheet->contains($typeId) ? $typeId : $sheet->first()]),
            ];
        })->values();

        return response()->view('admin.exam-publishing.unfilled-review', ['title' => __('Students without a mark'), 'route' => 'admin.exam-publishing', 'review' => [
            'problem' => $problem, 'back' => $back, 'to' => $to, 'sign' => $sign, 'reason' => $reason, 'action' => $request->url(), 'students' => $rows->unique('enrol')->count(),
            'courses' => $list->all(), 'whole' => max(0, $courses - $open),
            'input' => $request->except(['_token', 'unfilled_ok', 'unfilled_reason', 'unfilled_skip', 'unfilled_back']),
        ]]);
    }

    /** The page the action was started from. Answers sent from the review page go back there too, not to the review. */
    protected function wayBack(Request $request): string
    {
        $given = $request->input('unfilled_back');
        if (is_string($given) && str_starts_with($given, $request->getSchemeAndHttpHost() . '/')) {
            $request->headers->set('referer', $given);
        }

        return url()->previous();
    }

    protected function unfilledReason(Request $request): string
    {
        $reason = $request->input('unfilled_reason');

        return is_string($reason) ? mb_substr(trim($reason), 0, 300) : '';
    }

    /** The note kept in the history: what was typed, then who had no mark and why it went on. */
    protected function unfilledNote(?string $notes, Collection $rows, Request $request): ?string
    {
        if ($rows->isEmpty()) {
            return $notes;
        }

        return trim($notes . "\n" . trans_choice('{1} Went on with 1 student without a mark.|[2,*] Went on with :count students without a mark.', $rows->count(), ['count' => $rows->count()])
            . ' ' . __('Reason: :reason', ['reason' => $this->unfilledReason($request)]) . "\n" . $rows->map(fn ($r) => UnfilledMarks::line($r))->implode("\n"));
    }
}
