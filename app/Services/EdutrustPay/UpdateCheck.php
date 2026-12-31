<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Illuminate\Support\Facades\File;

/**
 * What was forgotten after an update of this system, and what to run for it.
 *
 * The contract runs from vendor, as a copy of packages/reporting-contract, and
 * Composer renews that copy only when it is asked to. The outbox needs its
 * migrations. With the old ones, reports still go, by the older rules, so that a
 * school does not fall silent. But nobody would know, so the jobs, the settings
 * page and the doctor all say it.
 */
class UpdateCheck
{
    /**
     * @param  ?string  $installed  where the copy is; the one in vendor by default
     * @param  ?bool  $outboxIsCurrent  asked of the database by default
     */
    public function __construct(private ?string $installed = null, private ?bool $outboxIsCurrent = null)
    {
        $this->installed ??= base_path('vendor/edutrustpay/reporting-contract');
    }

    /** @return list<string> one sentence for each thing left to do; empty when the update was finished */
    public function forgotten(): array
    {
        return array_values(array_filter([$this->contract(), $this->outbox()]));
    }

    public function contract(): ?string
    {
        return array_diff_assoc($this->files(base_path('packages/reporting-contract')), $this->files($this->installed)) === [] ? null
            : 'The copy of the reporting contract in vendor is an older one. Run: composer reinstall edutrustpay/reporting-contract';
    }

    /** Without its newest column, an old month sent with a wrong amount owed is not put right. */
    public function outbox(): ?string
    {
        return ($this->outboxIsCurrent ?? EdutrustPayOutbox::keepsEdition()) ? null
            : 'The outbox table is not up to date, so months already sent are not all put right. Run: php artisan migrate';
    }

    /** @return array<string, string> file => what it holds, whatever its line endings */
    private function files(string $package): array
    {
        $files = [];

        foreach (array_filter([$package.'/src', $package.'/schema'], 'is_dir') as $folder) {
            foreach (File::allFiles($folder) as $file) {
                $files[basename($folder).'/'.$file->getRelativePathname()] = md5(str_replace("\r\n", "\n", $file->getContents()));
            }
        }

        return $files;
    }
}
