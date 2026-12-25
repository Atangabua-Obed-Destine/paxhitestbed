<?php

namespace App\Console\Commands;

use App\Services\Audit\Preparer;
use App\Services\Audit\Seal;
use Illuminate\Console\Command;

class AuditNightly extends Command
{
    protected $signature = 'audit:nightly {--all : Check every sealed day, not only the last five weeks}';
    protected $description = 'Audit trail: sum up what was left, seal yesterday, and check that no sealed line was touched';

    public function handle(Preparer $preparer, Seal $seal): int
    {
        $this->line('Lines summed up: ' . $preparer->backlog());
        $this->line('Days sealed: ' . $seal->sealUpToYesterday());
        $wrong = $seal->check($this->option('all') || now()->isSunday() ? null : 35);
        $wrong ? $this->error("Days that no longer agree with their seal: {$wrong}") : $this->info('Every sealed day is as it was.');
        if ($wrong) {
            \Log::critical('Audit trail: sealed days no longer agree with their seal', ['days' => $wrong]);
        }

        return self::SUCCESS;
    }
}
