<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Turns a rendered transcript page into a PDF with headless Chrome on the
 * server -- the same engine the registrar prints with, so the PDF is the
 * printout: same page size, same letterhead, same shrink-to-one-page.
 *
 * Only where Chrome is installed (CHROME_PATH in .env, or a usual location).
 * Elsewhere available() is false and the Download PDF button is not offered;
 * printing to PDF from the browser still works there.
 */
class TranscriptPdf
{
    public function chromePath(): ?string
    {
        $candidates = array_filter([
            env('CHROME_PATH'),
            '/usr/bin/google-chrome-stable',
            '/usr/bin/google-chrome',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            'C:/Program Files/Google/Chrome/Application/chrome.exe',
            'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
        ]);
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public function available(): bool
    {
        return $this->chromePath() !== null;
    }

    /** The PDF's bytes. Throws if Chrome fails or produces nothing. */
    public function render(string $html): string
    {
        $dir = storage_path('app/transcript-pdf/' . Str::random(24));
        File::ensureDirectoryExists($dir);
        $page = $dir . '/transcripts.html';
        $pdf = $dir . '/transcripts.pdf';

        try {
            File::put($page, $this->localAssets($html));

            $process = new Process([
                $this->chromePath(),
                '--headless=new',
                '--disable-gpu',
                '--no-sandbox',
                '--no-first-run',
                '--disable-extensions',
                '--hide-scrollbars',
                '--allow-file-access-from-files',
                '--no-pdf-header-footer',
                '--run-all-compositor-stages-before-draw',
                // Virtual time: Chrome waits for the fonts, the letterhead and
                // the shrink-to-one-page script before it prints.
                '--virtual-time-budget=20000',
                '--user-data-dir=' . $dir . '/profile',
                '--print-to-pdf=' . $pdf,
                $this->fileUrl($page),
            ], $dir, ['HOME' => $dir], null, 240);
            $process->run();

            if (!is_file($pdf) || filesize($pdf) === 0) {
                throw new \RuntimeException('Chrome produced no PDF: ' . Str::limit(trim($process->getErrorOutput()), 500));
            }

            return File::get($pdf);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Points the page's images and stylesheets at the files on disk, so Chrome
     * reads them directly instead of fetching them back from this same site.
     * Only links to files that exist are changed: the verification address
     * printed on each transcript is a link too, and must stay a web address.
     */
    protected function localAssets(string $html): string
    {
        $base = rtrim(url('/'), '/') . '/';

        return preg_replace_callback('#\b(src|href)=(["\'])([^"\']+)\2#i', function ($m) use ($base) {
            $url = html_entity_decode($m[3]);
            if (!Str::startsWith($url, $base)) {
                return $m[0];
            }
            $path = rawurldecode(strtok(substr($url, strlen($base)), '?#'));
            $file = public_path($path);
            if ($path === '' || Str::contains($path, '..') || !is_file($file)) {
                return $m[0];
            }

            return $m[1] . '=' . $m[2] . e($this->fileUrl($file)) . $m[2];
        }, $html);
    }

    protected function fileUrl(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = array_map('rawurlencode', explode('/', ltrim($path, '/')));
        $encoded = implode('/', $parts);
        // C:/... keeps its drive colon unencoded.
        $encoded = preg_replace('#^([A-Za-z])%3A#', '$1:', $encoded);

        return 'file:///' . $encoded;
    }
}
