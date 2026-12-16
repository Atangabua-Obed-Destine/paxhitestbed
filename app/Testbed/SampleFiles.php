<?php

namespace App\Testbed;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

/** The stand-ins for uploaded documents and for the pictures inside letters. */
class SampleFiles
{
    public static function write(): int
    {
        // It overwrites pictures under uploads/, so never outside the training copy.
        if ($why = Anonymiser::refusal()) {
            throw new \RuntimeException($why);
        }

        $n = 0;
        $dir = self::folder('student');
        $sample = "$dir/sample-document.pdf";
        file_put_contents($sample, Pdf::loadHTML('<body style="font-family: sans-serif"><h1>Sample document</h1>'
            . '<p>This stands in for a document an applicant uploaded. The testbed holds no real documents.</p></body>')->output());
        foreach (DB::table('application_documents')->where('file_path', 'like', 'sample-document-%')->pluck('file_path') as $file) {
            $n += (int) copy($sample, "$dir/" . basename($file));
        }

        // Letters name their pictures, and those hold real signatures and stamps.
        $html = '';
        foreach (['degree_type_application_settings', 'letterhead_settings', 'certificate_templates', 'application_settings', 'pages', 'news', 'notices'] as $table) {
            $html .= json_encode(DB::table($table)->get(), JSON_UNESCAPED_SLASHES);
        }
        preg_match_all('/editor_[A-Za-z0-9_]+\.(?:png|jpe?g|gif|webp)/', $html, $m);
        $dir = self::folder('editor');
        foreach (array_unique($m[0]) as $file) {
            if (!in_array($file, config('testbed.safe_editor_images'), true)) {
                self::picture("$dir/$file", 'SAMPLE ONLY');
                $n++;
            }
        }

        return $n;
    }

    private static function folder(string $name): string
    {
        $dir = public_path("uploads/$name");
        is_dir($dir) || mkdir($dir, 0755, true);

        return $dir;
    }

    private static function picture(string $path, string $words): void
    {
        $im = imagecreatetruecolor(700, 260);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        $red = imagecolorallocate($im, 185, 28, 28);
        imagesetthickness($im, 6);
        imagerectangle($im, 10, 10, 689, 249, $red);
        imagettftext($im, 52, 0, 90, 155, $red, base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf'), $words);
        match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => imagejpeg($im, $path, 88),
            'gif' => imagegif($im, $path),
            'webp' => imagewebp($im, $path),
            default => imagepng($im, $path),
        };
        imagedestroy($im);
    }
}
