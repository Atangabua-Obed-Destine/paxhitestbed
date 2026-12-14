<?php

namespace App\Services;

use App\Models\Fee;
use Illuminate\Support\Collection;

/**
 * The year's First Instalment is paid before its Second Instalment.
 *
 * Every way money reaches a fee used to let it land on a Second Instalment
 * while the same year's First Instalment still owed: the Pay screen (open the
 * second, or move money into it in the split), Quick Received (pick the second
 * category), a student's uploaded receipt and its approval. On 24 Oct 2026 a
 * 250,000 handover at SAHIK was split 150,000 / 100,000 by hand, leaving the
 * First Instalment 50,000 short and the Second part-paid.
 *
 * One rule, asked by every path, so it cannot hold on one screen and not on
 * the next:
 *
 *  - It concerns instalments only (the category's is_first_installment /
 *    is_second_installment flags, never the title). Admission and resit fees
 *    are paid on purpose, on their own.
 *  - "The year" is the academic year (session) of the fee's enrolment. The
 *    2025/2026 cohort's Second Instalment sits on the second-semester
 *    enrolment, so matching by enrolment would find nothing; matching by
 *    student and session does.
 *  - A First Instalment held by a payment plan is paid through its plan, on
 *    the plan's own dates, so it does not hold the Second back. A cancelled
 *    fee is not a debt.
 */
class InstalmentOrder
{
    public function __construct(protected FeePaymentRecorder $recorder)
    {
    }

    /**
     * The same year's First Instalments that still owe something, when $fee
     * is a Second Instalment; otherwise none.
     *
     * @return Collection<int, Fee>
     */
    public function earlierOwing(Fee $fee): Collection
    {
        $fee->loadMissing(['category', 'studentEnroll']);

        if (!optional($fee->category)->is_second_installment || optional($fee->category)->is_first_installment) {
            return collect();
        }

        $enrol = $fee->studentEnroll;
        if (!$enrol || !$enrol->student_id) {
            return collect();
        }

        return Fee::with(['category', 'studentEnroll', 'paymentPlan', 'resitRequest'])
            // A fee not saved yet (Quick Received asking before it creates one)
            // has no id; "id != NULL" would match nothing at all.
            ->when($fee->id, fn ($q) => $q->where('id', '!=', $fee->id))
            ->where('status', '!=', '3')
            ->whereHas('category', fn ($q) => $q->where('is_first_installment', 1))
            ->whereHas('studentEnroll', fn ($q) => $q->where('student_id', $enrol->student_id)
                ->where('session_id', $enrol->session_id))
            ->orderBy('id')
            ->get()
            ->reject(fn (Fee $first) => $first->hasPaymentPlanHold() || $first->resitRequest)
            ->filter(fn (Fee $first) => $this->recorder->outstanding($first) > 0.005)
            ->values();
    }

    /**
     * Why money cannot go onto $fee now, or null.
     */
    public function refusal(Fee $fee, bool $forStudent = false): ?string
    {
        $owing = $this->earlierOwing($fee);

        if ($owing->isEmpty()) {
            return null;
        }

        return $forStudent ? $this->studentMessage($fee, $owing) : $this->message($fee, $owing);
    }

    /**
     * For a page of fees (the fee report, the fee list): which of them may not
     * take a payment yet, and why, keyed by fee id. One query for the page
     * rather than one per row.
     *
     * @param Collection<int, Fee> $fees
     * @return array<int, string>
     */
    public function blocksFor(Collection $fees): array
    {
        $seconds = $fees->filter(fn (Fee $f) => optional($f->category)->is_second_installment
            && !optional($f->category)->is_first_installment
            && in_array((string) $f->status, ['0', '2'], true)
            && optional($f->studentEnroll)->student_id);

        if ($seconds->isEmpty()) {
            return [];
        }

        $firsts = Fee::with(['category', 'studentEnroll', 'paymentPlan', 'resitRequest'])
            ->where('status', '!=', '3')
            ->whereHas('category', fn ($q) => $q->where('is_first_installment', 1))
            ->whereHas('studentEnroll', fn ($q) => $q->whereIn('student_id', $seconds->map(fn ($f) => $f->studentEnroll->student_id)->unique()->values()))
            ->orderBy('id')
            ->get()
            ->reject(fn (Fee $first) => $first->hasPaymentPlanHold() || $first->resitRequest)
            ->filter(fn (Fee $first) => $this->recorder->outstanding($first) > 0.005)
            ->groupBy(fn (Fee $first) => $first->studentEnroll->student_id . '|' . $first->studentEnroll->session_id);

        $blocks = [];
        foreach ($seconds as $second) {
            $owing = $firsts->get($second->studentEnroll->student_id . '|' . $second->studentEnroll->session_id);
            if ($owing && $owing->isNotEmpty()) {
                $blocks[$second->id] = $this->message($second, $owing->values());
            }
        }

        return $blocks;
    }

    /**
     * Why this split cannot be recorded: money on a Second Instalment while
     * the same year's First Instalment is still short once the split is
     * applied. Empty when it is in order.
     *
     * @param array<int, array{fee_id: int|string, applied: float|string}> $legs
     * @return array<int, string>
     */
    public function splitRefusals(array $legs): array
    {
        $applied = [];
        foreach ($legs as $leg) {
            $id = (int) ($leg['fee_id'] ?? 0);
            $applied[$id] = ($applied[$id] ?? 0) + round((float) ($leg['applied'] ?? 0), 2);
        }

        $reasons = [];

        foreach ($applied as $id => $amount) {
            if ($amount <= 0.005) {
                continue;
            }

            $fee = Fee::with(['category', 'studentEnroll'])->find($id);
            if (!$fee) {
                continue;
            }

            $short = $this->earlierOwing($fee)->filter(
                fn (Fee $first) => $this->recorder->outstanding($first) - ($applied[$first->id] ?? 0) > 0.005
            );

            if ($short->isNotEmpty()) {
                $reasons[] = $this->message($fee, $short, $applied);
            }
        }

        return $reasons;
    }

    /**
     * @param Collection<int, Fee> $owing
     * @param array<int, float> $applied what the split already puts on each
     */
    protected function message(Fee $fee, Collection $owing, array $applied = []): string
    {
        $first = $owing->first();
        $left = round($owing->sum(fn (Fee $f) => $this->recorder->outstanding($f) - ($applied[$f->id] ?? 0)), 2);

        return __('The :first (#:id) still owes :amount, and it must be paid in full before anything goes on the :second. Record the payment on the :first: anything beyond it is carried onto the :second automatically.', [
            'first' => optional($first->category)->title ?? __('First Instalment'),
            'id' => $first->id,
            'amount' => number_format($left, 2),
            'second' => optional($fee->category)->title ?? __('Second Instalment'),
        ]);
    }

    /** The same, said to the student paying. */
    protected function studentMessage(Fee $fee, Collection $owing): string
    {
        $first = $owing->first();

        return __('Please pay your :first first: it still owes :amount. Once it is paid in full you can pay your :second.', [
            'first' => optional($first->category)->title ?? __('First Instalment'),
            'amount' => number_format(round($owing->sum(fn (Fee $f) => $this->recorder->outstanding($f)), 2), 2),
            'second' => optional($fee->category)->title ?? __('Second Instalment'),
        ]);
    }
}
