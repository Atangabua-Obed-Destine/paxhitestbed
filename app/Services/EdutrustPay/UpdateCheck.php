<?php

namespace App\Services\EdutrustPay;

use Illuminate\Support\Facades\File;

/**
 * What was forgotten after an update of this system, and what to run for it.
 *
 * The contract runs from vendor, as a copy of packages/reporting-contract, and
 * Composer renews that copy only when it is asked to. With an older one, reports
 * still go, by the older rules, so that a school does not fall silent. But
 * nobody would know, so the jobs, the settings page and the doctor all say it.
 */
class UpdateCheck
{
    public function __construct(private ?string $installed = null)
    {
        $this->installed ??= base_path('vendor/edutrustpay/reporting-contract');
    }

    /** @return list<string> one sentence for each thing left to do; empty when the update was finished */
    public function forgotten(): array
    {
        return array_values(array_filter([$this->contract()]));
    }

    public function contract(): ?string
    {
        return array_diff_assoc($this->files(base_path('packages/reporting-contract')), $this->files($this->installed)) === [] ? null
            : 'The copy of the reporting contract in vendor is an older one. Run: composer reinstall edutrustpay/reporting-contract';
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
