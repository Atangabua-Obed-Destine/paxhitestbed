<?php

namespace App\Services\WhatsApp;

use App\Models\Application;
use App\Models\Fee;
use App\Models\InstallmentPaymentReceipt;
use App\Models\MultiPayment;
use App\Models\PaymentReceipt;
use App\Models\Setting;
use App\Models\Student;
use App\Models\WhatsAppMessage;
use App\Services\Activity\StudentActivity;
use App\Services\FeePaymentRecorder;
use App\Services\FeeReceipt;
use App\Services\StudentCreditService;
use App\Support\WhatsAppNumber;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The words of a WhatsApp message about fees, and whose phone they are for.
 *
 *   receipt             the last payment on a fee, and what is left to pay
 *   reminder            everything a student still owes, late ones first
 *   answer-fee          a payment receipt they sent was accepted or refused
 *   answer-installment  the same, for a payment plan instalment
 *   answer-multi        the same, for one payment over several fees
 *
 * It only writes: nothing here sends. The member of staff reads the message,
 * may change it, and sends it from their own WhatsApp
 * (resources/views/partials/whatsapp-send.blade.php).
 *
 * Every figure comes from where the screens take it (FeeReceipt for a
 * payment, FeePaymentRecorder for what a fee still owes), at the moment the
 * button is pressed.
 */
class MessageWriter
{
    /** Any one of these rights lets a member of staff write this message. */
    public const RIGHTS = [
        'receipt' => ['fees-student-print', 'fees-student-action', 'fees-student-quick-received', 'payment-plan.pay'],
        'reminder' => ['fees-student-due', 'fees-student-action', 'fees-student-report'],
        'answer-fee' => ['payment-receipt-verify'],
        'answer-installment' => ['payment-receipt-verify'],
        'answer-multi' => ['payment-receipt-verify'],
    ];

    public function __construct(
        protected FeeReceipt $receipts,
        protected FeePaymentRecorder $recorder,
        protected StudentCreditService $credits
    ) {
    }

    public static function allowed(?User $user, string $kind): bool
    {
        return $user && isset(self::RIGHTS[$kind]) && $user->canAny(self::RIGHTS[$kind]);
    }

    /**
     * @return array{kind: string, subject_id: int, person: Student|Application|null, text: ?string, why: ?string, warnings: array<int, string>}
     *         text is null when there is nothing to send, and why says so
     */
    public function write(string $kind, int $id): array
    {
        $made = match ($kind) {
            'receipt' => $this->receipt(Fee::with('studentEnroll.student')->findOrFail($id)),
            'reminder' => $this->reminder(Student::findOrFail($id)),
            'answer-fee', 'answer-installment', 'answer-multi' => $this->answer($kind, $id),
        };

        return $made + ['kind' => $kind, 'subject_id' => $id, 'text' => null, 'why' => null, 'warnings' => []];
    }

    /**
     * The question on the page after the money was taken or the receipt
     * decided, or null when there is nothing to send. It never stops the page.
     */
    public function offer(string $kind, int $id): ?string
    {
        try {
            $made = $this->write($kind, $id);
            $name = self::name($made['person']);
            if ($made['text'] === null || $name === '' || $this->goesByItself($kind, $made)) {
                return null;
            }

            return match (true) {
                $kind === 'receipt' || ($made['office'] ?? false) => __('Send :name the receipt?', ['name' => $name]),
                $made['accepted'] ?? false => __('Tell :name that their receipt was accepted?', ['name' => $name]),
                default => __('Tell :name that their receipt was refused, and why?', ['name' => $name]),
            };
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('WhatsApp offer failed', ['kind' => $kind, 'id' => $id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Their usable numbers. Only their own: fees are between the school and
     * the student.
     *
     * @return array<int, string>
     */
    public static function numbers(Student|Application|null $person): array
    {
        return WhatsAppNumber::all(optional($person)->phone);
    }

    /** The school's own number is about to say the same: nobody has to press anything. */
    protected function goesByItself(string $kind, array $made): bool
    {
        $same = $kind === 'receipt' || ($made['accepted'] ?? false) || ($made['office'] ?? false) ? 'paid' : 'refused';
        $outbox = app(Outbox::class);

        return \App\Models\WhatsAppAccount::current()->uses($same)
            && !$outbox->unwilling($made['person']) && $outbox->number($made['person']);
    }

    /** What the school's own number already told them about this, in the last weeks. */
    public function sentByItself(string $kind, Student|Application|null $person): ?WhatsAppMessage
    {
        return $person ? WhatsAppMessage::where($person instanceof Student ? 'student_id' : 'application_id', $person->id)
            ->where('direction', 'out')->where('to_parent', false)
            ->whereIn('kind', $kind === 'reminder' ? ['fee_due', 'fee_late'] : ['paid', 'refused'])
            ->whereIn('status', [WhatsAppMessage::SENT, WhatsAppMessage::DELIVERED, WhatsAppMessage::READ])
            ->where('sent_at', '>', now()->subDays($kind === 'reminder' ? 14 : 2))->latest('id')->first() : null;
    }

    /** The last times this same message was opened for this same thing. */
    public function before(string $kind, int $id): ?WhatsAppMessage
    {
        return WhatsAppMessage::with('creator')->where('kind', $kind)->where('subject_id', $id)->latest('id')->first();
    }

    /*
    |--------------------------------------------------------------------------
    | A payment received
    |--------------------------------------------------------------------------
    */

    protected function receipt(Fee $fee): array
    {
        $student = optional($fee->studentEnroll)->student;
        $handover = $this->receipts->handoverFor($fee);

        if (!$handover && (float) $fee->paid_amount <= 0.005) {
            return ['person' => $student, 'why' => __('No payment is recorded on this fee, so there is no receipt to send.')];
        }

        return ['person' => $student, 'text' => $this->received($student, $fee, $handover)];
    }

    /**
     * "We have received your payment". Without a handover (a payment older
     * than the receipts) the fee's own figures are all there is.
     */
    protected function received(Student|Application|null $person, Fee $fee, ?array $handover): string
    {
        $lines = [
            $this->hello($person, __('we have received your payment. Thank you.')),
            '',
            __('Amount') . ': *' . $this->money($handover ? $handover['total'] : $fee->paid_amount) . '*',
        ];
        if ($date = $handover ? $handover['date'] : $fee->pay_date) {
            $lines[] = __('Date') . ': ' . $this->day($date);
        }
        if ($handover && $handover['method']) {
            $lines[] = __('Paid by') . ': ' . $handover['method'];
        }
        $legs = $handover ? $handover['legs'] : collect();
        if ($legs->count() > 1) {
            $lines[] = __('For') . ':';
            foreach ($legs as $leg) {
                $lines[] = '- ' . $this->legName($leg) . ': ' . $this->money($leg['amount']);
            }
        } else {
            $lines[] = __('For') . ': ' . ($legs->isEmpty() ? $this->feeName($fee) : $this->legName($legs->first()));
        }
        if ($handover && $handover['reference']) {
            $lines[] = __('Receipt no.') . ': ' . $handover['reference'];
        }

        // An applicant has no school fees yet, and their receipt is checked
        // on another page than this address.
        if ($person instanceof Student) {
            $lines[] = '';
            array_push($lines, ...$this->leftToPay($person));
            if ($handover) {
                $lines[] = '';
                $lines[] = __('Check this receipt') . ': ' . $handover['url'];
            }
        }

        return $this->letter($lines);
    }

    /** A receipt's line, with the year of its fee: two years' instalments have one name. */
    public function legName(array $leg): string
    {
        $fee = Fee::with(['category', 'studentEnroll.session'])->find($leg['fee_id']);
        $title = (string) optional(optional($fee)->category)->title;

        return $title !== '' && str_starts_with($leg['label'], $title)
            ? $this->feeName($fee) . substr($leg['label'], strlen($title))
            : $leg['label'];
    }

    /*
    |--------------------------------------------------------------------------
    | What is owed
    |--------------------------------------------------------------------------
    */

    protected function reminder(Student $student): array
    {
        $owed = $this->owed($student);
        $warnings = $this->reasonsToWait($student, $owed);
        if ($held = $owed->where('held', true)->count()) {
            $warnings[] = trans_choice('{1} One fee is on a payment plan waiting for approval. It is left out of the message.|[2,*] :count fees are on a payment plan waiting for approval. They are left out of the message.', $held, ['count' => $held]);
        }
        if ((string) $student->status !== '1') {
            $warnings[] = __('This student is not active any more.');
        }

        $ask = $owed->where('held', false)->values();
        if ($ask->isEmpty()) {
            return ['person' => $student, 'warnings' => $warnings, 'why' => $owed->isEmpty()
                ? __('This student owes nothing, so there is nothing to remind them of.')
                : __('All this student owes is on a payment plan waiting for approval, so there is nothing to ask for yet.')];
        }

        $lines = [$this->hello($student, __('this is a reminder about your school fees.')), ''];
        [$late, $coming] = $ask->partition(fn ($o) => $o['late']);
        if ($late->isNotEmpty()) {
            $lines[] = '*' . __('Late') . '*';
            foreach ($late as $o) {
                $lines[] = '- ' . $o['name'] . ': ' . $this->money($o['amount']) . ' (' . __('was due on :date', ['date' => $this->day($o['due'])]) . ')';
            }
        }
        if ($coming->isNotEmpty()) {
            if ($late->isNotEmpty()) {
                $lines[] = '';
            }
            $lines[] = '*' . __('To pay') . '*';
            foreach ($coming as $o) {
                $lines[] = '- ' . $o['name'] . ': ' . $this->money($o['amount']) . ($o['due'] ? ' (' . __('by :date', ['date' => $this->day($o['due'])]) . ')' : '');
            }
        }
        if ($ask->count() > 1) {
            $lines[] = '';
            $lines[] = __('Total') . ': *' . $this->money($ask->sum('amount')) . '*';
        }
        $lines[] = '';
        $lines[] = __('If you have already paid, please send your receipt from your student page or bring it to the bursary') . ': ' . $this->studentPage();

        return ['person' => $student, 'warnings' => $warnings, 'text' => $this->letter($lines)];
    }

    /**
     * Money of theirs that may already answer what they owe: a receipt nobody
     * has checked, a credit nobody has used.
     *
     * @return array<int, string>
     */
    public function reasonsToWait(Student $student, ?Collection $owed = null): array
    {
        $warnings = [];
        $waiting = $this->waitingReceipts($student);
        if ($waiting['count']) {
            $warnings[] = trans_choice('{1} This student sent a payment receipt of :amount that nobody has checked yet. Check it before you remind them.|[2,*] This student sent :count payment receipts (:amount) that nobody has checked yet. Check them before you remind them.',
                $waiting['count'], ['count' => $waiting['count'], 'amount' => $this->money($waiting['amount'])]);
        }
        $credit = round((float) $this->credits->getAvailableBalance($student->id), 2);
        if ($credit > 0.005 && ($owed === null || $owed->isNotEmpty())) {
            $warnings[] = __('This student has :amount of credit that is not used yet. It may pay part of this.', ['amount' => $this->money($credit)]);
        }

        return $warnings;
    }

    /**
     * Everything a student still owes, line by line. A fee on a running plan
     * is owed through the plan's instalments, on their dates.
     *
     * @return Collection<int, array{name: string, amount: float, due: ?Carbon, late: bool, held: bool}>
     */
    public function owed(Student $student): Collection
    {
        $fees = Fee::with(['category.discounts', 'category.fines', 'studentEnroll.session', 'studentEnroll.student', 'paymentPlan.installments'])
            ->whereHas('studentEnroll', fn ($q) => $q->where('student_id', $student->id))
            ->whereIn('status', ['0', '2'])
            ->get();

        $rows = collect();
        foreach ($fees as $fee) {
            $left = $this->recorder->outstanding($fee);
            if ($left <= 0.005) {
                continue;
            }
            if ($fee->hasActivePaymentPlan()) {
                $parts = $fee->paymentPlan->installments->where('status', '!=', 'paid')
                    ->map(fn ($i) => [$i, round((float) $i->remaining_balance, 2)])->filter(fn ($p) => $p[1] > 0.005);
                // Only when the plan accounts for the whole of what is owed;
                // otherwise the fee itself is the truth.
                if (abs($parts->sum(fn ($p) => $p[1]) - $left) < 1) {
                    foreach ($parts as [$i, $amount]) {
                        $rows->push($this->owes($this->feeName($fee) . ' · ' . __('instalment :n', ['n' => $i->installment_number]), $amount, $i->due_date));
                    }
                    continue;
                }
            }
            $rows->push($this->owes($this->feeName($fee), $left, $fee->due_date, $fee->hasPendingPaymentPlan()));
        }

        return $rows->sortBy(fn ($o) => $o['due'] ? $o['due']->format('Y-m-d') : '9999')->values();
    }

    protected function owes(string $name, float $amount, $due, bool $held = false): array
    {
        $due = $due ? Carbon::parse($due)->startOfDay() : null;

        return ['name' => $name, 'amount' => $amount, 'due' => $due, 'late' => $due && $due->lt(today()), 'held' => $held];
    }

    /** @return array<int, string> */
    protected function leftToPay(?Student $student): array
    {
        $owed = $student ? $this->owed($student) : collect();
        if ($owed->isEmpty()) {
            return [__('You have nothing left to pay.')];
        }

        $lines = [__('Left to pay') . ': *' . $this->money($owed->sum('amount')) . '*'];
        foreach ($owed->take(4) as $o) {
            $lines[] = '- ' . $o['name'] . ': ' . $this->money($o['amount'])
                . ($o['due'] ? ' (' . ($o['late'] ? __('was due on :date', ['date' => $this->day($o['due'])]) : __('by :date', ['date' => $this->day($o['due'])])) . ')' : '');
        }
        if ($owed->count() > 4) {
            $lines[] = __('and :count more', ['count' => $owed->count() - 4]);
        }

        return $lines;
    }

    /** What they sent that the bursary has not looked at yet, whichever way it was sent. */
    protected function waitingReceipts(Student $student): array
    {
        $amounts = PaymentReceipt::where('student_id', $student->id)->where('verification_status', 'pending')->pluck('amount')
            ->concat(InstallmentPaymentReceipt::where('student_id', $student->id)->where('status', 'pending')->pluck('amount'))
            ->concat(MultiPayment::where('student_id', $student->id)->where('status', 'pending')->pluck('amount_paid'));

        return ['count' => $amounts->count(), 'amount' => (float) $amounts->sum()];
    }

    /*
    |--------------------------------------------------------------------------
    | The answer to a receipt they sent
    |--------------------------------------------------------------------------
    */

    protected function answer(string $kind, int $id): array
    {
        if ($kind === 'answer-fee') {
            $r = PaymentReceipt::with(['student', 'applicant', 'fee.category', 'fee.studentEnroll.session', 'fee.studentEnroll.student'])->findOrFail($id);
            $person = $r->student ?: (optional(optional($r->fee)->studentEnroll)->student ?: $r->applicant);
            [$state, $note, $amount] = [$r->verification_status, $r->verification_note, $r->amount];
            $for = $r->fee ? $this->feeName($r->fee) : null;
        } elseif ($kind === 'answer-installment') {
            $r = InstallmentPaymentReceipt::with(['student', 'installment.paymentPlan.fee.category', 'installment.paymentPlan.fee.studentEnroll.session'])->findOrFail($id);
            $person = $r->student;
            [$state, $note, $amount] = [$r->status, $r->verification_note, $r->amount];
            $fee = optional(optional($r->installment)->paymentPlan)->fee;
            $for = $fee ? $this->feeName($fee) . ' · ' . __('instalment :n', ['n' => $r->installment->installment_number]) : null;
        } else {
            $r = MultiPayment::with(['student', 'distributions.fee.category'])->findOrFail($id);
            $person = $r->student;
            [$state, $note, $amount] = [$r->status, $r->admin_note, $r->amount_paid];
            $for = $r->distributions->where('amount_applied', '>', 0)
                ->map(fn ($d) => optional(optional($d->fee)->category)->title)->filter()->unique()->implode(', ') ?: null;
        }

        if (!in_array($state, ['approved', 'rejected'], true)) {
            return ['person' => $person, 'why' => $state === 'pending'
                ? __('This receipt has not been checked yet. Approve or refuse it first, then send the answer.')
                : __('This payment was undone, so there is no answer to send.')];
        }

        // The same list holds the payments the office typed in itself: nobody
        // sent those, so they get the receipt and not an answer.
        if ($kind === 'answer-fee' && $state === 'approved' && $r->fee && $this->typedByTheOffice($r)) {
            return ['person' => $person, 'text' => $this->received($person, $r->fee, $this->receipts->handoverFromReceipt($r)), 'office' => true];
        }

        $what = __('the payment receipt you sent on :date', ['date' => $this->day($r->created_at)]);
        $lines = [$this->hello($person, $state === 'approved'
            ? __(':what has been checked and accepted. Thank you.', ['what' => $what])
            : __(':what could not be accepted.', ['what' => $what])), ''];
        $lines[] = __('Amount') . ': *' . $this->money($amount) . '*';
        if ($for) {
            $lines[] = __('For') . ': ' . $for;
        }

        $applicant = $person instanceof Application;
        if ($state === 'approved') {
            if (!$applicant) {
                $lines[] = '';
                array_push($lines, ...$this->leftToPay($person));
            }
        } else {
            if (trim((string) $note) !== '') {
                $lines[] = __('Why') . ': ' . trim($note);
            }
            $lines[] = '';
            $lines[] = $applicant
                ? __('Please send the right receipt from your application page, or come to the bursary.')
                : __('Please send the right receipt from your student page, or come to the bursary') . ': ' . $this->studentPage();
        }

        return ['person' => $person, 'text' => $this->letter($lines), 'accepted' => $state === 'approved'];
    }

    /** Approved in the very moment it was written, with no file: never sent by anybody. */
    protected function typedByTheOffice(PaymentReceipt $r): bool
    {
        return !trim((string) $r->receipt_file) && $r->verified_at && $r->created_at
            && abs(Carbon::parse($r->verified_at)->diffInSeconds($r->created_at)) <= 2;
    }

    /*
    |--------------------------------------------------------------------------
    | Words
    |--------------------------------------------------------------------------
    */

    protected function letter(array $lines): string
    {
        return '*' . trim((string) optional(Setting::first())->title ?: config('app.name')) . "*\n\n" . implode("\n", $lines);
    }

    protected function hello(Student|Application|null $person, string $rest): string
    {
        $name = self::name($person);

        return ($name !== '' ? __('Hello :name', ['name' => $name]) : __('Hello')) . ', ' . $rest;
    }

    public static function name(Student|Application|null $person): string
    {
        return trim(preg_replace('/\s+/u', ' ', optional($person)->first_name . ' ' . optional($person)->last_name));
    }

    /** "First Instalment 2026/2027": the year, or two years' instalments read the same. */
    protected function feeName(Fee $fee): string
    {
        return trim((optional($fee->category)->title ?? __('Fee')) . ' ' . optional(optional($fee->studentEnroll)->session)->title);
    }

    protected function money($amount): string
    {
        return StudentActivity::money($amount);
    }

    protected function day($date): string
    {
        return Carbon::parse($date)->format('d M Y');
    }

    /** Their own login page, at the student address where the school has one. */
    protected function studentPage(): string
    {
        $host = (string) config('portals.student_host');

        return $host !== '' ? 'https://' . $host : url('/student/login');
    }
}
