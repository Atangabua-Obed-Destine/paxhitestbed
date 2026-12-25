<?php

namespace App\Services\Activity\Tasks;

use App\Models\Fee;
use App\Models\PaymentAccount;
use App\Models\Student;
use App\Services\FeePaymentDesk;
use App\Services\FeePaymentDistribution;
use App\Services\FeePaymentRecorder;
use App\Support\FeesPaymentMethod;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * "Receive a student payment", a quick task in the staff activity bubble.
 *
 * Three steps made for the bursary counter as much as a phone: who is paying
 * (the students who owe the most, or a search by name, matricule or phone), the
 * payment (which fee it is for, how much, shown fee by fee as it is typed, how
 * and into which account), then the check: every figure read back and ticked
 * before it is saved.
 *
 * The save is the Pay screen's own (App\Services\FeePaymentDesk), given the
 * spread that was shown, which it checks again: what is saved is what was
 * shown, or nothing is. The receipt is the system's own.
 */
class ReceivePayment
{
    public const PERMISSION = 'fees-student-action';

    public function __construct(
        protected FeePaymentRecorder $recorder,
        protected FeePaymentDistribution $distributor,
        protected FeePaymentDesk $desk
    ) {
    }

    public static function available(?User $user): bool
    {
        return $user && $user->can(self::PERMISSION);
    }

    /**
     * Students to pick from: those who owe the most, or those matching the
     * search (who may owe nothing; the next step says so).
     */
    public function students(string $q): array
    {
        $q = trim($q);

        $owed = DB::table('fees')
            ->join('student_enrolls', 'student_enrolls.id', '=', 'fees.student_enroll_id')
            ->whereIn('fees.status', ['0', '2'])
            ->groupBy('student_enrolls.student_id')
            ->selectRaw('student_enrolls.student_id, SUM(GREATEST(0, fees.fee_amount - fees.discount_amount + fees.fine_amount - COALESCE(fees.paid_amount, 0))) AS owed, MIN(fees.due_date) AS since');

        $query = Student::query()
            ->leftJoinSub($owed, 'owed', 'owed.student_id', '=', 'students.id')
            ->where('students.status', '1')
            ->select('students.id', 'students.first_name', 'students.last_name', 'students.student_id', 'students.phone', 'owed.owed', 'owed.since')
            ->with(['currentEnroll.program']);

        if ($q === '') {
            $query->where('owed.owed', '>', 0.005)->orderByDesc('owed.owed');
        } else {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
            $query->where(function ($w) use ($like) {
                $w->where('students.first_name', 'like', $like)
                    ->orWhere('students.last_name', 'like', $like)
                    ->orWhereRaw("CONCAT(students.first_name, ' ', students.last_name) LIKE ?", [$like])
                    ->orWhereRaw("CONCAT(students.last_name, ' ', students.first_name) LIKE ?", [$like])
                    ->orWhere('students.student_id', 'like', $like)
                    ->orWhere('students.phone', 'like', $like)
                    ->orWhereExists(function ($e) use ($like) {
                        $e->selectRaw('1')->from('student_enrolls')
                            ->whereColumn('student_enrolls.student_id', 'students.id')
                            ->where('student_enrolls.matricule', 'like', $like);
                    });
            })->orderByRaw('COALESCE(owed.owed, 0) DESC')->orderBy('students.first_name');
        }

        return $query->limit(15)->get()->map(fn (Student $s) => [
            'id' => $s->id,
            'name' => trim($s->first_name . ' ' . $s->last_name),
            'matricule' => optional($s->currentEnroll)->matricule ?: $s->student_id,
            'programme' => optional(optional($s->currentEnroll)->program)->title,
            'phone' => $s->phone,
            'owed' => round((float) $s->owed, 2),
            'since' => $s->since ? Carbon::parse($s->since)->format('d M Y') : null,
        ])->all();
    }

    /** One student and everything they still owe, fee by fee, with what may and may not be paid here. */
    public function student(Student $student): array
    {
        $fees = Fee::with(['category.discounts', 'category.fines', 'studentEnroll.session', 'studentEnroll.semester', 'studentEnroll.student', 'resitRequest', 'paymentPlan'])
            ->whereHas('studentEnroll', fn ($q) => $q->where('student_id', $student->id))
            ->whereIn('status', ['0', '2'])
            ->orderBy('due_date')->orderBy('id')
            ->get();

        $rows = [];
        foreach ($fees as $fee) {
            $outstanding = $this->recorder->outstanding($fee);
            if ($outstanding <= 0.005) {
                continue;
            }

            $blocked = null;
            if ($fee->hasPendingPaymentPlan()) {
                $blocked = __('On a payment plan waiting for approval: no payment until it is decided.');
            } elseif ($fee->hasActivePaymentPlan()) {
                $blocked = __('On a payment plan: paid through the plan.');
            } elseif ($why = app(\App\Services\InstalmentOrder::class)->refusal($fee)) {
                // The year's First Instalment is paid before its Second.
                $blocked = $why;
            }

            $category = $fee->category;
            $rows[] = [
                'id' => $fee->id,
                'title' => optional($category)->title ?? __('Fee'),
                'year' => optional(optional($fee->studentEnroll)->session)->title,
                'semester' => optional(optional($fee->studentEnroll)->semester)->title,
                'due' => $fee->due_date ? Carbon::parse($fee->due_date)->format('d M Y') : null,
                'overdue' => $fee->due_date && Carbon::parse($fee->due_date)->lt(today()),
                'outstanding' => $outstanding,
                'instalment' => (bool) (optional($category)->is_first_installment || optional($category)->is_second_installment),
                'full_only' => (bool) $fee->resitRequest,
                'blocked' => $blocked,
                'plan_url' => $blocked && $fee->payment_plan_id && \Route::has('admin.payment-plan.show')
                    ? route('admin.payment-plan.show', $fee->payment_plan_id) : null,
            ];
        }

        // Which fee the money is for when nobody says: the first instalment
        // still owed, else the first fee that can take it.
        $payable = array_values(array_filter($rows, fn ($r) => !$r['blocked']));
        $first = collect($payable)->firstWhere('instalment', true) ?? ($payable[0] ?? null);

        return [
            'student' => [
                'id' => $student->id,
                'name' => trim($student->first_name . ' ' . $student->last_name),
                'matricule' => optional($student->currentEnroll)->matricule ?: $student->student_id,
                'programme' => optional(optional($student->currentEnroll)->program)->title,
            ],
            'fees' => $rows,
            'owed' => round(array_sum(array_column($rows, 'outstanding')), 2),
            'suggest' => $first['id'] ?? null,
            'quick_url' => \Route::has('admin.fees-student.quick.received') && auth()->user()->can('fees-student-quick-received')
                ? route('admin.fees-student.quick.received') : null,
        ];
    }

    /** How an amount would spread from this fee, exactly as the save will take it. */
    public function spread(Fee $fee, float $amount): array
    {
        $fee->loadMissing(['category', 'studentEnroll.student', 'paymentPlan', 'resitRequest']);
        $amount = round($amount, 2);
        $proposal = $this->distributor->propose($fee, $amount);

        return [
            'fee_id' => $fee->id,
            'amount' => $amount,
            'outstanding' => $this->recorder->outstanding($fee),
            'legs' => $proposal['legs'],
            'leftover' => $proposal['leftover'],
            'refusal' => $amount > 0 ? $this->desk->refusal($fee, $amount) : null,
        ];
    }

    /** The choices of the payment step. */
    public static function choices(): array
    {
        return [
            'methods' => collect(FeesPaymentMethod::options())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'accounts' => PaymentAccount::where('status', 1)->orderBy('title')->get(['id', 'title'])
                ->map(fn ($a) => ['id' => $a->id, 'title' => $a->title])->all(),
            'today' => today()->format('Y-m-d'),
        ];
    }

    /**
     * Save, through the Pay screen's own save.
     *
     * @return array{ok: bool, message?: string, errors?: array, receipt_url?: string}
     */
    public function save(User $user, array $in): array
    {
        $v = Validator::make($in, [
            'fee_id' => 'required|integer',
            'paid_amount' => 'required|numeric|min:0.01',
            'pay_date' => 'required|date|before_or_equal:today',
            'payment_method' => ['required', 'in:' . implode(',', array_keys(FeesPaymentMethod::options()))],
            'payment_account_id' => 'nullable|exists:payment_accounts,id',
            'note' => 'nullable|string|max:255',
            'legs' => 'required|array|min:1',
            'legs.*.fee_id' => 'required|integer',
            'legs.*.applied' => 'required|numeric|min:0',
            'leftover_credit' => 'nullable|boolean',
            'checked' => 'accepted',
        ], [
            'checked.accepted' => __('Tick the box to say the figures are right.'),
        ]);

        if ($v->fails()) {
            return ['ok' => false, 'message' => $v->errors()->first(), 'errors' => $v->errors()->toArray()];
        }

        $fee = Fee::with(['category.discounts', 'category.fines', 'studentEnroll.student', 'paymentPlan', 'resitRequest'])
            ->whereIn('status', ['0', '2'])->find($in['fee_id']);
        if (!$fee) {
            return ['ok' => false, 'message' => __('This fee no longer takes a payment. Start again from the student.')];
        }

        $amount = round((float) $in['paid_amount'], 2);

        // What was shown is what is saved: the spread comes back as it was
        // shown and FeePaymentDesk checks it again against the figures now.
        // If someone else paid in between, it is refused rather than redone.
        $fresh = $this->spread($fee, $amount);
        $shown = collect($in['legs'])->map(fn ($l) => [(int) $l['fee_id'], round((float) $l['applied'], 2)])->values()->all();
        $now = collect($fresh['legs'])->map(fn ($l) => [(int) $l['fee_id'], round((float) $l['applied'], 2)])->values()->all();
        if ($shown !== $now) {
            return ['ok' => false, 'changed' => true, 'spread' => $fresh,
                'message' => __('The student\'s fees changed since this was shown (another payment?). Check the new figures.')];
        }

        $result = $this->desk->take($fee, [
            'paid_amount' => $amount,
            'pay_date' => $in['pay_date'],
            'payment_method' => $in['payment_method'],
            'payment_account_id' => $in['payment_account_id'] ?? null,
            'note' => $in['note'] ?? null,
            // The check screen showed every fee it lands on and was ticked.
            'allow_overpayment' => '1',
            'allow_leftover_credit' => !empty($in['leftover_credit']) ? '1' : '0',
            'allocation' => collect($in['legs'])->map(fn ($l) => ['fee_id' => (int) $l['fee_id'], 'applied' => (float) $l['applied']])->all(),
        ], $user->id);

        if (!$result['ok']) {
            return ['ok' => false, 'message' => $result['error']];
        }

        $student = $fee->studentEnroll->student;

        return [
            'ok' => true,
            'message' => __(':amount received from :name.', ['amount' => \App\Services\Activity\StudentActivity::money($amount), 'name' => trim($student->first_name . ' ' . $student->last_name)]),
            'applied' => $result['applied'],
            'credit' => $result['credit'],
            'receipt_url' => route('admin.fees-student.print', ['id' => $fee->id]),
            // The fee whose receipt can go to the student on WhatsApp.
            'fee_id' => $fee->id,
            'owed_now' => $this->student($student)['owed'],
        ];
    }
}
