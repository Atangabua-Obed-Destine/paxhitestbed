<?php

namespace App\Console\Commands;

use App\Services\AcademicYearFeeCatchUp;
use App\Services\Accounting\LedgerHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Raise the current academic year's missing fees and move payments recorded
 * for it but filed under the previous year. Preview unless --apply: the real
 * work runs in a transaction that is rolled back, and the report shows every
 * student and what the fees report and the ledger look like before and after.
 */
class FeeYearCatchUp extends Command
{
    protected $signature = 'fees:year-catch-up
        {--apply : Make the changes. Without it, nothing is kept.}
        {--user= : Staff id recorded as having made the changes (default: the first Super Admin)}';

    protected $description = "Raise this academic year's missing fees and move payments filed under last year (preview unless --apply)";

    public function handle(AcademicYearFeeCatchUp $catchUp): int
    {
        config(['mail.default' => 'array']);
        $session = $catchUp->currentSession();
        if (!$session) {
            $this->error('No current academic year is set.');

            return self::FAILURE;
        }
        $by = (int) ($this->option('user') ?: DB::table('users as u')
            ->join('model_has_roles as mr', fn ($j) => $j->on('mr.model_id', '=', 'u.id')->where('mr.model_type', 'App\\User'))
            ->join('roles as r', 'r.id', '=', 'mr.role_id')->where('r.name', 'Super Admin')->where('u.status', '1')->value('u.id'));

        $this->line(($this->option('apply') ? '<fg=red>APPLYING</>' : '<fg=yellow>PREVIEW: nothing will be kept</>') . " for {$session->title}");
        $before = $this->snapshot();

        DB::beginTransaction();
        try {
            $this->newLine();
            $this->line('1. Fees raised (the year\'s instalments that were never raised):');
            $raised = 0; $raisedAmount = 0.0;
            foreach ($catchUp->toRaise() as $row) {
                $e = $row['enrollment'];
                $result = app(\App\Services\AnnualFeeAssignment::class)->assign($e, $by);
                foreach ($result['created'] as $fee) {
                    $raised++; $raisedAmount += (float) $fee->fee_amount;
                    $this->line(sprintf('   %-12s %-34s %-24s %-19s %10s%s',
                        $e->matricule, mb_substr(trim($e->student->first_name . ' ' . $e->student->last_name), 0, 34), mb_substr($e->semester->title, 0, 24),
                        optional($fee->category)->title, number_format((float) $fee->fee_amount),
                        (float) $fee->paid_amount > 0 ? '  (credit applied: ' . number_format((float) $fee->paid_amount) . ')' : ''));
                }
            }
            $this->line("   => $raised fees, " . number_format($raisedAmount));

            $this->newLine();
            $this->line('2. Payments filed under an earlier year:');
            foreach ($catchUp->misfiled() as $row) {
                $f = $row['fee'];
                $who = $f->studentEnroll->matricule . ' ' . trim($f->studentEnroll->student->first_name . ' ' . $f->studentEnroll->student->last_name);
                if ($row['move']) {
                    $to = $catchUp->move($f, $by);
                    $this->line(sprintf('   MOVE  #%d %s %s %s paid %s -> #%d (now owes %s) | %s', $f->id, $who, optional($f->category)->title, substr((string) $f->pay_date, 0, 10),
                        number_format((float) $f->paid_amount), $to->id, number_format(max(0, $to->fee_amount - $to->discount_amount + $to->fine_amount - $to->paid_amount)), $row['reason']));
                } else {
                    $this->line(sprintf('   LEAVE #%d %s %s paid %s | %s', $f->id, $who, optional($f->category)->title, number_format((float) $f->paid_amount), $row['reason']));
                }
            }

            $after = $this->snapshot();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Stopped, nothing kept: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('                                   before          after         change');
        foreach (['outstanding (all fees)' => 'owed', 'paid with no receipt' => 'unevidenced'] as $label => $k) {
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
        foreach (array_diff($after['problems'], $before['problems']) as $p) {
            $this->line('    NEW: ' . $p);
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

    protected function snapshot(): array
    {
        $health = app(LedgerHealth::class);
        $health->forget();
        $checks = $health->checks();

        return [
            'owed' => (float) DB::table('fees')->where('status', '<>', '3')->whereNull('applicant_id')
                ->selectRaw('COALESCE(SUM(GREATEST(fee_amount - discount_amount + fine_amount - paid_amount, 0)), 0) v')->value('v'),
            'unevidenced' => (float) app(\App\Services\FeeCreditReconciliation::class)->unevidencedPayments()->sum('unevidenced'),
            'accounts' => DB::table('journal_entry_lines as l')
                ->join('chart_of_accounts as c', 'c.id', '=', 'l.account_id')
                ->groupBy('c.account_code', 'c.account_name')
                ->selectRaw("CONCAT(c.account_code, ' ', LEFT(c.account_name, 20)) k, SUM(l.debit - l.credit) b")
                ->pluck('b', 'k')->map(fn ($v) => (float) $v)->all(),
            'concerns' => $health->concerns($checks),
            'problems' => collect($checks)->where('state', '!=', LedgerHealth::OK)->map(fn ($c) => $c['label'] . ': ' . $c['detail'])->values()->all(),
        ];
    }
}
