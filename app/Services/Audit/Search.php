<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the audit page is asked for, and the actions that answer it. */
class Search
{
    public const PERIODS = ['today' => 'Today', 'yesterday' => 'Yesterday', '7' => 'Last 7 days', '30' => 'Last 30 days', '365' => 'Last 12 months', 'all' => 'All time', 'dates' => 'Between two dates'];
    public const WHO = ['staff' => 'All staff', 'students' => 'All students', 'applicants' => 'All applicants', 'system' => 'The system, by itself'];

    public string $period;
    public ?Carbon $from = null;
    public ?Carbon $to = null;
    public ?string $who;
    public ?string $area;
    public ?string $kind;
    public ?string $flag;
    public ?string $text;
    public ?array $about = null;   // [student|staff|application, id]
    public ?array $record = null;  // [table, id]
    public bool $everything;
    public bool $night;

    public function __construct(Request $request)
    {
        $pick = fn (string $name, array $allowed) => is_scalar($request->input($name)) && in_array((string) $request->input($name), array_map('strval', array_keys($allowed)), true) ? (string) $request->input($name) : null;

        $this->area = $pick('area', Catalogue::AREAS);
        $this->kind = $pick('kind', Catalogue::KINDS);
        $this->flag = $request->input('flag') === 'any' ? 'any' : $pick('flag', Catalogue::FLAGS);
        $this->text = is_string($request->input('q')) && trim($request->input('q')) !== '' ? Str::limit(trim($request->input('q')), 100, '') : null;
        $this->everything = $request->boolean('all');
        $this->night = $request->boolean('night');
        $this->who = is_string($request->input('who')) && (isset(self::WHO[$request->input('who')]) || preg_match('/^(staff|student|applicant):\d+$/', $request->input('who'))) ? $request->input('who') : null;

        if (is_string($request->input('about')) && preg_match('/^(student|staff|application):(\d+)$/', $request->input('about'), $m)) {
            $this->about = [$m[1], (int) $m[2]];
        }
        if (is_string($request->input('record')) && preg_match('/^([a-z0-9_]+):(\d+)$/', $request->input('record'), $m)) {
            $this->record = [$m[1], (int) $m[2]];
        }

        $day = function ($v) {
            try {
                return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::createFromFormat('Y-m-d', $v)->startOfDay() : null;
            } catch (\Throwable $e) {
                return null;
            }
        };
        $from = $day($request->input('from'));
        $to = $day($request->input('to'));
        // The history of one record or one person is looked at from the start.
        $usual = $from || $to ? 'dates' : ($this->about || $this->record ? 'all' : '30');
        $this->period = $pick('period', self::PERIODS) ?? $usual;
        if ($this->period === 'dates' && !$from && !$to) {
            $this->period = $usual === 'dates' ? '30' : $usual;
        }

        [$this->from, $this->to] = match ($this->period) {
            'today' => [now()->startOfDay(), null],
            'yesterday' => [now()->subDay()->startOfDay(), now()->startOfDay()],
            '7', '30', '365' => [now()->subDays((int) $this->period - 1)->startOfDay(), null],
            'dates' => $from && $to && $from->gt($to) ? [$to, $from->copy()->addDay()] : [$from, $to?->copy()->addDay()],
            default => [null, null],
        };
    }

    /** The filters again, for a link that changes one of them. */
    public function link(array $change = []): array
    {
        return array_filter($change + [
            'period' => $this->period, 'from' => $this->period === 'dates' ? $this->from?->toDateString() : null, 'to' => $this->period === 'dates' ? $this->to?->copy()->subDay()->toDateString() : null,
            'who' => $this->who, 'area' => $this->area, 'kind' => $this->kind, 'flag' => $this->flag, 'q' => $this->text, 'about' => $this->about ? implode(':', $this->about) : null,
            'record' => $this->record ? implode(':', $this->record) : null, 'all' => $this->everything ? 1 : null, 'night' => $this->night ? 1 : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Actions, newest first. */
    public function actions(): Builder
    {
        $q = $this->scope();
        $has = fn (Builder $q, string $column, string $value) => $q->where($column, 'like', '%,' . $value . ',%');

        if ($this->area) {
            $has($q, 'areas', $this->area);
        }
        if ($this->kind) {
            $has($q, 'kinds', $this->kind);
        }
        if ($this->flag) {
            $this->flag === 'any' ? $q->whereNotNull('flags') : $has($q, 'flags', $this->flag);
        }

        return $q->orderByDesc('id');
    }

    /** Period, person and words: what the counts at the top are counted over. */
    private function scope(): Builder
    {
        $q = AuditLog::query()->where('lead', true);
        if (!$this->everything) {
            $q->where('routine', false);
        }
        $this->within($q);

        if ($this->who) {
            $staff = [\App\User::class, 'App\Models\User'];
            [$kind, $id] = explode(':', $this->who) + [1 => null];
            match (true) {
                $this->who === 'staff' => $q->whereIn('user_type', $staff),
                $this->who === 'students' => $q->where('user_type', \App\Models\Student::class),
                $this->who === 'applicants' => $q->where(fn ($w) => $w->where('user_type', \App\Models\Applicant::class)->orWhere(fn ($o) => $o->whereNull('user_id')->where('who', 'like', '%applicant%'))),
                $this->who === 'system' => $q->whereIn('source', ['task', 'server', 'provider']),
                $kind === 'staff' => $q->where(fn ($w) => $w->where(fn ($o) => $o->whereIn('user_type', $staff)->where('user_id', $id))->orWhere('acting_admin_id', $id)),
                default => $q->where('user_type', $kind === 'student' ? \App\Models\Student::class : \App\Models\Applicant::class)->where('user_id', $id),
            };
        }
        if ($this->about) {
            $q->whereIn('id', $this->under(fn ($w) => $w->where('about_type', $this->about[0])->where('about_id', $this->about[1])));
        }
        if ($this->record) {
            $q->whereIn('id', $this->under(fn ($w) => $w->where('table_name', $this->record[0])->where('auditable_id', $this->record[1])));
        }
        if ($this->night) {
            $q->whereRaw('(hour(created_at) >= 22 or hour(created_at) < 5)')->whereIn('user_type', [\App\User::class, 'App\Models\User']);
        }
        if ($this->text) {
            $this->words($q, $this->text);
        }

        return $q;
    }

    private function within($q): void
    {
        $this->from && $q->where('created_at', '>=', $this->from);
        $this->to && $q->where('created_at', '<', $this->to);
    }

    /** The actions of the lines that fit. */
    private function under(callable $fit): \Closure
    {
        return function ($sub) use ($fit) {
            $sub->selectRaw('coalesce(action_id, id)')->from('audit_logs');
            $fit($sub);
        };
    }

    private function words(Builder $q, string $text): void
    {
        if (preg_match('/^#(\d+)$/', $text, $m)) {
            $q->whereIn('id', $this->under(fn ($w) => $w->where('id', $m[1])));

            return;
        }
        // every word must be there, in any order: "awah tuition"
        foreach (array_slice(array_filter(preg_split('/\s+/', $text)), 0, 6) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $q->whereIn('id', $this->under(function ($w) use ($like, $word) {
                $this->within($w);
                $w->where(function ($o) use ($like, $word) {
                    $o->where('subject', 'like', $like)->orWhere('who', 'like', $like)->orWhere('note', 'like', $like)
                        ->orWhere('description', 'like', $like)->orWhere('ip_address', 'like', $like)->orWhere('route', 'like', $like);
                    // an amount or a reference is only in the values themselves
                    if (mb_strlen($word) >= 3) {
                        $amount = str_replace([',', ' '], '', $word);
                        $in = is_numeric($amount) ? '%' . $amount . '%' : $like;
                        $o->orWhere('new_values', 'like', $in)->orWhere('old_values', 'like', $in);
                    }
                });
            }));
        }
    }

    /** @return array<string, int> how many actions carry each warning */
    public function warnings(): array
    {
        $parts = [];
        foreach (array_keys(Catalogue::FLAGS) as $flag) {
            $parts[] = "coalesce(sum(flags like '%,{$flag},%'), 0) as `{$flag}`";
        }
        $row = $this->scope()->toBase()->selectRaw(implode(', ', $parts) . ', count(flags) as `any`')->first();

        return array_map('intval', (array) $row);
    }

    /**
     * For each action: its few most telling changes, and a count of the rest.
     *
     * @return array{0: Collection, 1: Collection}
     */
    public function changesOf(Collection $actions, int $each = 3): array
    {
        $ids = $actions->pluck('id')->all();
        if (!$ids) {
            return [collect(), collect()];
        }

        $first = '(c.id is null)'; // nobody in particular; MySQL 8 takes a bare number for a column's position
        $bind = [];
        if ($this->about) {
            $first = '(about_type = ? and about_id = ?)';
            $bind = $this->about;
        } elseif ($this->record) {
            $first = '(table_name = ? and auditable_id = ?)';
            $bind = $this->record;
        }

        $ranked = DB::table('audit_logs as c')->join('audit_logs as l', 'l.id', '=', 'c.action_id')->whereIn('c.action_id', $ids)->where('c.routine', false)
            ->select('c.id')->selectRaw('row_number() over (partition by c.action_id order by ' . str_replace(['about_', 'table_name', 'auditable_id'], ['c.about_', 'c.table_name', 'c.auditable_id'], $first)
                // what the ledger makes of it comes after the thing itself
                . " desc, (c.subject <=> l.subject) desc, (c.table_name in ('journal_entries', 'journal_entry_lines', 'transactions', 'transaction_mappings', 'chart_of_accounts', 'payment_account_transactions')) asc, (c.flags is not null) desc, c.id) as place", $bind);
        $chosen = DB::query()->fromSub($ranked, 'r')->where('place', '<=', $each)->pluck('id');

        $changes = AuditLog::whereIn('id', $chosen)->get()->sortBy(fn ($r) => array_search($r->id, $chosen->all(), true))->groupBy('action_id');
        $rest = DB::table('audit_logs')->whereIn('action_id', $ids)->where('routine', false)
            ->groupBy('action_id', 'event', 'table_name')->selectRaw('action_id, event, table_name, sum(coalesce(changes, 1)) as n, min(id) as first')->orderBy('first')->get()->groupBy('action_id');

        return [$changes, $rest];
    }

    /** Students, staff and applications that answer to a name or a number. */
    public static function people(string $text): Collection
    {
        $words = array_slice(array_filter(preg_split('/\s+/', trim($text))), 0, 5);
        if (!$words) {
            return collect();
        }

        $found = collect();
        foreach (['student' => ['students', 'student_id'], 'staff' => ['users', 'staff_id'], 'application' => ['applications', 'registration_no']] as $kind => [$table, $number]) {
            $q = DB::table($table)->select('id', 'first_name', 'last_name', $number . ' as number');
            if ($kind === 'application') {
                $q->whereNull('student_id'); // admitted ones are found as students
            }
            $exact = (clone $q)->where($number, trim($text))->limit(2)->get();
            if ($exact->isEmpty()) {
                foreach ($words as $w) {
                    $like = '%' . addcslashes($w, '%_\\') . '%';
                    $q->where(fn ($o) => $o->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere($number, 'like', $like));
                }
                $exact = $q->orderBy('first_name')->limit(10)->get();
            }
            $found = $found->concat($exact->map(fn ($r) => ['key' => $kind . ':' . $r->id, 'kind' => $kind, 'name' => trim($r->first_name . ' ' . $r->last_name), 'number' => $r->number]));
        }

        return $found->take(15)->values();
    }
}
