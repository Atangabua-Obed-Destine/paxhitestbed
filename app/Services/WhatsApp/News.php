<?php

namespace App\Services\WhatsApp;

use App\Models\Application;
use App\Models\ApplicationStatusUpdate;
use App\Models\InstallmentPaymentReceipt;
use App\Models\MultiPayment;
use App\Models\PaymentPlanPayment;
use App\Models\PaymentReceipt;
use App\Models\WhatsAppAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Something happened to one person: a payment came in, a receipt was refused,
 * their application was decided. Noted while the page works, looked at once it
 * has gone back to the browser: a payment is never slower or in danger because
 * of WhatsApp, and one that was undone in the same breath tells nobody.
 *
 * Only what people do on the pages counts; imports and repairs from the
 * command line are silent.
 */
class News
{
    /** Time to notice a mistake and put it right before the message goes. */
    public const WAIT_MINUTES = 5;

    /** A payment typed in this long after it was made is no news to the student. */
    public const PAYMENT_DAYS = 7;

    /** Steps of an application the applicant is waiting to hear about. */
    public const STAGES = ['decision_approved', 'decision_rejected', 'documents_required'];

    /** @var array<string, array{0: string, 1: array}> */
    protected array $noted = [];

    protected bool $hooked = false;

    public function payment(PaymentReceipt|PaymentPlanPayment $row): void
    {
        $plan = $row instanceof PaymentPlanPayment;
        // One handover over several fees is one message.
        $this->note(($plan ? 'plan:' : 'receipt:') . ($row->payment_group ?: $row->id), 'paid', ['plan' => $plan, 'id' => (int) $row->id, 'group' => $row->payment_group]);
    }

    public function refused(string $type, int $id): void
    {
        $this->note("refused:{$type}:{$id}", 'turnedDown', ['type' => $type, 'id' => $id]);
    }

    public function application(Application $application, ApplicationStatusUpdate $update): void
    {
        if ($update->is_visible_to_applicant && in_array($update->stage, self::STAGES, true)) {
            $this->note("application:{$application->id}", 'moved', ['id' => (int) $application->id, 'update' => (int) $update->id, 'stage' => $update->stage]);
        }
    }

    protected function note(string $key, string $what, array $with): void
    {
        $this->noted[$key] = [$what, $with];
        if (!$this->hooked && !app()->runningInConsole()) {
            $this->hooked = true;
            app()->terminating(fn () => $this->tell());
        }
    }

    /** @return int messages prepared */
    public function tell(): int
    {
        $noted = $this->noted;
        $this->noted = [];
        $n = 0;
        foreach ($noted as [$what, $with]) {
            try {
                $n += $this->{$what}($with) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::warning('WhatsApp news could not be prepared', ['what' => $what, 'id' => $with['id'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    protected function paid(array $with): bool
    {
        if (!WhatsAppAccount::current()->uses('paid')) {
            return false;
        }
        if ($with['plan']) {
            $row = PaymentPlanPayment::active()->with('installment.paymentPlan.student')->find($with['id']);
            $person = optional(optional(optional($row)->installment)->paymentPlan)->student;
        } else {
            $row = PaymentReceipt::with(['student', 'applicant', 'fee.studentEnroll.student'])->where('verification_status', 'approved')->find($with['id']);
            $person = $row ? ($row->student ?: (optional(optional($row->fee)->studentEnroll)->student ?: $row->applicant)) : null;
        }
        if (!$row || !$person || ($row->payment_date && Carbon::parse($row->payment_date)->lt(today()->subDays(self::PAYMENT_DAYS)))) {
            return false;
        }

        return $this->prepare('paid', $person, [
            'subject' => $row->id, 'about' => ['row' => $with['plan'] ? 'plan' : 'receipt'],
            'once' => 'paid:' . ($with['group'] ?: ($with['plan'] ? 'plan' : 'receipt') . $row->id),
        ]);
    }

    protected function turnedDown(array $with): bool
    {
        if (!WhatsAppAccount::current()->uses('refused')) {
            return false;
        }
        $row = match ($with['type']) {
            'installment' => InstallmentPaymentReceipt::with('student')->where('status', 'rejected')->find($with['id']),
            'multi' => MultiPayment::with('student')->where('status', 'rejected')->find($with['id']),
            default => PaymentReceipt::with(['student', 'applicant', 'fee.studentEnroll.student'])->where('verification_status', 'rejected')->find($with['id']),
        };
        $person = $row ? ($row->student ?: ($row instanceof PaymentReceipt ? (optional(optional($row->fee)->studentEnroll)->student ?: $row->applicant) : null)) : null;

        return $person && $this->prepare('refused', $person, [
            'subject' => $row->id, 'about' => ['type' => $with['type']], 'once' => "refused:{$with['type']}:{$row->id}",
        ]);
    }

    protected function moved(array $with): bool
    {
        if (!WhatsAppAccount::current()->uses('application')) {
            return false;
        }
        $application = Application::find($with['id']);

        return $application && $this->prepare('application', $application, [
            'subject' => $application->id, 'about' => ['stage' => $with['stage']], 'once' => "application:{$application->id}:{$with['update']}",
        ]);
    }

    protected function prepare(string $kind, $person, array $m): bool
    {
        $got = app(Outbox::class)->prepare($kind, $person, $m + ['after' => now()->addMinutes(self::WAIT_MINUTES)]);

        return $got instanceof \App\Models\WhatsAppMessage;
    }
}
