<?php

namespace App\Console\Commands;

use App\Services\Accounting\LedgerHealth;
use App\Services\FeeCreditReconciliation;
use App\Services\FeeDuplicateRepair;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repair the fees duplicated by the old Quick Received.
 *
 * Without --apply it is a preview: the real repair runs inside a transaction
 * that is rolled back, and the report shows every student, every fee, and
 * what the books and the fees report look like before and after.
 */
class FeeQuickDuplicates extends Command
{
    protected $signature = 'fees:quick-duplicates
        {--apply : Make the changes. Without it, nothing is kept.}
        {--user= : Staff id recorded as having made the repair (default: the first Super Admin)}';

    protected $description = 'Find and repair fees duplicated by the old Quick Received (preview unless --apply)';

    public function handle(FeeDuplicateRepair $repair): int
    {
        config(['mail.default' => 'array']);
        $by = (int) ($this->option('user') ?: DB::table('users as u')
            ->join('model_has_roles as mr', fn ($j) => $j->on('mr.model_id', '=', 'u.id')->where('mr.model_type', 'App\\User'))
            ->join('roles as r', 'r.id', '=', 'mr.role_id')->where('r.name', 'Super Admin')->where('u.status', '1')->value('u.id'));

        $rows = $repair->find();
        $do = array_values(array_filter($rows, fn ($r) => $r['action'] !== FeeDuplicateRepair::CHECK));
        $feeIds = collect($rows)->flatMap(fn ($r) => $r['fees']->pluck('id'))->all();

        $this->line($this->option('apply') ? '<fg=red>APPLYING</>' : '<fg=yellow>PREVIEW: nothing will be kept</>');
        $this->line(sprintf('Duplicated fee types found: %d (move %d, double entry %d, to check by hand %d)',
            count($rows),
            count(array_filter($rows, fn ($r) => $r['action'] === FeeDuplicateRepair::MOVE)),
            count(array_filter($rows, fn ($r) => $r['action'] === FeeDuplicateRepair::DOUBLE)),
            count(array_filter($rows, fn ($r) => $r['action'] === FeeDuplicateRepair::CHECK))));

        $before = $this->snapshot($feeIds);

        DB::beginTransaction();
        try {
            foreach ($do as $row) {
                $repair->repair($row, $by);
            }
            $after = $this->snapshot($feeIds);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Stopped, nothing kept: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Student | matricule | fee type | action | original: owed before -> after | copy');
        foreach ($rows as $row) {
            $o = $row['original']; $c = $row['copy'];
            $oNow = $o ? DB::table('fees')->where('id', $o->id)->first() : null;
            $owed = fn ($f) => $f ? number_format(max(0, ((float) $f->fee_amount - (float) $f->discount_amount + (float) $f->fine_amount) - (float) $f->paid_amount)) : '-';
            $this->line(sprintf('%s | %s | %s | %s | %s | %s',
                $row['student'], $row['matricule'], $row['type'],
                strtoupper($row['action']) . ($row['action'] === FeeDuplicateRepair::CHECK ? ' (' . $row['reason'] . ')' : ''),
                $o ? "#{$o->id} " . $owed($o) . ' -> ' . $owed($oNow) : '-',
                $c ? "#{$c->id} paid " . number_format((float) $c->paid_amount) . ($row['action'] !== FeeDuplicateRepair::CHECK ? ' -> cancelled' : '') : '-'));
        }

        $this->newLine();
        $this->line('                                   before          after         change');
        foreach ([
            'outstanding (these students)' => 'owed',
            'outstanding (all fees)' => 'owed_all',
            'paid with no receipt' => 'unevidenced',
        ] as $label => $k) {
            $this->line(sprintf('  %-30s %14s %14s %14s', $label, number_format($before[$k]), number_format($after[$k]), number_format($after[$k] - $before[$k])));
        }
        $this->line('  ledger accounts that changed:');
        foreach ($after['accounts'] as $code => $bal) {
            $was = $before['accounts'][$code] ?? 0.0;
            if (abs($bal - $was) > 0.005) {
                $this->line(sprintf('    %-28s %14s %14s %14s', $code, number_format($was), number_format($bal), number_format($bal - $was)));
            }
        }
        $this->line(sprintf('  ledger checks not OK: before %d, after %d', $before['concerns'], $after['concerns']));
        foreach ($after['problems'] as $p) {
            $this->line('    after: ' . $p);
        }

        if ($this->option('apply')) {
            DB::commit();
            $this->info('Applied.');
        } else {
            DB::rollBack();
            $this->warn('Preview only: rolled back. Run with --apply to make these changes.');
        }

        return self::SUCCESS;
    }

    protected function snapshot(array $feeIds): array
    {
        $owed = fn ($q) => (float) $q->selectRaw('COALESCE(SUM(GREATEST(fee_amount - discount_amount + fine_amount - paid_amount, 0)), 0) v')->value('v');
        $health = app(LedgerHealth::class);
        $health->forget();
        $checks = $health->checks();

        return [
            'owed' => $feeIds ? $owed(DB::table('fees')->whereIn('id', $feeIds)->where('status', '<>', '3')) : 0.0,
            'owed_all' => $owed(DB::table('fees')->where('status', '<>', '3')->whereNull('applicant_id')),
            'unevidenced' => (float) app(FeeCreditReconciliation::class)->unevidencedPayments()->sum('unevidenced'),
            'accounts' => DB::table('journal_entry_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->join('chart_of_accounts as c', 'c.id', '=', 'l.account_id')
                ->groupBy('c.account_code', 'c.account_name')
                ->selectRaw("CONCAT(c.account_code, ' ', LEFT(c.account_name, 20)) k, SUM(l.debit - l.credit) b")
                ->pluck('b', 'k')->map(fn ($v) => (float) $v)->all(),
            'concerns' => $health->concerns($checks),
            'problems' => collect($checks)->where('state', '!=', LedgerHealth::OK)->map(fn ($c) => $c['label'] . ': ' . $c['detail'])->values()->all(),
        ];
    }
}
