<?php

namespace App\Console\Commands;

use App\Models\Fee;
use App\Models\ResitRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cancel the unpaid fees left on resits the school raised itself.
 *
 * Those requests are marked "waived", but until 2026-12-26 creating one also
 * raised the ordinary resit fee, so the student was told both "waived" and
 * "5,000 owed". A fee holding any money is left alone.
 */
class CancelWaivedResitFeesCommand extends Command
{
    protected $signature = 'resits:cancel-waived-fees
                            {--dry-run : List the fees and change nothing}';

    protected $description = 'Cancel unpaid fees on resit requests that are marked waived';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $requests = ResitRequest::where('payment_status', ResitRequest::PAYMENT_WAIVED)->whereNotNull('fee_id')
            ->with(['fee', 'subject', 'studentEnroll'])->orderBy('id')->get()
            ->filter(fn ($r) => $r->fee && (int) $r->fee->status !== 3);
        $holdsMoney = fn (Fee $f) => (float) $f->paid_amount > 0.005 || $f->payment_plan_id
            || DB::table('credit_applications')->where('fee_id', $f->id)->sum('amount_applied') > 0.005;
        [$kept, $toCancel] = $requests->partition(fn ($r) => $holdsMoney($r->fee));

        if ($toCancel->isEmpty()) {
            $this->info('No unpaid fee on a waived resit. ' . $kept->count() . ' with money on them, left alone.');

            return self::SUCCESS;
        }

        $this->table(['fee', 'student', 'course', 'amount', 'raised'], $toCancel->map(fn ($r) => [
            $r->fee->id, $r->studentEnroll->matricule ?? '?', $r->subject->code ?? '?', number_format((float) $r->fee->fee_amount, 2), $r->fee->assign_date,
        ])->all());
        $this->line($toCancel->count() . ' fee(s), ' . number_format((float) $toCancel->sum(fn ($r) => $r->fee->fee_amount), 2) . '. With money on them, left alone: ' . $kept->count() . '.');

        if ($dryRun) {
            $this->comment('Dry run. Run again without --dry-run to cancel these.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($toCancel) {
            foreach ($toCancel as $r) {
                $fee = $r->fee;
                $fee->status = '3'; // as the Cancel button: bills nothing, owes nothing, the billing is reversed
                $fee->note = trim($fee->note . ' Cancelled on ' . now()->format('Y-m-d') . ': the school raised this resit itself, so it was waived.');
                $fee->save();
            }
        });
        $this->info('Cancelled ' . $toCancel->count() . '.');

        return self::SUCCESS;
    }
}
