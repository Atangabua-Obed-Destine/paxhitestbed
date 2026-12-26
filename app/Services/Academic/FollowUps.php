<?php

namespace App\Services\Academic;

use App\Models\PerformanceFollowUp;
use App\Services\Mailbox\Mailbox;
use App\Services\Mailbox\Members;
use App\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the school decides to do about a student, a course or a lecturer: who does it, by when, and what came of it. */
class FollowUps
{
    /** Whoever has a say in the results may start one; whoever it is given to may close it. */
    public const MAY = ['exam-publishing-view', 'senate-deliberation-view', MarksDeadlines::PERMISSION];

    public function __construct(private Mailbox $mailbox)
    {
    }

    public static function may(User $user): bool
    {
        return $user->canAny(Performance::SEES) && $user->canAny(self::MAY);
    }

    /**
     * @param  string[]  $ids  student: "student:programme"; course: its key; lecturer: user id
     * @param  array{action:string, assigned_to:?int, due_on:?string, note:?string}  $what
     * @param  array{subject:string, body:string}|null  $message  sent to the students or lecturers themselves
     * @return array{made:int, already:int, told:int, failed:bool}
     */
    public function start(Performance $of, string $about, array $ids, array $what, ?array $message, User $by): array
    {
        $found = $this->about($of, $about, $ids);
        $made = $already = 0;
        DB::transaction(function () use ($found, $of, $about, $what, $by, &$made, &$already) {
            foreach ($found as $f) {
                $key = ['about' => $about] + $f['key'] + ['session_id' => $of->session->id, 'period' => $of->period, 'action' => $what['action'], 'status' => PerformanceFollowUp::OPEN];
                if (PerformanceFollowUp::where($key)->exists()) {
                    $already++;
                    continue;
                }
                PerformanceFollowUp::create($key + [
                    'stage' => $of->stage, 'reason' => $f['reason'], 'figure' => $f['figure'], 'note' => $what['note'] ?? null,
                    'assigned_to' => $what['assigned_to'] ?? $by->id, 'due_on' => $what['due_on'] ?? null, 'created_by' => $by->id,
                ]);
                $made++;
            }
        });

        $to = $message ? $found->pluck('to')->flatten(1)->unique(fn ($m) => Members::key($m))->reject(fn ($m) => $m === [Members::STAFF, (int) $by->id])->values() : collect();
        $told = 0;
        $failed = false;
        if ($to->isNotEmpty()) {
            $me = [Members::STAFF, (int) $by->id];
            $active = $to->filter(fn ($m) => app(Members::class)->active($m))->values();
            try {
                // several people: each gets their own, and answers only the sender
                if ($active->count() === 1) {
                    $this->mailbox->start($me, $active->all(), $message['subject'], $message['body']);
                } elseif ($active->isNotEmpty()) {
                    $this->mailbox->broadcast($me, $active->all(), __('From the performance page') . ', ' . $of->scopeLine(), $message['subject'], $message['body']);
                }
                $told = $active->count();
            } catch (\Throwable $e) {
                report($e);
                $failed = true;
            }
        }

        return compact('made', 'already', 'told', 'failed');
    }

    /** Only what this person sees on the page can be acted on. */
    private function about(Performance $of, string $about, array $ids): Collection
    {
        $findings = new PerformanceFindings($of);

        if ($about === 'student') {
            $why = $findings->atRisk()->keyBy('key');

            return $of->students()->whereIn('key', $ids)->map(fn ($s) => [
                'key' => ['student_id' => $s->id, 'program_id' => $s->programme],
                'reason' => isset($why[$s->key]) ? implode(', ', $why[$s->key]->reasons)
                    : implode(', ', array_filter([$s->rank ? __('place :n of :all', ['n' => $s->rank, 'all' => $s->of]) : null, $s->avg !== null ? __('average :n%', ['n' => $s->avg]) : null,
                        $s->failed ? __('failed :n of :all courses', ['n' => $s->failed, 'all' => $s->in]) : null])),
                'figure' => $s->avg, 'to' => [[Members::STUDENT, $s->id]],
            ])->values();
        }
        if ($about === 'course') {
            $lines = $findings->all()->pluck('lines')->flatten(1)->whereNotNull('course')->groupBy('course');

            return $of->courses()->whereIn('key', $ids)->map(fn ($c) => [
                'key' => ['subject_id' => $c->subject],
                'reason' => ($lines[$c->key] ?? collect())->pluck('text')->implode('; ') ?: ($c->n ? __(':rate% passed, average :avg%', ['rate' => $c->rate, 'avg' => $c->avg]) : __('No marks yet')),
                'figure' => $c->avg, 'to' => collect($c->teachers)->where('active', true)->map(fn ($u) => [Members::STAFF, $u['id']])->values()->all(),
            ])->values();
        }

        return $of->lecturers()->whereIn('id', array_map('intval', $ids))->map(fn ($l) => [
            'key' => ['user_id' => $l->id],
            'reason' => implode('; ', array_filter([
                $l->n ? __(':rate% passed, average :avg%', ['rate' => $l->rate, 'avg' => $l->avg]) : null,
                $l->waiting->isNotEmpty() ? __('marks missing in :courses', ['courses' => $l->waiting->pluck('code')->implode(', ')]) : null,
            ])),
            'figure' => $l->avg, 'to' => $l->active ? [[Members::STAFF, $l->id]] : [],
        ])->values();
    }

    public function close(PerformanceFollowUp $f, bool $done, string $outcome, User $by): void
    {
        $f->update(['status' => $done ? PerformanceFollowUp::DONE : PerformanceFollowUp::DROPPED, 'outcome' => $outcome, 'closed_by' => $by->id, 'closed_at' => now()]);
    }

    public static function mayClose(PerformanceFollowUp $f, User $user): bool
    {
        return (int) $f->assigned_to === (int) $user->id || (int) $f->created_by === (int) $user->id || self::may($user);
    }

    /** Open ones of this period, by what they are about: "student:12:5", "course:s31", "lecturer:7" => list. */
    public static function openIn(Performance $of): Collection
    {
        return PerformanceFollowUp::with(['assignee'])->where('status', PerformanceFollowUp::OPEN)->where('session_id', $of->session?->id)->where('period', $of->period)->get()
            ->groupBy(fn ($f) => match ($f->about) {
                'student' => 'student:' . $f->student_id . ':' . $f->program_id,
                'lecturer' => 'lecturer:' . $f->user_id,
                default => 'course:' . CourseGroups::key((int) $f->subject_id),
            });
    }
}
