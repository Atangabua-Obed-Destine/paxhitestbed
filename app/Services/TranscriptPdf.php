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
        // Printed here rather than by a browser, so it is marked here too.
        if (config('testbed.enabled')) {
            $html = \App\Testbed\MarkPages::mark($html);
        }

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
     * A picture of an HTML snippet, as PNG bytes, trimmed to what was drawn.
     * The Word export uses it for the parts Word cannot lay out itself: the
     * letterhead (free-form HTML set under Academic -> Letterhead) and the
     * diagonal watermark. Transparent, so it sits on the page like ink.
     */
    public function screenshot(string $html, int $width, int $height = 900): string
    {
        $dir = storage_path('app/transcript-pdf/' . Str::random(24));
        File::ensureDirectoryExists($dir);
        $page = $dir . '/snippet.html';
        $png = $dir . '/snippet.png';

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
                '--default-background-color=00000000',
                '--force-device-scale-factor=2',
                '--virtual-time-budget=10000',
                '--window-size=' . $width . ',' . $height,
                '--user-data-dir=' . $dir . '/profile',
                '--screenshot=' . $png,
                $this->fileUrl($page),
            ], $dir, ['HOME' => $dir], null, 120);
            $process->run();

            if (!is_file($png) || filesize($png) === 0) {
                throw new \RuntimeException('Chrome produced no picture: ' . Str::limit(trim($process->getErrorOutput()), 500));
            }

            return $this->trim(File::get($png));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** Crops a transparent PNG to the box of what was drawn on it. */
    protected function trim(string $png): string
    {
        $im = imagecreatefromstring($png);
        $w = imagesx($im);
        $h = imagesy($im);
        $top = $h; $left = $w; $bottom = -1; $right = -1;
        for ($y = 0; $y < $h; $y += 1) {
            for ($x = 0; $x < $w; $x += 2) {
                if ((imagecolorat($im, $x, $y) >> 24 & 0x7F) < 120) {
                    if ($y < $top) { $top = $y; }
                    if ($y > $bottom) { $bottom = $y; }
                    if ($x < $left) { $left = $x; }
                    if ($x > $right) { $right = $x; }
                }
            }
        }
        if ($bottom < 0) {
            imagedestroy($im);

            return $png;
        }
        $cw = min($w - $left, $right - $left + 2);
        $ch = $bottom - $top + 1;
        $out = imagecreatetruecolor($cw, $ch);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopy($out, $im, 0, 0, $left, $top, $cw, $ch);
        ob_start();
        imagepng($out);
        $bytes = ob_get_clean();
        imagedestroy($im);
        imagedestroy($out);

        return $bytes;
    }

    /**
     * Points the page's images and stylesheets at the files on disk, so Chrome
     * reads them directly instead of fetching them back from this same site.
     * Only links to files that exist are changed: the verification address
     * printed on each transcript is a link too, and must stay a web address.
     */
    public function localAssets(string $html): string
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
