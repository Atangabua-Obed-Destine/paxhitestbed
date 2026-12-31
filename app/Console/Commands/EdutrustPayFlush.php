<?php

namespace App\Console\Commands;

use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\LastRuns;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\SettingsResolver;
use Illuminate\Console\Command;

/**
 * Delivers whatever is waiting in the outbox.
 *
 * Runs often, does nothing when there is nothing to send, and is safe to run
 * while the network is down. This is the command that turns "a hotspot for
 * thirty seconds a day" into reliable monthly reporting.
 *
 * It also prepares again, later the same day, what the night could not, and
 * makes the daily check-in where the computer is off when that is due.
 */
class EdutrustPayFlush extends Command
{
    protected $signature = 'edutrustpay:flush
        {--limit= : Deliver at most this many items}
        {--retry-failed : Put permanently-failed items back in the queue after the cause has been fixed}
        {--only-deliver : Do not prepare again what could not be prepared last night}';

    protected $description = 'Deliver queued EdutrustPay reports and heartbeats.';

    public function handle(OutboxService $outbox): int
    {
        if (! app(SettingsResolver::class)->isReporting()) {
            $this->comment('EdutrustPay reporting is switched off or unconfigured; nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('retry-failed')) {
            $this->info('Requeued '.$outbox->retryProblems().' failed item(s).');
        }

        if (! $this->option('only-deliver')) {
            $this->prepareAgain();
        }

        $result = $outbox->flush($this->option('limit') ? (int) $this->option('limit') : null);

        // After what was late, so that it tells how that went and what still waits.
        if (! $this->option('only-deliver') && ! $this->option('limit') && LastRuns::checkInDue()) {
            $this->call('edutrustpay:heartbeat', ['--send' => true]);
        }

        if ($result['attempted'] === 0) {
            $this->line('Nothing due.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d attempted: %d delivered, %d deferred, %d failed.',
            $result['attempted'], $result['delivered'], $result['deferred'], $result['failed']
        ));

        $problems = $outbox->problems();
        $stuck = $problems->count();

        if ($stuck > 0) {
            // A permanently-failed report is a month the body will never see,
            // and it looks from their end exactly like this institution going
            // quiet. It must not sit here unnoticed.
            $this->warn("$stuck item(s) have failed permanently and need attention:");

            foreach ($problems->take(5) as $item) {
                $this->line(sprintf(
                    '  %s seq %d — HTTP %s — %s',
                    $item->period ?? $item->kind,
                    $item->sequence,
                    $item->last_status_code ?? 'no response',
                    mb_substr((string) $item->last_response, 0, 140)
                ));
            }
        }

        return self::SUCCESS;
    }

    /**
     * What could not be prepared last night, and a night that was missed: this
     * runs every hour, so it is the one to try again the same day.
     */
    private function prepareAgain(): void
    {
        foreach (LastRuns::due() as $job => $run) {
            $this->line('Trying again: '.LastRuns::name($job).' '.implode(', ', $run['months']));
            $this->call(LastRuns::JOBS[$job], $run['months'] === [] ? $run['arguments'] : ['period' => $run['months']]);
        }
    }
}
