<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes recorded lines findable: what each record is called, whom it is about,
 * which part of the school it belongs to and whether it is worth a look. Runs
 * just after a page has been sent, and over the older lines once
 * (audit:prepare). What was recorded, the values before and after, is only
 * read here.
 */
class Preparer
{
    private const KIND_OF = [
        'created' => 'created', 'updated' => 'updated', 'deleted' => 'deleted', 'logged_in' => 'signed_in', 'logged_out' => 'signed_in', 'login_blocked' => 'failed_login',
        'failed_login' => 'failed_login', 'impersonated' => 'signed_as', 'impersonation_ended' => 'signed_in', 'password_changed' => 'updated', 'downloaded' => 'downloaded', 'refused' => 'refused',
    ];

    /** Figures that should not move once they are entered. */
    private const FIXED_MONEY = [
        'fees' => ['fee_amount'], 'transactions' => ['amount'], 'payment_receipts' => ['amount'], 'installment_payment_receipts' => ['amount'], 'payment_plan_payments' => ['amount'],
        'expenses' => ['amount', 'date'], 'incomes' => ['amount', 'date'], 'journal_entry_lines' => ['debit', 'credit', 'account_id'], 'journal_entries' => ['entry_date'],
        'student_credits' => ['original_amount'], 'staff_loans' => ['amount'], 'hourly_rates' => ['rate'], 'supplier_bills' => ['total'], 'supplier_payments' => ['amount'], 'users' => ['basic_salary'],
    ];

    private const DATED = [
        'expenses' => 'date', 'incomes' => 'date', 'journal_entries' => 'entry_date', 'payment_receipts' => 'payment_date', 'payment_plan_payments' => 'payment_date',
        'supplier_bills' => 'bill_date', 'supplier_payments' => 'payment_date', 'staff_loans' => 'given_on', 'tax_remittances' => 'payment_date',
    ];

    private const MARKS = ['exam_marks', 'attendances', 'assignments', 'activities', 'total_marks'];

    private Names $names;

    public function __construct()
    {
        $this->names = new Names();
    }

    /** One finished action with everything under it. */
    public function action(int $id): void
    {
        $lead = DB::table('audit_logs')->find($id);
        if (!$lead) {
            return;
        }
        $rows = DB::table('audit_logs')->where('action_id', $id)->orderBy('id')->limit(20000)->get()->prepend($lead);
        $this->group($rows->all());
    }

    /**
     * The older lines, and whatever an interrupted page left behind.
     *
     * @return int how many lines were done
     */
    public function backlog(?callable $tick = null, int $chunk = 1000): int
    {
        $done = 0;
        $after = 0;
        $open = [];

        while (true) {
            $rows = DB::table('audit_logs')->where('prepared', false)->where('id', '>', $after)->orderBy('id')->limit($chunk)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $after = $rows->last()->id;
            $this->names = new Names(); // records looked up so far would fill the memory
            $actions = [];

            DB::transaction(function () use ($rows, &$open, &$actions) {
                $this->preload($rows->all());
                foreach ($rows as $row) {
                    if ($row->source !== null) {
                        if ($row->created_at < now()->subMinutes(5)->toDateTimeString()) {
                            $actions[$row->action_id ?: $row->id] = true;
                        }
                        continue;
                    }
                    if ($open && !$this->together(end($open), $row)) {
                        $this->group($open, true);
                        $open = [];
                    }
                    $open[] = $row;
                }
            });
            foreach (array_keys($actions) as $id) {
                $this->action($id);
            }

            $done += $rows->count();
            $tick && $tick($done);
        }
        if ($open) {
            $this->group($open, true);
        }

        return $done;
    }

    /** Older lines carry no action: the same person on the same page within a few seconds is one. */
    private function together(object $a, object $b): bool
    {
        $alone = ['logged_in', 'logged_out', 'failed_login', 'impersonated', 'impersonation_ended', 'password_changed'];

        return !in_array($a->event, $alone, true) && !in_array($b->event, $alone, true)
            && $a->user_id === $b->user_id && $a->user_type === $b->user_type && $a->url === $b->url && $a->ip_address === $b->ip_address
            && strtotime((string) $b->created_at) - strtotime((string) $a->created_at) <= 4;
    }

    /** @param array<int, object> $rows the action's own line first */
    private function group(array $rows, bool $old = false): void
    {
        $lead = $rows[0];
        $this->preload($rows);

        $route = $lead->route ?: ($old ? ActionNames::routeOf($lead->url, $lead->event) : null);
        $facts = [];
        foreach ($rows as $row) {
            $facts[$row->id] = $row->event === 'action' ? null : $this->facts($row);
        }

        $told = array_filter($facts, fn ($f) => $f && !$f['routine']);
        $summary = $this->sumUp($lead, $route, $told, $facts);

        foreach ($rows as $row) {
            $set = $row->id === $lead->id ? $summary : $facts[$row->id];
            $set = [
                'prepared' => true, 'routine' => $set['routine'], 'about_type' => $set['about'][0] ?? null, 'about_id' => $set['about'][1] ?? null,
                'subject' => $set['subject'] !== null ? Str::limit($set['subject'], 187) : null,
                'areas' => $this->packed($set['areas']), 'kinds' => $this->packed($set['kinds']), 'flags' => $this->packed($set['flags']),
            ];
            if ($row->id === $lead->id) {
                $set += ['changes' => $summary['changes'], 'lead' => true];
                $set += $old ? ['route' => $route] : [];
            } elseif ($old) {
                $set += ['lead' => false, 'action_id' => $lead->id];
            }
            if (!$row->table_name && ($table = Catalogue::tableOf($row->auditable_type))) {
                $set['table_name'] = Str::limit($table, 60, '');
            }
            if (!$row->who && ($who = $this->who($row))) {
                $set['who'] = Str::limit($who, 145);
            }
            if ($old && $row->source === null) {
                $set['source'] = $row->user_agent === 'Symfony' ? 'task' : (str_contains((string) $row->url, '/webhook') ? 'provider' : 'web');
            }
            DB::table('audit_logs')->where('id', $row->id)->update($set);
        }
    }

    private function packed(array $values): ?string
    {
        return $values ? ',' . implode(',', array_unique($values)) . ',' : null;
    }

    private function preload(array $rows): void
    {
        $ids = $values = [];
        foreach ($rows as $row) {
            $table = $row->table_name ?: Catalogue::tableOf($row->auditable_type);
            if (!$table || $row->event === 'action') {
                continue;
            }
            if ($row->auditable_id) {
                $ids[$table][] = $row->auditable_id;
            }
            if ($row->event !== 'updated') {
                $values[$table][] = Values::decode($row->event === 'deleted' ? $row->old_values : $row->new_values);
            }
            if ($row->user_id) {
                $ids[Catalogue::tableOf($row->user_type) ?: 'users'][] = $row->user_id;
            }
        }
        foreach ($ids as $table => $some) {
            $this->names->load($table, $some);
        }
        foreach ($values as $table => $some) {
            $this->names->loadParents($table, $some);
        }
    }

    /** @return array{routine:bool, areas:array, kinds:array, flags:array, about:?array, subject:?string, weight:int, table:?string, count:int} */
    private function facts(object $row): array
    {
        $table = $row->table_name ?: Catalogue::tableOf($row->auditable_type);
        $kind = self::KIND_OF[$row->event] ?? 'updated';
        $old = Values::decode($row->old_values);
        $new = Values::decode($row->new_values);
        $signing = in_array($kind, ['signed_in', 'failed_login', 'signed_as'], true);

        // a new password looks like the old one here, because neither is kept
        $told = array_filter(array_keys($new), fn ($f) => !Catalogue::isNoise((string) $f) && ($new[$f] === Secrets::HIDDEN || !Values::same($old[$f] ?? null, $new[$f])));
        $routine = Catalogue::isRoutine($table) || ($row->event === 'updated' && !$told);

        $values = $kind === 'deleted' ? $old : ($kind === 'created' ? $new : array_merge($old, $new));
        $record = $table && $row->auditable_id ? $this->names->row($table, $row->auditable_id) : null;
        // the values on the line are what it was called then; the record says what it belongs to
        $values = $kind === 'updated' || $signing ? array_merge($values, $record ?? []) : array_merge($record ?? [], $values);
        if ($row->auditable_id) {
            $values['id'] = $row->auditable_id;
        }

        $about = $table && !($signing && !$row->auditable_id) ? $this->names->person($table, $values) : null;
        $area = $signing || $row->event === 'password_changed' ? 'access' : Catalogue::area($table);

        return [
            'routine' => $routine, 'areas' => [$area], 'kinds' => [$kind], 'about' => $about, 'table' => $table, 'count' => max(1, (int) $row->changes),
            'subject' => $row->event === 'failed_login' ? ($new['email'] ?? $new['login'] ?? null) : ($table ? $this->names->call($table, $values) : null),
            'flags' => $routine ? [] : $this->flags($row, (string) $table, $kind, $old, $new, $values),
            'weight' => array_search($area, array_keys(Catalogue::AREAS), true) + (Catalogue::isLink($table) ? 50 : 0),
        ];
    }

    private function flags(object $row, string $table, string $kind, array $old, array $new, array $now): array
    {
        $flags = [];
        $moved = fn (string $f) => array_key_exists($f, $new) && ($old[$f] ?? null) !== null && !Values::same($old[$f], $new[$f]);
        $change = in_array($kind, ['created', 'updated', 'deleted'], true);
        $task = $row->source === 'task' || ($row->source === null && $row->user_agent === 'Symfony');

        if ($kind === 'deleted' && !Catalogue::isLink($table) && !str_starts_with((string) $row->description, 'Admission fee placeholder')) {
            $flags[] = 'deleted';
        }

        if ($row->event === 'updated') {
            foreach (self::FIXED_MONEY[$table] ?? [] as $field) {
                if ($moved($field) && !Values::same($old[$field], 0)) {
                    $flags[] = 'money_changed';
                }
            }
            $down = fn (string $f) => $moved($f) && is_numeric($old[$f]) && (float) $new[$f] < (float) $old[$f];
            $turned = fn (string $f, $from) => $moved($f) && (string) $old[$f] === (string) $from;
            if (($table === 'fees' && ($moved('discount_amount') || $down('paid_amount') || $turned('status', 1)))
                || ($table === 'payrolls' && ($turned('status', 1) || (!array_key_exists('status', $new) && (string) ($now['status'] ?? '') === '1' && ($moved('net_salary') || $moved('gross_salary')))))
                || ($table === 'journal_entries' && ($turned('is_posted', 1) || ($moved('is_reversed') && $new['is_reversed'] && empty($now['is_system_generated']))))
                || ($table === 'payment_receipts' && $turned('verification_status', 'approved'))
                || ($table === 'payment_plan_payments' && ($new['status'] ?? '') === 'reversed')) {
                $flags[] = 'money_changed';
            }

            if ($table === 'exams' && $moved('achieve_marks') && !Values::same($old['achieve_marks'], 0)) {
                $flags[] = 'mark_changed';
            }
            if ($table === 'subject_markings' && $row->source !== null && ($now['workflow_state'] ?? '') === 'published' && !array_key_exists('workflow_state', $new)
                && array_filter(self::MARKS, $moved)) {
                $flags[] = 'mark_after_publish';
            }
        }

        if ($kind === 'created' && !$task && ($field = self::DATED[$table] ?? null) && !empty($new[$field]) && empty($new['is_system_generated'])
            && strtotime((string) $new[$field]) && strtotime((string) $row->created_at) - strtotime((string) $new[$field]) > 31 * 86400) {
            $flags[] = 'backdated';
        }

        if ($change && !$task) {
            if (in_array($table, ['roles', 'role_has_permissions', 'model_has_roles', 'model_has_permissions'], true)
                || ($table === 'users' && $row->event === 'updated' && array_intersect(['is_admin', 'login', 'status', 'blocked_at'], array_keys($new)))) {
                $flags[] = 'rights_changed';
            }
            if (in_array($table, ['users', 'students', 'applicants'], true) && $row->event === 'updated' && array_intersect(['password', 'password_text'], array_keys($old + $new))
                && Catalogue::tableOf($row->user_type) === 'users' && !($table === 'users' && (int) $row->user_id === (int) $row->auditable_id)) {
                $flags[] = 'password_set_by_other';
            }
        }
        if ($change && $row->acting_admin_id) {
            $flags[] = 'as_other';
        }
        if ($change && $row->source === 'server') {
            $flags[] = 'by_hand';
        }

        return $flags;
    }

    private function sumUp(object $lead, ?string $route, array $told, array $facts): array
    {
        $isAction = in_array($lead->event, ['action', 'downloaded', 'refused'], true);
        $kinds = array_merge(...array_values(array_column($told, 'kinds')) ?: [[]]);
        $flags = array_merge(...array_values(array_column($told, 'flags')) ?: [[]]);
        $areas = array_merge(...array_values(array_column($told, 'areas')) ?: [[]]);
        $order = array_flip(array_keys(Catalogue::AREAS));
        usort($areas, fn ($a, $b) => $order[$a] <=> $order[$b]);

        $home = ActionNames::area($route);
        if ($isAction && $home && !$told) {
            $areas = [$home];
        }

        $routine = !$told;
        if ($isAction) {
            $staff = Catalogue::tableOf($lead->user_type) === 'users';
            if ($lead->event === 'downloaded') {
                $kinds[] = 'downloaded';
                $routine = !$staff;
            } elseif ($lead->event === 'refused') {
                $kinds[] = $flags[] = 'refused';
                $routine = false;
            }
            if ($lead->outcome === 'failed') {
                $flags[] = 'failed';
                $routine = false;
            }
            if ($lead->outcome === 'unfinished' && $lead->created_at < now()->subMinutes(10)->toDateTimeString()) {
                $flags[] = 'failed';
                $routine = false;
            }
        } elseif (!$told) {
            $kinds = $facts[$lead->id]['kinds'];
            $areas = $facts[$lead->id]['areas'];
        }

        // What it is mostly about: a record of the screen it was done on, if there is one.
        $main = null;
        foreach ($told as $f) {
            $weight = $f['weight'] - (in_array($home, $f['areas'], true) ? 100 : 0) - ($f['subject'] ? 0 : -200);
            if ($main === null || $weight < $main[0]) {
                $main = [$weight, $f];
            }
        }
        $main = $main[1] ?? ($isAction ? null : $facts[$lead->id]);

        $people = [];
        foreach ($told as $f) {
            if ($f['about']) {
                $people[implode(':', $f['about'])] = $f['about'];
            }
        }
        $subject = $main['subject'] ?? null;
        if (count($people) > 1 && $main && ($main['about'] ?? null)) {
            $subject = __(':n people', ['n' => count($people)]);
        }

        return [
            'routine' => $routine, 'areas' => $areas, 'kinds' => $kinds, 'flags' => $flags, 'subject' => $subject,
            'about' => count($people) === 1 ? reset($people) : (!$people && !$isAction ? ($facts[$lead->id]['about'] ?? null) : null),
            'changes' => array_sum(array_column($told, 'count')),
        ];
    }

    /** The person's name as it is now, for lines written before the name was kept. */
    private function who(object $row): ?string
    {
        if ($row->user_id) {
            $table = Catalogue::tableOf($row->user_type) ?: 'users';
            $r = $this->names->row($table, $row->user_id);

            return $r ? (trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: ($r['email'] ?? null)) : null;
        }
        // Applicants were never written down as such, but only they fill in their own form.
        if (preg_match('#/application(/|$|\?)#', (string) $row->url) && !str_contains((string) $row->url, '/admin/')) {
            $table = $row->table_name ?: Catalogue::tableOf($row->auditable_type);
            $values = array_merge($this->names->row((string) $table, $row->auditable_id) ?? [], Values::decode($row->new_values));
            if ($table === 'application_documents') {
                $values = $this->names->row('applications', $values['application_id'] ?? null) ?? [];
            }
            $name = trim(($values['first_name'] ?? '') . ' ' . ($values['last_name'] ?? ''));

            return $name !== '' ? $name . ' (' . __('applicant') . ')' : __('An applicant');
        }

        return null;
    }
}
