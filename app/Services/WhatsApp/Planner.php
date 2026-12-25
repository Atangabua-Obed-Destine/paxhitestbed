<?php

namespace App\Services\WhatsApp;

use App\Models\MarksDeadline;
use App\Models\Student;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppMessage;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Makes the lists of messages to many people: once a day the fees falling due,
 * the late ones and the marks deadlines, and the results when they are
 * published. Each is one list with who is on it and who is left out, and why.
 *
 * In "check" a list waits for an office; in "auto" it goes straight into the
 * line.
 */
class Planner
{
    /** Days a fee is given to arrive before the first "it is late". */
    public const GRACE_DAYS = 3;

    /** After "your results are out", no more of the same for this long. */
    public const RESULTS_QUIET_DAYS = 3;

    public function __construct(protected Outbox $outbox, protected Facts $facts)
    {
    }

    /** Once a day, from the hour messages may go. @return array<string, int> messages per kind */
    public function day(?Carbon $now = null): array
    {
        $now ??= now();
        $account = WhatsAppAccount::current();
        $this->dropOld($now);

        if (!$account->ready() || Outbox::closedNow($account, $now) || ($account->planned_on && $account->planned_on->isSameDay($now))) {
            return [];
        }
        $account->forceFill(['planned_on' => $now->toDateString()])->save();
        $this->facts->forget();

        $made = [];
        foreach (['fee_late' => 'lateFees', 'fee_due' => 'dueFees', 'deadline' => 'deadlines'] as $kind => $make) {
            if (!$account->uses($kind)) {
                continue;
            }
            try {
                $made[$kind] = $this->{$make}($account, $now);
            } catch (\Throwable $e) {
                // One kind must not take the others with it.
                Log::error('WhatsApp list could not be made', ['kind' => $kind, 'error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            }
        }

        return $made;
    }

    protected function lateFees(WhatsAppAccount $account, Carbon $now): int
    {
        $list = $this->open($account, 'fee_late', $now->toDateString(), __('Late fees, :date', ['date' => $now->format('d M Y')]));
        foreach ($this->owing() as $student) {
            $late = $this->facts->owed($student)->filter(fn ($o) => $o['late'] && $o['due']->lte($now->copy()->startOfDay()->subDays(self::GRACE_DAYS)));
            if ($late->isEmpty()) {
                continue;
            }
            // Counted from the oldest unpaid date: a new late fee is a new matter.
            $since = $late->min('due')->toDateString();
            $before = WhatsAppMessage::where('kind', 'fee_late')->where('student_id', $student->id)->where('to_parent', false)
                ->where('once', 'like', "late:{$student->id}:{$since}:%");
            $times = (clone $before)->count();
            $last = (clone $before)->max('created_at');
            if ($times >= (int) $account->setting('late_times')
                || ($last && Carbon::parse($last)->startOfDay()->gt($now->copy()->startOfDay()->subDays((int) $account->setting('late_every'))))) {
                continue;
            }
            $this->add($list, $student, ['subject' => $student->id, 'once' => "late:{$student->id}:{$since}:" . ($times + 1)], $account);
        }

        return $this->close($list);
    }

    protected function dueFees(WhatsAppAccount $account, Carbon $now): int
    {
        $list = $this->open($account, 'fee_due', $now->toDateString(), __('Fees due soon, :date', ['date' => $now->format('d M Y')]));
        $days = collect($account->setting('days_before'))->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 0)->sort()->values();
        foreach ($this->owing() as $student) {
            // Two messages about fees on one morning are one too many.
            if (WhatsAppMessage::where('kind', 'fee_late')->where('student_id', $student->id)->whereDate('created_at', $now->toDateString())->exists()) {
                continue;
            }
            $dates = $this->facts->owed($student)->filter(fn ($o) => $o['due'] && !$o['late'])->map(fn ($o) => $o['due']->toDateString())->unique()->sort();
            foreach ($dates as $due) {
                $left = $now->copy()->startOfDay()->diffInDays(Carbon::parse($due), false);
                // The nearest reminder still ahead, so one missed on a Sunday goes on Monday.
                $step = $days->first(fn ($d) => $left <= $d);
                if ($step === null) {
                    continue;
                }
                $this->add($list, $student, ['subject' => $student->id, 'about' => ['due' => $due], 'once' => "due:{$student->id}:{$due}:{$step}"], $account);
                break;
            }
        }

        return $this->close($list);
    }

    protected function deadlines(WhatsAppAccount $account, Carbon $now): int
    {
        $n = 0;
        $days = collect($account->setting('deadline_days'))->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 0)->sort()->values();
        $deadlines = MarksDeadline::with('examType')->where('closes_at', '>', $now)
            ->where('closes_at', '<=', $now->copy()->addDays(max(1, (int) $days->max()) + 1))->get();
        foreach ($deadlines as $deadline) {
            $left = $now->copy()->startOfDay()->diffInDays($deadline->closes_at->copy()->startOfDay(), false);
            $step = $days->first(fn ($d) => $left <= $d);
            if ($step === null || !$deadline->examType) {
                continue;
            }
            $day = $deadline->closes_at->toDateString();
            $list = $this->open($account, 'deadline', "{$deadline->id}:{$day}:{$step}", __(':title marks close on :date', ['title' => $deadline->title(), 'date' => $deadline->closes_at->format('d M Y')]));
            foreach (User::whereIn('id', $this->facts->marksLeft($deadline)->keys())->where('status', 1)->get() as $lecturer) {
                $this->add($list, $lecturer, ['subject' => $deadline->id, 'once' => "deadline:{$deadline->id}:{$day}:{$step}:{$lecturer->id}"], $account);
            }
            $n += $this->close($list);
        }

        return $n;
    }

    /**
     * Results were published. Courses published one after the other make one
     * message for a student, not one each.
     *
     * @param array<int, array{enroll:int, student:int, subject:int, type:int, visible:Carbon, session:int, semester:int}> $rows of one exam type
     */
    public function results(array $rows, string $typeName): int
    {
        $account = WhatsAppAccount::current();
        if (!$rows || !$account->uses('results')) {
            return 0;
        }
        $type = (int) $rows[0]['type'];
        $visible = collect($rows)->max('visible');
        $day = $visible->toDateString();
        $list = $this->open($account, 'results', "{$type}:{$day}", __(':type results, :date', ['type' => $typeName, 'date' => $visible->format('d M Y')]));
        // Time to notice a mistake and take the results back.
        $after = now()->addMinutes(30)->max($visible);

        $students = Student::whereIn('id', collect($rows)->pluck('student')->unique())->where('status', '1')->get()->keyBy('id');
        foreach (collect($rows)->groupBy('student') as $id => $own) {
            if (!$student = $students->get($id)) {
                continue;
            }
            // An office that publishes course by course for a week does not write every day.
            $same = "results:{$id}:{$type}:{$own[0]['session']}-{$own[0]['semester']}:";
            if (WhatsAppMessage::where('kind', 'results')->where('student_id', $id)->where('once', 'like', $same . '%')
                ->where('created_at', '>', now()->subDays(self::RESULTS_QUIET_DAYS))->exists()) {
                continue;
            }
            $this->add($list, $student, [
                'subject' => $type, 'after' => $after, 'once' => $same . $day,
                'about' => ['type' => $type, 'name' => $typeName, 'enroll' => $own[0]['enroll'], 'subjects' => $own->pluck('subject')->unique()->values()->all()],
            ], $account);
        }

        return $this->close($list);
    }

    /** Active students with something unpaid. */
    protected function owing()
    {
        return Student::where('status', '1')->whereIn('id', DB::table('fees')->join('student_enrolls', 'student_enrolls.id', '=', 'fees.student_enroll_id')
            ->whereIn('fees.status', ['0', '2'])->select('student_enrolls.student_id'))->orderBy('id')->lazyById(100);
    }

    /** @return array{batch: WhatsAppBatch, added: int, left: array} */
    protected function open(WhatsAppAccount $account, string $kind, string $about, string $title): array
    {
        $status = $account->mode($kind) === WhatsAppAccount::AUTO ? WhatsAppBatch::SENT : WhatsAppBatch::CHECK;
        // More for a list that is still being looked at is added to it.
        $batch = WhatsAppBatch::where('kind', $kind)->where('about', $about)->where('status', $status)->latest('id')->first()
            ?: new WhatsAppBatch(['kind' => $kind, 'about' => $about, 'title' => mb_substr($title, 0, 191), 'status' => $status]);

        return ['batch' => $batch, 'added' => 0, 'left' => $batch->left_out ?? []];
    }

    protected function add(array &$list, $person, array $m, WhatsAppAccount $account): void
    {
        $batch = $list['batch'];
        if (!$batch->exists) {
            $batch->save();
        }
        foreach ($account->setting('parents') && $person instanceof Student && in_array($batch->kind, ['fee_due', 'fee_late'], true) ? [false, true] : [false] as $parent) {
            if ($parent && $this->outbox->unwilling($person, true)) {
                continue; // most say no to this: not worth a line in the list
            }
            $got = $this->outbox->prepare($batch->kind, $person, ['batch' => $batch, 'parent' => $parent, 'once' => $m['once'] . ($parent ? ':parent' : '')] + $m);
            if ($got instanceof WhatsAppMessage) {
                $list['added']++;
            } elseif (is_string($got)) {
                $list['left'][($parent ? 'p' : 's') . $person->id] = [
                    'name' => trim($person->first_name . ' ' . $person->last_name) . ($parent ? ' (' . __('parent') . ')' : ''), 'why' => $got,
                ];
            }
        }
    }

    protected function close(array $list): int
    {
        $batch = $list['batch'];
        if (!$batch->exists) {
            return 0;
        }
        if (!$batch->messages()->exists()) {
            // Nobody to write to: no empty list for the office to open.
            $batch->delete();
            if ($list['left']) {
                Log::info('WhatsApp: nobody on this list may be written to', ['kind' => $batch->kind, 'left_out' => count($list['left'])]);
            }

            return 0;
        }
        $batch->update(['left_out' => $list['left']]);

        return $list['added'];
    }

    /** A list nobody looked at is out of date: its messages are left out, not sent late. */
    protected function dropOld(Carbon $now): void
    {
        foreach (WhatsAppBatch::toCheck()->where('created_at', '<', $now->copy()->subDays(WhatsAppBatch::KEEP_DAYS))->get() as $batch) {
            $batch->messages()->where('status', WhatsAppMessage::CHECK)
                ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('Nobody checked the list in time.')]);
            $batch->update(['status' => WhatsAppBatch::DROPPED, 'decided_at' => $now]);
        }
    }
}
