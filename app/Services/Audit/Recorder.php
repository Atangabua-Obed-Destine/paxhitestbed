<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Writes the audit trail.
 *
 * One request (or one background task) is one action: who, from where, doing
 * what, and how it ended. Every row it adds, changes or deletes is a line under
 * that action, with the values before and after. The action of a form is
 * written before the page starts its work, so that one that crashed half-way is
 * still there, marked as not finished.
 *
 * Recording never stops the school's work: when a line cannot be written, the
 * change goes through and the line is kept in storage/logs/audit-missed.log.
 */
class Recorder
{
    use DetectsConcurrencyErrors;

    /** Signing in is a line of its own, and not something done under another. */
    private const SIGNING = ['logged_in', 'logged_out', 'failed_login', 'login_blocked'];

    /** Forms that only ask something, or save by themselves every few seconds. */
    private const QUIET_ROUTES = [
        'filter-*', '*.preview*', '*.autosave', '*.draft', '*.save-draft', '*.dry-run', '*.validate-swap', '*.get-courses', '*.get-programs',
        'api.popups.*', 'student.e-library.progress', '*.activity.ask', '*.review.*', 'login', 'logout', '*.login', '*.logout', 'application.authenticate',
        'admin.whatsapp-office.seen', 'verify-purchase',
    ];

    private ?array $action = null;
    private array $outer = [];
    private array $expecting = [];
    private ?bool $ready = null;
    private ?bool $on = null;

    // ── What is happening ────────────────────────────────────────────────

    public function begin(Request $request): void
    {
        $this->push($this->fromRequest($request));

        if ($this->on() && !$request->isMethodSafe() && !$this->isQuiet($request) && ($this->action['person'] || $this->action['source'] !== 'web')) {
            $this->open();
        }
    }

    public function beginTask(string $name, string $source = 'task'): void
    {
        $this->push([
            'id' => null, 'level' => 0, 'person' => null, 'acting' => null, 'source' => $source, 'route' => Str::limit($name, 117), 'method' => null,
            'url' => null, 'ip' => null, 'agent' => null, 'typed' => null, 'written' => 0, 'told' => false,
        ]);
    }

    private function push(array $action): void
    {
        if ($this->action) {
            $this->outer[] = $this->action;
        }
        $this->action = $action;
        $this->expecting = [];
    }

    /** Ends the action. Returns its line, when it has one, for afterwards(). */
    public function end(string $outcome = 'done', ?string $note = null, ?string $event = null): ?int
    {
        $action = $this->action;
        $this->action = array_pop($this->outer);
        $this->expecting = [];

        if (!$action || !$action['id'] || !$this->on()) {
            return null;
        }

        try {
            // Somebody who signed in, or registered, during this very request.
            $person = $action['person'] ?: ($action['source'] === 'web' ? $this->person() : null);
            $line = ['outcome' => $outcome, 'note' => $note ? Str::limit($note, 490) : null, 'updated_at' => now()];
            if (!$action['person'] && $person && !$action['told']) {
                $line += ['user_type' => $person['type'], 'user_id' => $person['id'], 'who' => $person['name']];
            }
            if ($event) {
                $line['event'] = $event;
            }
            // What was typed matters when it was not done, or left no other trace.
            if ($action['typed'] && !$action['told'] && ($outcome !== 'done' || !$action['written'])) {
                $line['new_values'] = $this->json(['typed' => $action['typed']]);
            }
            DB::table('audit_logs')->where('id', $action['id'])->update($line);
        } catch (\Throwable $e) {
            $this->failed($e, ['action' => $action['id'], 'outcome' => $outcome]);
        }

        return $action['id'];
    }

    /** Names, areas and warnings of the finished action, once the page has been sent. */
    public function afterwards(?int $id): void
    {
        if (!$id || !$this->on()) {
            return;
        }
        try {
            app(Preparer::class)->action($id);
        } catch (\Throwable $e) {
            // audit:nightly fills in whatever is left
            Log::warning('Audit trail: a finished action could not be summed up', ['action' => $id, 'error' => $e->getMessage()]);
        }
    }

    public function taskIs(string $name): bool
    {
        return $this->action !== null && !$this->outer && $this->action['source'] === 'task' && $this->action['route'] === Str::limit($name, 117);
    }

    public function busy(): bool
    {
        return $this->action !== null;
    }

    public function currentAction(): ?int
    {
        return $this->action['id'] ?? null;
    }

    /** A page that saves nothing but matters: a file taken, a door refused. */
    public function openNow(): void
    {
        if ($this->on() && $this->action && !$this->action['id']) {
            $this->open();
        }
    }

    private function open(): void
    {
        $a = $this->action;
        $this->action['level'] = DB::transactionLevel();
        $this->action['id'] = $this->write([
            'event' => 'action', 'auditable_type' => '', 'auditable_id' => null, 'outcome' => 'unfinished', 'lead' => true, 'description' => null,
        ] + $this->circumstances($a));
    }

    /** The action's own line was written inside something the database has now taken back. */
    public function rolledBack(int $level): void
    {
        if ($this->action && $this->action['id'] && $this->action['level'] > $level) {
            $this->action['id'] = null;
        }
        foreach ($this->outer as $i => $outer) {
            if ($outer['id'] && $outer['level'] > $level) {
                $this->outer[$i]['id'] = null;
            }
        }
    }

    private function fromRequest(Request $request): array
    {
        $route = optional($request->route())->getName();
        $person = $this->person($request);
        $callback = $route && (Str::is(['*.webhook', '*.callback', 'payment.*.return', 'payment.*.success'], $route)) || $request->is('*/webhook');

        return [
            'id' => null, 'level' => 0, 'person' => $person, 'acting' => $this->acting($person),
            'source' => $callback && !$person ? 'provider' : 'web',
            'route' => $route ? Str::limit($route, 117) : null,
            'method' => $request->getRealMethod() === 'GET' ? 'GET' : $request->method(),
            'url' => Secrets::url($request->fullUrl()), 'ip' => $request->ip(), 'agent' => Str::limit((string) $request->userAgent(), 490) ?: null,
            'typed' => $request->isMethodSafe() ? null : $this->typed($request), 'written' => 0, 'told' => false,
        ];
    }

    private function typed(Request $request): array
    {
        $typed = Secrets::hide($request->except(['_token', '_method']), true) ?? [];
        array_walk_recursive($typed, function (&$v) {
            $v = is_string($v) ? Str::limit($v, 300) : (is_scalar($v) || $v === null ? $v : '(file)');
        });

        return strlen((string) json_encode($typed)) > 8000 ? array_slice($typed, 0, 12, true) + ['…' => __('more was typed than is kept here')] : $typed;
    }

    private function isQuiet(Request $request): bool
    {
        $route = optional($request->route())->getName();

        return $route ? Str::is(self::QUIET_ROUTES, $route) : $request->is('admin/login', 'student/login', 'application/login');
    }

    /** Who is signed in, judged by the portal the page belongs to. */
    public function person(?Request $request = null): ?array
    {
        try {
            $request ??= request();
            $order = $request->is('student', 'student/*') ? ['student', 'web', 'applicant']
                : ($request->is('application', 'application/*') ? ['applicant', 'web', 'student'] : ['web', 'student', 'applicant']);
            foreach ($order as $guard) {
                if (Auth::guard($guard)->check()) {
                    return $this->describe(Auth::guard($guard)->user());
                }
            }
        } catch (\Throwable $e) {
            // no session on this request
        }

        return null;
    }

    private function describe($user): array
    {
        return [
            'type' => get_class($user), 'id' => $user->getAuthIdentifier(),
            'name' => Str::limit(trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: (string) ($user->email ?? ''), 145),
        ];
    }

    /** The member of staff behind a student or applicant session they opened. */
    private function acting(?array $person): ?int
    {
        $key = ['App\Models\Student' => 'impersonate_admin_id', 'App\Models\Applicant' => 'impersonate_applicant_admin_id'][$person['type'] ?? ''] ?? null;
        try {
            return $key && request()->hasSession() ? (((int) request()->session()->get($key)) ?: null) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function circumstances(?array $a): array
    {
        $person = $a['person'] ?? null;

        return [
            'user_id' => $person['id'] ?? null, 'user_type' => $person['type'] ?? null, 'who' => $person['name'] ?? null,
            'acting_admin_id' => $a['acting'] ?? null, 'source' => $a['source'] ?? 'server', 'route' => $a['route'] ?? null, 'method' => $a['method'] ?? null,
            'url' => $a['url'] ?? null, 'ip_address' => $a['ip'] ?? null, 'user_agent' => $a['agent'] ?? null,
        ];
    }

    // ── What a model is about to write ───────────────────────────────────

    public function modelWriting(string $op, Model $model): void
    {
        if (!$this->watching($model->getTable(), $op)) {
            return;
        }
        $this->expecting[] = ['op' => $op, 'table' => $model->getTable(), 'model' => $model];
        if (count($this->expecting) > 60) {
            array_shift($this->expecting);
        }
    }

    public function claimInsert(string $table, array $values): ?array
    {
        for ($i = count($this->expecting) - 1; $i >= 0; $i--) {
            $e = $this->expecting[$i];
            if ($e['op'] === 'insert' && $e['table'] === $table && count($values) === count($e['model']->getAttributes()) && $values == $e['model']->getAttributes()) {
                array_splice($this->expecting, $i, 1);

                return $e;
            }
        }

        return null;
    }

    /** The model behind this update or delete, or null when it is written directly. */
    public function claim(string $op, string $table, array $wheres): ?array
    {
        for ($i = count($this->expecting) - 1; $i >= 0; $i--) {
            $e = $this->expecting[$i];
            // a model that is only marked as deleted is an update to the database
            $fits = $e['op'] === $op || ($op === 'update' && $e['op'] === 'delete' && method_exists($e['model'], 'bootSoftDeletes'));
            if (!$fits || $e['table'] !== $table || !$this->isAbout($e['model'], $wheres)) {
                continue;
            }
            array_splice($this->expecting, $i, 1);

            return $e;
        }

        return null;
    }

    private function isAbout(Model $model, array $wheres): bool
    {
        $name = $model->getKeyName();
        $key = $model->getRawOriginal($name) ?? $model->getKey();
        if (!$name || $key === null) {
            return $model instanceof \Illuminate\Database\Eloquent\Relations\Pivot;
        }
        foreach ($wheres as $w) {
            if (($w['type'] ?? '') === 'Basic' && ($w['operator'] ?? '') === '=' && ($w['boolean'] ?? 'and') === 'and'
                && last(explode('.', (string) (is_string($w['column'] ?? null) ? $w['column'] : ''))) === $name && (string) $w['value'] === (string) $key) {
                return true;
            }
        }

        return false;
    }

    public function original(array $claimed): array
    {
        return $claimed['model']->getRawOriginal() ?: $claimed['model']->getAttributes();
    }

    public function modelCreated(array $claimed, $id, array $values): void
    {
        $model = $claimed['model'];
        $key = $model->getKeyName();
        if ($id !== null && $key) {
            $values = [$key => $id] + $values;
        }
        $this->safely(fn () => $this->add('created', $model->getTable(), get_class($model), $id ?? $values[$key] ?? null, null, $this->plain($values), $this->wording($model, 'created', $id)));
    }

    public function modelChanged(array $claimed, array $values): void
    {
        $model = $claimed['model'];
        $this->safely(function () use ($claimed, $model, $values) {
            if ($claimed['op'] === 'delete') {
                $this->modelDeleted($claimed);

                return;
            }
            $old = $new = [];
            foreach ($values as $field => $value) {
                $field = last(explode('.', $field));
                $old[$field] = $model->getRawOriginal($field);
                $new[$field] = $value instanceof Expression ? $model->getAttributes()[$field] ?? null : $value;
            }
            $this->changed($model->getTable(), get_class($model), $model->getKey(), $old, $new, fn () => $this->wording($model, 'updated'));
        });
    }

    public function modelDeleted(array $claimed): void
    {
        $model = $claimed['model'];
        $this->safely(fn () => $this->add('deleted', $model->getTable(), get_class($model), $model->getKey(), $this->original($claimed), null, $this->wording($model, 'deleted')));
    }

    /** Words some models have for their own changes. */
    private function wording(Model $model, string $event, $id = null): ?string
    {
        if (!method_exists($model, 'getAuditDescription')) {
            return null;
        }
        try {
            $copy = clone $model;
            if ($id !== null) {
                $copy->setAttribute($model->getKeyName(), $id);
                $copy->exists = true;
            }

            return $copy->getAuditDescription($event);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── What is written without a model ──────────────────────────────────

    public function watching(string $table, string $op): bool
    {
        return $table !== 'audit_logs' && $this->on() && Catalogue::watches($table, $op) && (config('audit.watch_tables', true) || $this->expecting);
    }

    /** The rows a direct update or delete is about to touch; null when they are too many or cannot be read. */
    public function before(WatchedBuilder $query): ?array
    {
        if (!config('audit.watch_tables', true)) {
            return null;
        }
        try {
            $most = (int) config('audit.row_limit', 200);
            $copy = clone $query;
            $copy->columns = [$query->tableAlias() . '.*'];
            if ($copy->limit === null || $copy->limit > $most) {
                $copy->limit($most + 1);
            }
            $rows = array_map(fn ($r) => (array) $r, $copy->get()->all());

            return count($rows) > $most ? null : $rows;
        } catch (\Throwable $e) {
            if ($this->mustStop($e)) {
                throw $e;
            }

            return null;
        }
    }

    public function rowsAdded(string $table, array $values, $id = null, ?int $count = null, string $event = 'created'): void
    {
        if (!config('audit.watch_tables', true)) {
            return;
        }
        $this->safely(function () use ($table, $values, $id, $count, $event) {
            $rows = is_array(reset($values)) ? array_values($values) : [$values];
            if (count($rows) > config('audit.row_limit', 200)) {
                $this->manyRows($event, $table, $count ?? count($rows), [], $this->plain($rows[0]));

                return;
            }
            foreach ($rows as $row) {
                $row = $this->plain($row);
                if ($id !== null) {
                    $row = ['id' => $id] + $row;
                }
                $this->add($event, $table, Catalogue::typeOf($table), $row['id'] ?? null, null, $row);
            }
        });
    }

    public function rowsChanged(string $table, array $values, ?array $before, int $changed): void
    {
        if (!config('audit.watch_tables', true)) {
            return;
        }
        $this->safely(function () use ($table, $values, $before, $changed) {
            $values = array_combine(array_map(fn ($f) => last(explode('.', $f)), array_keys($values)), $values);
            if ($before === null) {
                $this->manyRows('updated', $table, $changed, [], $this->plain(array_diff_key($values, array_flip(['updated_at']))));

                return;
            }

            // "add one to it": only the database knows what came out
            $computed = array_filter($values, fn ($v) => $v instanceof Expression);
            $after = [];
            if ($computed && isset($before[0]['id'])) {
                foreach (DB::table($table)->whereIn('id', array_column($before, 'id'))->get() as $r) {
                    $after[$r->id] = (array) $r;
                }
            }

            foreach ($before as $row) {
                // only marked as deleted, but gone for everybody who looks for it
                if (!empty($values['deleted_at']) && array_key_exists('deleted_at', $row) && $row['deleted_at'] === null) {
                    $this->add('deleted', $table, Catalogue::typeOf($table), $row['id'] ?? null, $this->plain($row), null);
                    continue;
                }
                $old = $new = [];
                foreach ($values as $field => $value) {
                    $old[$field] = $row[$field] ?? null;
                    $new[$field] = $value instanceof Expression ? ($after[$row['id'] ?? 0][$field] ?? '(' . __('worked out by the database') . ')') : $value;
                }
                // a link has no number of its own: say which one it is
                $this->changed($table, Catalogue::typeOf($table), $row['id'] ?? null, $old, $new, null, isset($row['id']) ? [] : $row);
            }
        });
    }

    public function rowsDeleted(string $table, ?array $before, int $deleted): void
    {
        if (!config('audit.watch_tables', true)) {
            return;
        }
        $this->safely(function () use ($table, $before, $deleted) {
            if ($before === null) {
                $this->manyRows('deleted', $table, $deleted, [], []);

                return;
            }
            foreach ($before as $row) {
                $this->add('deleted', $table, Catalogue::typeOf($table), $row['id'] ?? null, $row, null);
            }
        });
    }

    public function goingWith(string $table, array $rows): array
    {
        if (!$rows || !config('audit.watch_tables', true)) {
            return [];
        }
        try {
            return BelongingRows::of($table, $rows);
        } catch (\Throwable $e) {
            if ($this->mustStop($e)) {
                throw $e;
            }

            return [];
        }
    }

    public function rowsLost(array $lost): void
    {
        $this->safely(function () use ($lost) {
            foreach ($lost as $l) {
                $this->add('deleted', $l['table'], Catalogue::typeOf($l['table']), $l['row']['id'] ?? null, $l['row'], null, __('Removed together with the record it belonged to'));
            }
        });
    }

    /** One line for a statement that touched very many rows. */
    public function manyRows(string $event, string $table, int $count, array $old, array $new): void
    {
        if (!config('audit.watch_tables', true)) {
            return;
        }
        $this->safely(fn () => $this->add($event, $table, Catalogue::typeOf($table), null, $old ?: null, $new ?: null, null, ['changes' => $count]));
    }

    // ── Lines ────────────────────────────────────────────────────────────

    private function changed(string $table, string $type, $id, array $old, array $new, ?callable $words = null, array $context = []): void
    {
        foreach ($new as $field => $value) {
            if (Catalogue::isNoise($field) || Values::same($old[$field] ?? null, $value)) {
                unset($old[$field], $new[$field]);
            }
        }
        // who saved it is already on the line
        $told = array_diff(array_keys($new), ['updated_by', 'state_changed_at', 'state_changed_by']);
        if (!$told) {
            return;
        }
        $this->add('updated', $table, $type, $id, $this->plain($context + $old), $this->plain($context + $new), $words ? $words() : null);
    }

    /** Also for what is said by hand: $recorder->say('impersonated', $student, '...'). */
    public function say(string $event, Model $about, ?string $description = null, ?array $old = null, ?array $new = null, $person = null): void
    {
        $this->safely(fn () => $this->add($event, $about->getTable(), get_class($about), $about->getKey(), $old, $new, $description, $person
            ? ['user_id' => $person->getAuthIdentifier(), 'user_type' => get_class($person), 'who' => $this->describe($person)['name'], 'acting_admin_id' => null] : []));
    }

    public function add(string $event, string $table, string $type, $id, ?array $old, ?array $new, ?string $description = null, array $more = []): void
    {
        if (!$this->on()) {
            return;
        }
        if (!$this->action) {
            $this->beginServer();
        }
        if (!$this->action['person'] && !empty($more['user_id'])) {
            $this->action['person'] = ['type' => $more['user_type'], 'id' => $more['user_id'], 'name' => $more['who']];
        }
        $alone = !$this->action['id'] && in_array($event, self::SIGNING, true);
        if (!$this->action['id'] && !$alone) {
            $this->open();
        }
        $this->action['written']++;

        $line = $this->write($more + [
            'event' => $event, 'auditable_type' => $type, 'auditable_id' => is_numeric($id) && $id >= 0 ? $id : null, 'table_name' => $table,
            'old_values' => $this->json(Secrets::hide($old)), 'new_values' => $this->json(Secrets::hide($new)),
            'description' => $description, 'lead' => $alone || !$this->action['id'], 'action_id' => $this->action['id'],
        ] + $this->circumstances($this->action));
        if ($alone) {
            $this->standsFor($line);
        }
    }

    /** From here on, what this request does belongs under this line. */
    private function standsFor(?int $line): void
    {
        $this->action['id'] = $line;
        $this->action['level'] = DB::transactionLevel();
        $this->action['told'] = true;
    }

    /** A line made and finished outside any page, such as a sign-in turned away at the door. */
    public function alone(string $event, string $table, $id, array $new, ?string $description = null): void
    {
        $this->push($this->fromRequest(request()));
        $this->safely(fn () => $this->add($event, $table, Catalogue::typeOf($table), $id, null, $new, $description));
        $this->afterwards($this->end('stopped'));
    }

    /** AuditLog::create() from a controller: put in its place among the others. */
    public function place(AuditLog $line): void
    {
        if (!$this->on()) {
            return;
        }
        $a = $this->action;
        $line->table_name ??= Catalogue::tableOf($line->getRawOriginal('auditable_type') ?? $line->getAttributes()['auditable_type'] ?? null);
        $line->source ??= $a['source'] ?? (app()->runningInConsole() ? 'server' : 'web');
        $line->route ??= $a['route'] ?? null;
        $line->method ??= $a['method'] ?? null;
        $line->url = Secrets::url($line->url);
        if (!$line->who && $line->user_id && ($person = $this->person()) && (int) $person['id'] === (int) $line->user_id) {
            $line->who = $person['name'];
        }
        if ($line->action_id === null && ($a['id'] ?? null)) {
            $line->action_id = $a['id'];
            $line->lead = false;
            $this->action['written']++;
        } elseif ($line->action_id === null) {
            $line->lead = true;
        }
        foreach (['old_values', 'new_values'] as $side) {
            $line->$side = Secrets::hide(Values::decode($line->$side)) ?: null;
        }
    }

    /** The same line, once it has its number. */
    public function placed(AuditLog $line): void
    {
        if ($this->action && !$this->action['id'] && $line->lead) {
            $this->standsFor((int) $line->id);
        }
    }

    /** A script or a command typed on the server itself. */
    private function beginServer(): void
    {
        if (!app()->runningInConsole()) {
            $this->push($this->fromRequest(request()));

            return;
        }
        $script = basename((string) ($_SERVER['argv'][0] ?? ''));
        $this->beginTask($script === 'artisan' ? (string) ($_SERVER['argv'][1] ?? 'artisan') : ($script && $script !== '-' ? $script : 'php'), $script === 'artisan' ? 'task' : 'server');

        // A script has no end that Laravel hears of.
        if ($script !== 'artisan') {
            register_shutdown_function(function () {
                while ($this->busy()) {
                    $this->afterwards($this->end());
                }
            });
        }
    }

    private function write(array $line): ?int
    {
        $line += ['created_at' => now(), 'updated_at' => now()];
        if (!$this->ready()) {
            // the table is about to be updated by the deploy that is running
            if ($line['event'] === 'action') {
                return null;
            }
            $line = array_intersect_key($line, array_flip(['user_id', 'user_type', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values', 'ip_address', 'user_agent', 'url', 'description', 'created_at', 'updated_at']));
        }

        try {
            return DB::table('audit_logs')->insertGetId($line);
        } catch (\Throwable $e) {
            if ($this->mustStop($e)) {
                throw $e;
            }
            $this->failed($e, $line);

            return null;
        }
    }

    private function safely(callable $record): void
    {
        try {
            $record();
        } catch (\Throwable $e) {
            if ($this->mustStop($e)) {
                throw $e;
            }
            $this->failed($e, []);
        }
    }

    /**
     * After a deadlock MySQL has already undone the whole transaction. Going on
     * as if nothing happened would save the second half of a payment without
     * the first, so this one error is passed on.
     */
    private function mustStop(\Throwable $e): bool
    {
        return DB::transactionLevel() > 0 && $this->causedByConcurrencyError($e);
    }

    private function failed(\Throwable $e, array $line): void
    {
        try {
            Log::error('Audit trail: a line could not be written', ['error' => Str::limit($e->getMessage(), 400)]);
            file_put_contents(self::missedFile(), json_encode(['at' => now()->toDateTimeString(), 'line' => $line], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // nothing more can be done, and the work itself must go on
        }
    }

    public static function missedFile(): string
    {
        return storage_path('logs/audit-missed.log');
    }

    private function json(?array $values): ?string
    {
        return $values === null ? null : json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Values as they can be kept: no objects, no endless texts, none of the noise. */
    private function plain(array $values): array
    {
        $out = [];
        foreach ($values as $field => $value) {
            if (Catalogue::isNoise((string) $field)) {
                continue;
            }
            $out[$field] = Values::plain($value);
        }

        return $out;
    }

    private function on(): bool
    {
        return $this->on ??= (bool) config('audit.enabled', true);
    }

    /** The columns are there: false only between a deploy's new code and its migration. */
    private function ready(): bool
    {
        if ($this->ready) {
            return true;
        }
        try {
            $this->ready = Cache::get('audit.columns') ?: (Schema::hasColumn('audit_logs', 'action_id') && (Cache::forever('audit.columns', true) || true));
        } catch (\Throwable $e) {
            $this->ready = true;
        }

        return $this->ready;
    }
}
