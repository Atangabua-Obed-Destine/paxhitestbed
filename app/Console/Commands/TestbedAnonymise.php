<?php

namespace App\Console\Commands;

use App\Testbed\Anonymiser;
use App\Testbed\SampleFiles;
use Illuminate\Console\Command;

/**
 * Replaces every person in the training copy's database (App\Testbed\Anonymiser).
 *
 * Exits with an error, so the script that calls it keeps the site closed, when
 * anything real is still found afterwards. Run by scripts/testbed/rebuild.sh.
 */
class TestbedAnonymise extends Command
{
    protected $signature = 'testbed:anonymise';

    protected $description = 'Training copy only: replace every person in the copied data with a made-up one';

    public function handle(): int
    {
        if ($why = Anonymiser::refusal()) {
            $this->error($why . ' Nothing was changed.');

            return self::FAILURE;
        }
        $password = (string) getenv('TESTBED_PASSWORD');
        $admin = (string) getenv('TESTBED_ADMIN_PASSWORD');
        if (strlen($password) < 8 || strlen($admin) < 12) {
            $this->error('Set TESTBED_PASSWORD (8 characters or more) and TESTBED_ADMIN_PASSWORD (12 or more). Nothing was changed.');

            return self::FAILURE;
        }

        $done = (new Anonymiser($password, $admin, fn ($step) => $this->line("  $step")))->run();
        $this->info("{$done['people']} real people replaced, {$done['matricules']} matricules renumbered.");
        $this->line('Sample files written: ' . SampleFiles::write());
        $this->table(['Role', 'Sign in as'], array_map(fn ($l) => [$l['role'], $l['email']], $done['logins']));

        if ($done['leaks']) {
            $this->error('Real people may still be named here (rows):');
            foreach ($done['leaks'] as $where => $rows) {
                $this->line("  $where: $rows");
            }

            return self::FAILURE;
        }
        $this->info('Looked again at every text column: no real name, email, phone or matricule left.');

        return self::SUCCESS;
    }
}
