<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\Session;
use App\Models\StudentEnroll;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Catches up a year whose fees were never raised, and moves payments that were
 * recorded for it but filed under the student's previous year.
 *
 * 1. RAISE. Every active student of the current academic year whose year's
 *    instalments are missing gets them, by AnnualFeeAssignment (Year 1's fee
 *    setup where the year has none). On paxhi.org: the 36 Year 2 students of
 *    2026/2027, charged nothing when they progressed.
 *
 * 2. MOVE. A paid tuition fee on an earlier year's enrolment moves to the
 *    matching fee of the current year only when every one of these holds:
 *      - a member of staff created it on an admin screen (deliberate), not the
 *        system;
 *      - it was created after the current year began;
 *      - the student's earlier year is otherwise fully paid, so it cannot be a
 *        late payment for that year;
 *      - the student has the same instalment unpaid this year, asking at least
 *        as much as was paid.
 *    Anything else is listed and left alone.
 */
class AcademicYearFeeCatchUp
{
    public function __construct(protected AnnualFeeAssignment $annual, protected FeeDuplicateRepair $repair)
    {
    }

    public function currentSession(): ?Session
    {
        return Session::where('current', 1)->where('status', 1)->first();
    }

    /** Tuition categories: those the programme fee setup charges. */
    public function tuitionCategories(): array
    {
        return DB::table('program_semester_fees')->distinct()->pluck('fees_category_id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return Collection<int, array{enrollment: StudentEnroll, missing: Collection}> */
    public function toRaise(): Collection
    {
        $session = $this->currentSession();
        if (!$session) {
            return collect();
        }

        return StudentEnroll::with(['semester', 'student', 'program'])
            ->where('session_id', $session->id)->where('status', '1')
            ->whereHas('semester', fn ($q) => $q->where('is_resit', 0))
            ->whereHas('student', fn ($q) => $q->where('status', '1'))
            ->orderBy('id')->get()
            ->map(fn ($e) => ['enrollment' => $e, 'missing' => $this->annual->plan($e)->where('exists', false)->values()])
            ->filter(fn ($r) => $r['missing']->isNotEmpty())
            ->values();
    }

    /**
     * Paid tuition fees filed under an earlier year, each with its verdict.
     *
     * @return Collection<int, array{fee: Fee, move: bool, reason: string, target_category: int}>
     */
    public function misfiled(): Collection
    {
        $session = $this->currentSession();
        if (!$session || !$session->start_date) {
            return collect();
        }
        $tuition = $this->tuitionCategories();

        $fees = Fee::with(['studentEnroll.student', 'category'])
            ->where('status', '<>', 3)->where('paid_amount', '>', 0)
            ->whereIn('category_id', $tuition)
            ->where('created_at', '>=', $session->start_date)
            ->whereHas('studentEnroll', fn ($q) => $q->where('session_id', '<>', $session->id))
            ->whereHas('studentEnroll', fn ($q) => $q->whereIn('student_id',
                StudentEnroll::where('session_id', $session->id)->where('status', '1')->select('student_id')))
            ->orderBy('id')->get();

        return $fees->map(function (Fee $fee) use ($session, $tuition) {
            $verdict = $this->judge($fee, $session, $tuition);

            return ['fee' => $fee] + $verdict;
        });
    }

    protected function judge(Fee $fee, Session $session, array $tuition): array
    {
        $created = DB::table('audit_logs')->where('auditable_type', 'like', '%Fee')->where('auditable_id', $fee->id)
            ->where('event', 'created')->orderBy('id')->first();
        if (!$created || $created->user_type !== 'App\\User' || !str_contains((string) $created->url, '/admin/')) {
            return ['move' => false, 'reason' => 'created by the system, not entered by staff (' . ($created->url ?? 'no audit record') . ')'];
        }

        $enrol = $fee->studentEnroll;
        $owedThen = (float) DB::table('fees as f')->join('student_enrolls as e', 'e.id', '=', 'f.student_enroll_id')
            ->where('e.student_id', $enrol->student_id)->where('e.session_id', $enrol->session_id)
            ->where('f.id', '<>', $fee->id)->where('f.status', '<>', 3)->whereIn('f.category_id', $tuition)
            ->selectRaw('COALESCE(SUM(GREATEST(f.fee_amount - f.discount_amount + f.fine_amount - f.paid_amount, 0)), 0) v')->value('v');
        if ($owedThen > 0.005) {
            return ['move' => false, 'reason' => 'the student still owed ' . number_format($owedThen) . ' on that year: it may be a late payment for it'];
        }

        $target = $this->target($fee, $session);
        if (!$target) {
            return ['move' => false, 'reason' => 'no unpaid ' . optional($fee->category)->title . ' this year to move it to'];
        }
        $net = ((float) $target->fee_amount - (float) $target->discount_amount) + (float) $target->fine_amount;
        if ((float) $fee->paid_amount > $net + 0.005) {
            return ['move' => false, 'reason' => 'paid ' . number_format($fee->paid_amount) . ', more than this year\'s fee asks (' . number_format($net) . ')'];
        }

        return ['move' => true, 'reason' => 'entered by ' . $this->userName($created->user_id) . ' on ' . substr($created->created_at, 0, 10) . '; earlier year fully paid', 'target' => $target];
    }

    /** The same instalment this year, unpaid. */
    public function target(Fee $fee, Session $session): ?Fee
    {
        $now = StudentEnroll::where('student_id', $fee->studentEnroll->student_id)->where('program_id', $fee->studentEnroll->program_id)
            ->where('session_id', $session->id)->pluck('id');

        return Fee::whereIn('student_enroll_id', $now)->where('category_id', $fee->category_id)
            ->where('status', '<>', 3)->where('paid_amount', 0)->orderBy('id')->first();
    }

    public function move(Fee $fee, int $by): ?Fee
    {
        $session = $this->currentSession();
        $from = Fee::lockForUpdate()->findOrFail($fee->id);
        $to = $this->target($from, $session);
        if (!$to) {
            return null;
        }
        $to = Fee::lockForUpdate()->findOrFail($to->id);
        $was = $from->studentEnroll->session->title ?? 'an earlier year';
        $paid = number_format((float) $from->paid_amount);

        $this->repair->movePayment(
            $to, $from, $by,
            "Payment of {$paid} on " . substr((string) $from->pay_date, 0, 10) . " moved here from fee #{$from->id}, where it had been filed under {$was}.",
            "Cancelled: a {$session->title} payment of {$paid} filed under {$was}; moved to #{$to->id} on the {$session->title} enrolment.",
            "Moved from fee #{$from->id} ({$was}) to the {$session->title} fee"
        );

        return $to->fresh();
    }

    protected function userName($id): string
    {
        $u = DB::table('users')->where('id', $id)->first();

        return $u ? trim($u->first_name . ' ' . $u->last_name) : "user $id";
    }
}
