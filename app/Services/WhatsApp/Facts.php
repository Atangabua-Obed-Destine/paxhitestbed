<?php

namespace App\Services\WhatsApp;

use App\Models\Application;
use App\Models\InstallmentPaymentReceipt;
use App\Models\MarksDeadline;
use App\Models\MultiPayment;
use App\Models\PaymentPlanPayment;
use App\Models\PaymentReceipt;
use App\Models\Setting;
use App\Models\Student;
use App\Models\WhatsAppMessage;
use App\Services\Academic\MarksDeadlines;
use App\Services\Academic\MarksProgress;
use App\Services\Academic\ResultsAnnouncer;
use App\Services\Activity\StudentActivity;
use App\Services\FeeReceipt;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What an automatic message says, worked out when the list is made and once
 * more in the moment it leaves: hours or days may lie between, and nobody is
 * to be asked for money they have paid since.
 *
 * of() answers the values of the text, or why there is nothing to say any more.
 */
class Facts
{
    /** @var array<string, mixed> */
    protected array $known = [];

    public function __construct(protected MessageWriter $writer, protected FeeReceipt $receipts, protected MarksProgress $progress)
    {
    }

    /** @return array{values?: array<int, string>, skip?: string} */
    public function of(WhatsAppMessage $m): array
    {
        $person = $m->person();
        if (!$person) {
            return $this->skip(__('This person is no longer in the system.'));
        }

        return match ($m->kind) {
            'fee_due', 'fee_late' => $this->fee($m, $person),
            'paid' => $this->paid($m, $person),
            'refused' => $this->refused($m, $person),
            'results' => $this->results($m, $person),
            'application' => $this->application($m, $person),
            'deadline' => $this->deadline($m, $person),
            default => $this->skip(__('Unknown kind of message.')),
        };
    }

    /** The approved text this message uses. */
    public static function textOf(WhatsAppMessage $m): string
    {
        return $m->to_parent ? 'fee_parent' : $m->kind;
    }

    /** What stands in the way of reminding this student today; null when nothing does. */
    public function holdBack(Student $student): ?string
    {
        if ((string) $student->status !== '1') {
            return __('Not an active student any more.');
        }
        $warnings = $this->writer->reasonsToWait($student);

        return $warnings[0] ?? null;
    }

    /** @return Collection what a student owes that may be asked for: not on a plan still waiting for approval */
    public function owed(Student $student): Collection
    {
        return $this->writer->owed($student)->where('held', false)->values();
    }

    protected function fee(WhatsAppMessage $m, Student $student): array
    {
        if ($why = $this->holdBack($student)) {
            return $this->skip($why);
        }
        $owed = $this->owed($student);
        $items = $m->kind === 'fee_late'
            ? $owed->where('late', true)
            : $owed->filter(fn ($o) => !$o['late'] && $o['due'] && $o['due']->toDateString() === ($m->about['due'] ?? ''));
        if ($items->isEmpty()) {
            return $this->skip(__('Paid in the meantime, or the date was changed.'));
        }

        $what = $items->pluck('name')->unique()->implode(', ');
        $amount = StudentActivity::money($items->sum('amount'));
        $date = $this->day($items->min('due'));
        $name = MessageWriter::name($student);

        return ['values' => $m->to_parent
            ? [$this->school(), $name, $what, $amount, $date]
            : [$name, $this->school(), $what, $amount, $date]];
    }

    protected function paid(WhatsAppMessage $m, Student|Application $person): array
    {
        if (($m->about['row'] ?? '') === 'plan') {
            $row = PaymentPlanPayment::active()->find($m->subject_id);
            $handover = $row ? $this->receipts->handoverFromPlanPayment($row) : null;
        } else {
            $row = PaymentReceipt::where('verification_status', 'approved')->find($m->subject_id);
            $handover = $row ? $this->receipts->handoverFromReceipt($row) : null;
        }
        if (!$handover) {
            return $this->skip(__('This payment was taken back.'));
        }

        $left = $person instanceof Student ? (float) $this->writer->owed($person)->sum('amount') : 0.0;

        return ['values' => [
            MessageWriter::name($person), $this->school(), StudentActivity::money($handover['total']), $this->day($handover['date']),
            $handover['legs']->map(fn ($leg) => $this->writer->legName($leg))->unique()->implode(', '),
            $handover['reference'] ?: (string) $row->id,
            $person instanceof Student ? ($left > 0.005 ? StudentActivity::money($left) : __('nothing')) : __('see your application page'),
        ]];
    }

    protected function refused(WhatsAppMessage $m, Student|Application $person): array
    {
        [$row, $state, $note, $amount] = match ($m->about['type'] ?? '') {
            'installment' => [$r = InstallmentPaymentReceipt::find($m->subject_id), optional($r)->status, optional($r)->verification_note, optional($r)->amount],
            'multi' => [$r = MultiPayment::find($m->subject_id), optional($r)->status, optional($r)->admin_note, optional($r)->amount_paid],
            default => [$r = PaymentReceipt::find($m->subject_id), optional($r)->verification_status, optional($r)->verification_note, optional($r)->amount],
        };
        if (!$row || $state !== 'rejected') {
            return $this->skip(__('The decision was changed.'));
        }

        return ['values' => [MessageWriter::name($person), $this->school(), StudentActivity::money($amount), $this->day($row->created_at),
            rtrim(trim((string) $note), '.') ?: __('please ask at the bursary')]];
    }

    protected function results(WhatsAppMessage $m, Student $student): array
    {
        $items = array_map(fn ($subject) => ['enroll' => (int) $m->about['enroll'], 'subject' => (int) $subject, 'type' => (int) $m->about['type']],
            (array) ($m->about['subjects'] ?? []));
        $out = $items ? app(ResultsAnnouncer::class)->published($items) : [];
        if (!collect($out)->contains(fn ($r) => $r['visible']->lte(now()))) {
            return $this->skip(__('The results are not open to this student any more.'));
        }

        return ['values' => [MessageWriter::name($student), (string) ($m->about['name'] ?? __('Exam')), $this->school(), $this->studentPage()]];
    }

    protected function application(WhatsAppMessage $m, Application $application): array
    {
        if ($application->stage !== ($m->about['stage'] ?? null)) {
            return $this->skip(__('The application has moved on since.'));
        }

        return ['values' => [MessageWriter::name($application), $application->registration_no ?: '#' . $application->id, $this->school(),
            preg_replace('~^https?://~', '', rtrim(url('/application/dashboard'), '/'))]];
    }

    protected function deadline(WhatsAppMessage $m, $user): array
    {
        $deadline = MarksDeadline::with('examType')->find($m->subject_id);
        if (!$deadline || $deadline->isPast()) {
            return $this->skip(__('The deadline has passed or was taken away.'));
        }
        $left = $this->marksLeft($deadline)->get((int) $user->id, collect());
        if ($left->isEmpty()) {
            return $this->skip(__('All marks came in.'));
        }
        $codes = $left->pluck('codes')->unique();

        return ['values' => [trim($user->first_name . ' ' . $user->last_name), $this->school(), $deadline->title(),
            __(':date at :time', ['date' => $this->day($deadline->closes_at), 'time' => $deadline->closes_at->format('H:i')]),
            trans_choice('{1} 1 course (:codes)|[2,*] :count courses (:codes)', $left->count(),
                ['count' => $left->count(), 'codes' => $codes->take(4)->implode(', ') . ($codes->count() > 4 ? '…' : '')])]];
    }

    /** Courses not in yet, by lecturer; without those given more time. */
    public function marksLeft(MarksDeadline $deadline): Collection
    {
        return $this->known['left' . $deadline->id] ??= $this->progress
            ->courses((int) $deadline->session_id, (int) $deadline->semester_type, $deadline->examType)
            ->where('state', '!=', MarksProgress::DONE)->where('teacher_id', '>', 0)
            ->reject(fn ($c) => app(MarksDeadlines::class)->extensionFor($deadline, (int) $c['teacher_id'], (int) $c['subject_id']))
            ->groupBy('teacher_id');
    }

    /** Long runs must not answer from what was true when they began. */
    public function forget(): void
    {
        $this->known = [];
    }

    protected function school(): string
    {
        return $this->known['school'] ??= trim((string) optional(Setting::first())->title) ?: (string) config('app.name');
    }

    protected function studentPage(): string
    {
        return config('portals.student_host') ?: preg_replace('~^https?://~', '', url('/student/login'));
    }

    protected function day($date): string
    {
        return Carbon::parse($date)->format('d M Y');
    }

    private function skip(string $why): array
    {
        return ['skip' => $why];
    }
}
