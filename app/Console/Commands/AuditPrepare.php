<?php

namespace App\Console\Commands;

use App\Services\Audit\Preparer;
use Illuminate\Console\Command;

class AuditPrepare extends Command
{
    protected $signature = 'audit:prepare';
    protected $description = 'Audit trail: give older lines their names, areas and warnings, so that they can be searched (what they recorded is not changed)';

    public function handle(Preparer $preparer): int
    {
        $done = $preparer->backlog(fn ($n) => $n % 10000 === 0 ? $this->line("{$n}…") : null);
        $this->info("{$done} lines done.");

        return self::SUCCESS;
    }
}
