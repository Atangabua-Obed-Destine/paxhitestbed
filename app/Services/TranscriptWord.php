<?php

namespace App\Services;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Image as ImageStyle;

/**
 * The bulk transcript run as a Word document (.docx) with real, editable
 * tables.
 *
 * Built from the same rendered page the printout and the PDF come from, so
 * every grade, GPA and total is the page's own -- nothing is recalculated
 * here, and the Word copy cannot disagree with the printed one. The parts
 * Word cannot lay out itself are pictures: the letterhead (free-form HTML
 * set under Academic -> Letterhead) and the diagonal watermark, taken by the
 * server's Chrome, and the verification QR code, drawn here.
 *
 * Each student is a section of their own, so each starts on a new page and
 * repeats the letterhead in its page header. Word lays the text out itself:
 * "shrink to one page" sets smaller type, but Word decides where pages break.
 */
class TranscriptWord
{
    protected string $tmp;

    public function __construct(protected TranscriptPdf $chrome)
    {
    }

    public function available(): bool
    {
        return class_exists(PhpWord::class) && $this->chrome->available();
    }

    /** The .docx file's bytes. */
    public function render(string $html, bool $landscape, bool $shrink): string
    {
        $this->tmp = storage_path('app/transcript-pdf/' . Str::random(24));
        File::ensureDirectoryExists($this->tmp);

        try {
            Settings::setOutputEscapingEnabled(true);
            $word = new PhpWord();
            $k = $shrink ? 0.82 : 1.0;
            $word->setDefaultFontName('Arial');
            $word->setDefaultFontSize(round(8 * $k, 1));
            // Single-spaced with no gap after paragraphs, as the page is:
            // Word's own 1.15 spacing alone pushed a transcript onto a second page.
            $word->setDefaultParagraphStyle(['spaceBefore' => 0, 'spaceAfter' => 0, 'spacing' => 0, 'lineHeight' => 1.0]);

            $pages = $this->parse($html);
            $contentMm = ($landscape ? 297 : 210) - 24;
            $contentTw = (int) round($contentMm * 56.7);
            $letterhead = null;
            $watermarks = [];
            $testbed = (bool) config('testbed.enabled');

            foreach ($pages as $p) {
                if ($testbed) {
                    $p['watermark'] = 'Testbed not valid';
                    $p['watermarkPx'] = 72;
                }
                if ($p['letterhead'] && $letterhead === null) {
                    $letterhead = $this->letterheadImage((int) round($contentMm * 3.78));
                }
                if ($p['watermark'] !== '' && !isset($watermarks[$p['watermark']])) {
                    $watermarks[$p['watermark']] = $this->watermarkImage($p['watermark'], $p['watermarkPx'], $landscape);
                }

                $section = $word->addSection([
                    'paperSize' => 'A4',
                    'orientation' => $landscape ? 'landscape' : 'portrait',
                    'marginLeft' => 680, 'marginRight' => 680,
                    'marginTop' => 567, 'marginBottom' => 567,
                    'headerHeight' => 283, 'footerHeight' => 283,
                ]);

                $header = $section->addHeader();
                if ($testbed) {
                    $header->addText('TESTBED: for training only. This document is not valid.', ['bold' => true, 'size' => 8, 'color' => 'B91C1C'], ['alignment' => Jc::CENTER]);
                }
                if ($p['letterhead'] && $letterhead) {
                    [$file, $w, $h] = $letterhead;
                    // Shrink to one page takes a quarter off the letterhead too:
                    // it is the tallest thing on the sheet.
                    $wPt = $contentMm * 2.835 * ($shrink ? 0.68 : 1);
                    $header->addImage($file, [
                        'unit' => ImageStyle::UNIT_PT,
                        'width' => $wPt, 'height' => $wPt * $h / $w,
                        'alignment' => Jc::CENTER,
                    ]);
                }
                if ($p['watermark'] !== '' && ($wm = $watermarks[$p['watermark']])) {
                    [$file, $w, $h] = $wm;
                    $wPt = ($landscape ? 190 : 160) * 2.835;
                    $header->addImage($file, [
                        'unit' => ImageStyle::UNIT_PT,
                        'width' => $wPt, 'height' => $wPt * $h / $w,
                        'positioning' => ImageStyle::POSITION_ABSOLUTE,
                        'posHorizontal' => ImageStyle::POSITION_HORIZONTAL_CENTER,
                        'posHorizontalRel' => ImageStyle::POSITION_RELATIVE_TO_PAGE,
                        'posVertical' => ImageStyle::POSITION_VERTICAL_CENTER,
                        'posVerticalRel' => ImageStyle::POSITION_RELATIVE_TO_PAGE,
                        'wrappingStyle' => ImageStyle::WRAPPING_STYLE_BEHIND,
                    ]);
                }

                $this->student($section, $p, $contentTw, $landscape, $k);
            }

            $out = $this->tmp . '/transcripts.docx';
            IOFactory::createWriter($word, 'Word2007')->save($out);

            return File::get($out);
        } finally {
            File::deleteDirectory($this->tmp);
        }
    }

    // ---------------------------------------------------------------- layout

    protected function student($section, array $p, int $width, bool $landscape, float $k): void
    {
        $tight = ['spaceBefore' => 0, 'spaceAfter' => 0];
        $center = $tight + ['alignment' => Jc::CENTER];

        $section->addText(Str::upper($p['title']), ['name' => 'Georgia', 'bold' => true, 'size' => round(14 * $k), 'spacing' => 60], $center);
        if ($p['subtitle'] !== '') {
            $section->addText(Str::upper($p['subtitle']), ['size' => round(6.5 * $k, 1), 'color' => '666666', 'spacing' => 30], $center);
        }

        // The student's details: label / value pairs, as on the page.
        $cols = max(array_map('count', $p['info'] ?: [[]])) ?: 2;
        $info = $section->addTable(['borderTopSize' => 12, 'borderTopColor' => '1A1A1A', 'cellMarginLeft' => 30, 'cellMarginRight' => 60, 'layout' => 'fixed']);
        foreach ($p['info'] as $row) {
            $info->addRow();
            for ($i = 0; $i < $cols; $i++) {
                $text = $row[$i] ?? '';
                $isLabel = $i % 2 === 0;
                // Values get more of the pair than labels, so a programme
                // name stays on one line instead of three.
                $pairW = $width / ($cols / 2);
                $cell = $info->addCell((int) ($pairW * ($isLabel ? 0.38 : 0.62)));
                $cell->addText($text === '' ? '' : ($isLabel ? Str::upper($text) . ' :' : $text),
                    $isLabel ? ['size' => round(6.5 * $k, 1), 'bold' => true, 'color' => '444444'] : ['size' => round(8 * $k, 1), 'bold' => true],
                    $tight);
            }
        }

        // Grading scale, one line.
        if ($p['scale']) {
            $section->addText(Str::upper($p['scaleTitle'] ?: 'Grading Scale'), ['size' => round(6.5 * $k, 1), 'bold' => true, 'spacing' => 20], $center + ['spaceBefore' => 60]);
            $run = $section->addTextRun($center + ['spaceAfter' => 80]);
            foreach ($p['scale'] as $i => [$grade, $point, $range]) {
                $run->addText(($i ? '      ' : '') . $grade . ' ', ['size' => round(7 * $k, 1), 'bold' => true]);
                $run->addText($point . ' ', ['size' => round(7 * $k, 1), 'bold' => true]);
                $run->addText($range, ['size' => round(7 * $k, 1), 'color' => '777777']);
            }
        }

        // The semesters. Sideways, in the page's two columns, each table under
        // the one before it -- the same split as the printout.
        $tight = ['spaceBefore' => 0, 'spaceAfter' => 0];
        if ($p['columns']) {
            $gap = 280;
            $half = (int) (($width - $gap) / 2);
            $grid = $section->addTable(['layout' => 'fixed', 'cellMarginLeft' => 0, 'cellMarginRight' => 0]);
            $grid->addRow();
            foreach ($p['columns'] as $j => $column) {
                $cell = $grid->addCell($half + ($j === 0 ? $gap : 0), ['valign' => 'top']);
                foreach ($column as $sem) {
                    $this->semester($cell, $sem, $half, $k, true);
                    $cell->addText('', ['size' => 4], $tight);
                }
            }
        } else {
            foreach ($p['semesters'] as $sem) {
                $this->semester($section, $sem, $width, $k, false);
                $section->addText('', ['size' => 4], $tight);
            }
        }

        $this->summary($section, $p, $width, $k);

        if ($landscape) {
            // One band: the key on the left, the verification above the
            // Registrar's line on the right.
            $band = $section->addTable(['layout' => 'fixed', 'cellMarginTop' => 60]);
            $band->addRow();
            $keyW = (int) ($width * 0.58);
            $this->key($band->addCell($keyW, ['valign' => 'top']), $p, $keyW - 200, $k, 2);
            $side = $band->addCell($width - $keyW, ['valign' => 'top']);
            $this->verification($side, $p, $width - $keyW, $k);
            $side->addText('', [], ['spaceBefore' => $k < 1 ? 300 : 500, 'spaceAfter' => 0]);
            $this->signature($side, $p, $width - $keyW - 100, $k);
        } else {
            $this->key($section, $p, $width, $k, 3);
            // Verification on the left, the Registrar's signature on the right.
            $foot = $section->addTable(['layout' => 'fixed', 'cellMarginTop' => $k < 1 ? 40 : 120]);
            $foot->addRow();
            $this->verification($foot->addCell((int) ($width * 0.62), ['valign' => 'bottom']), $p, (int) ($width * 0.62), $k);
            $right = $foot->addCell((int) ($width * 0.38), ['valign' => 'bottom']);
            $right->addText('', [], ['spaceBefore' => $k < 1 ? 380 : 900, 'spaceAfter' => 0]);
            $this->signature($right, $p, (int) ($width * 0.36), $k);
        }

        if ($p['end'] !== '') {
            $section->addText('— — —   ' . Str::upper($p['end']) . '   — — —', ['size' => round(6 * $k, 1), 'color' => '999999', 'spacing' => 40], $center + ['spaceBefore' => 80]);
        }
    }

    protected function semester($container, array $sem, int $width, float $k, bool $narrow): void
    {
        $pct = $narrow ? [11, 37, 5, 7, 9, 8, 8, 6, 9] : [10, 36, 5, 7, 9, 8, 8, 7, 10];
        $w = array_map(fn ($x) => (int) ($width * $x / 100), $pct);
        $size = round(($narrow ? 7 : 7.5) * $k, 1);
        $t = $container->addTable(['layout' => 'fixed', 'cellMarginLeft' => 40, 'cellMarginRight' => 40]);
        $tight = ['spaceBefore' => 0, 'spaceAfter' => 0];
        $line = ['borderBottomSize' => 4, 'borderBottomColor' => 'DDDDDD'];

        $t->addRow();
        $t->addCell(array_sum($w), ['gridSpan' => 9, 'borderBottomSize' => 6, 'borderBottomColor' => '999999'])
            ->addText(Str::upper($sem['header']), ['size' => $size, 'bold' => true, 'spacing' => 10], $tight + ['alignment' => Jc::CENTER]);

        $t->addRow();
        foreach ($sem['cols'] as $i => $h) {
            $t->addCell($w[$i] ?? 500, ['bgColor' => 'F2F2F2', 'borderTopSize' => 6, 'borderTopColor' => 'BBBBBB', 'borderBottomSize' => 6, 'borderBottomColor' => 'BBBBBB'])
                ->addText(Str::upper($h), ['size' => round(6 * $k, 1), 'bold' => true], $tight + ['alignment' => $i < 2 ? Jc::LEFT : Jc::CENTER]);
        }

        foreach ($sem['rows'] as $r) {
            $t->addRow();
            foreach ($r as $i => $v) {
                $t->addCell($w[$i] ?? 500, $line)->addText($v, ['size' => $size, 'bold' => in_array($i, [0, 7], true)],
                    $tight + ['alignment' => $i === 1 ? Jc::LEFT : ($i === 0 ? Jc::LEFT : Jc::CENTER)]);
            }
        }

        foreach (['subtotal', 'gpa'] as $kind) {
            if (!$sem[$kind]) {
                continue;
            }
            $t->addRow();
            $col = 0;
            foreach ($sem[$kind] as $n => [$text, $span]) {
                $cw = array_sum(array_slice($w, $col, $span));
                $style = $span > 1 ? ['gridSpan' => $span] : [];
                if ($kind === 'gpa') {
                    $style += ['borderBottomSize' => 12, 'borderBottomColor' => '1A1A1A'];
                }
                $first = $n === 0;
                $align = $first ? Jc::LEFT : ($kind === 'gpa' ? Jc::RIGHT : Jc::CENTER);
                $font = ['size' => $kind === 'gpa' && !$first ? round(6.5 * $k, 1) : $size, 'bold' => $first || $kind === 'subtotal'];
                $t->addCell($cw ?: 500, $style)->addText($text, $font + ($kind === 'gpa' && !$first ? ['color' => '555555'] : []), $tight + ['alignment' => $align]);
                $col += $span;
            }
        }
    }

    protected function summary($container, array $p, int $width, float $k): void
    {
        if (!$p['summary']) {
            return;
        }
        $center = ['spaceBefore' => 0, 'spaceAfter' => 0, 'alignment' => Jc::CENTER];
        $n = count($p['summary']);
        $box = $container->addTable(['layout' => 'fixed', 'borderSize' => 12, 'borderColor' => '1A1A1A', 'cellMarginTop' => 30, 'cellMarginBottom' => 30]);
        $box->addRow();
        foreach ($p['summary'] as $i => [$label, $value]) {
            $cell = $box->addCell((int) ($width / $n), ['borderRightSize' => $i < $n - 1 ? 4 : 0, 'borderRightColor' => '999999']);
            $cell->addText(Str::upper($label), ['size' => round(6 * $k, 1), 'color' => '555555', 'spacing' => 20], $center);
            $cell->addText($value, ['name' => 'Georgia', 'bold' => true, 'size' => round(($i === 0 ? 14 : 12) * $k)], $center);
        }
    }

    protected function key($container, array $p, int $width, float $k, int $keyColumns): void
    {
        if (!$p['key']) {
            return;
        }
        $tight = ['spaceBefore' => 0, 'spaceAfter' => 0];
        $container->addText(Str::upper($p['keyTitle'] ?: 'Key to this Transcript'), ['size' => round(6.5 * $k, 1), 'bold' => true, 'spacing' => 20],
            $tight + ['alignment' => Jc::CENTER, 'spaceBefore' => $k < 1 ? 40 : 100, 'spaceAfter' => 20]);
        $perCol = (int) ceil(count($p['key']) / $keyColumns);
        $cols = array_chunk($p['key'], $perCol);
        $key = $container->addTable(['layout' => 'fixed', 'borderTopSize' => 4, 'borderTopColor' => '999999', 'cellMarginLeft' => 20]);
        $colW = (int) ($width / $keyColumns);
        for ($r = 0; $r < $perCol; $r++) {
            $key->addRow();
            foreach ($cols as $c) {
                [$term, $def] = $c[$r] ?? ['', ''];
                $key->addCell((int) ($colW * 0.3))->addText($term, ['size' => round(6 * $k, 1), 'bold' => true], $tight);
                $key->addCell((int) ($colW * 0.7))->addText($def, ['size' => round(6 * $k, 1), 'color' => '444444'], $tight);
            }
        }
    }

    /** The QR code beside "Verify this transcript", its address and reference. */
    protected function verification($container, array $p, int $width, float $k): void
    {
        if ($p['verifyUrl'] === '') {
            return;
        }
        $tight = ['spaceBefore' => 0, 'spaceAfter' => 0];
        $inner = $container->addTable(['layout' => 'fixed']);
        $inner->addRow();
        $qr = $this->qrImage($p['verifyUrl']);
        $inner->addCell(1250, ['valign' => 'center'])->addImage($qr, ['unit' => ImageStyle::UNIT_PT, 'width' => $k < 1 ? 42 : 54, 'height' => $k < 1 ? 42 : 54]);
        $text = $inner->addCell(max(1500, $width - 1300), ['valign' => 'center']);
        $text->addText(Str::upper($p['verifyTitle']), ['size' => round(7 * $k, 1), 'bold' => true, 'spacing' => 20], $tight);
        foreach ($p['verifyLines'] as $line) {
            $text->addText($line, ['size' => round(6.5 * $k, 1), 'color' => '444444'], $tight);
        }
    }

    protected function signature($container, array $p, int $width, float $k): void
    {
        $sig = $container->addTable(['layout' => 'fixed']);
        $sig->addRow();
        $sig->addCell($width, ['borderTopSize' => 8, 'borderTopColor' => '1A1A1A'])
            ->addText(Str::upper($p['registrar']), ['size' => round(7 * $k, 1), 'bold' => true, 'spacing' => 20],
                ['spaceBefore' => 0, 'spaceAfter' => 0, 'alignment' => Jc::CENTER]);
    }

    // ---------------------------------------------------------------- pictures

    protected function letterheadImage(int $widthPx): ?array
    {
        $service = app(LetterheadService::class);
        $html = $service->render(false);
        if (trim($html) === '') {
            return null;
        }
        $png = $this->chrome->screenshot('<!DOCTYPE html><html><head><meta charset="utf-8">' . $service->styles()
            . '<style>html,body{margin:0;padding:0;background:transparent}</style></head><body>' . $html . '</body></html>', $widthPx, 700);

        return $this->save('letterhead.png', $png);
    }

    protected function watermarkImage(string $text, int $px, bool $landscape): ?array
    {
        $w = $landscape ? 1123 : 794;
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . 'html,body{margin:0;background:transparent}'
            . 'div{width:' . $w . 'px;height:794px;display:flex;align-items:center;justify-content:center}'
            . 'span{transform:rotate(-32deg);font-family:Georgia,"Liberation Serif",serif;font-weight:900;text-transform:uppercase;'
            . 'letter-spacing:6px;text-align:center;line-height:1.15;width:150mm;font-size:' . $px . 'px;color:'
            . (config('testbed.enabled') ? 'rgba(185,28,28,0.28)' : 'rgba(26,26,26,0.04)') . '}'
            . '</style></head><body><div><span>' . e($text) . '</span></div></body></html>';

        return $this->save('watermark-' . md5($text) . '.png', $this->chrome->screenshot($html, $w, 794));
    }

    /** The verification QR as a PNG, drawn module by module (no imagick needed). */
    protected function qrImage(string $url): string
    {
        $matrix = Encoder::encode($url, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $n = $matrix->getWidth();
        $m = 8;
        $im = imagecreatetruecolor($n * $m, $n * $m);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefill($im, 0, 0, $white);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    imagefilledrectangle($im, $x * $m, $y * $m, ($x + 1) * $m - 1, ($y + 1) * $m - 1, $black);
                }
            }
        }
        $file = $this->tmp . '/qr-' . md5($url) . '.png';
        imagepng($im, $file);
        imagedestroy($im);

        return $file;
    }

    protected function save(string $name, string $png): ?array
    {
        $size = @getimagesizefromstring($png);
        if (!$size) {
            return null;
        }
        $file = $this->tmp . '/' . $name;
        File::put($file, $png);

        return [$file, $size[0], $size[1]];
    }

    // ---------------------------------------------------------------- reading the page

    /** Each transcript on the rendered page, as plain data. */
    protected function parse(string $html): array
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $xp = new DOMXPath($dom);
        $cls = fn (string $c) => "contains(concat(' ', normalize-space(@class), ' '), ' $c ')";
        $text = fn (?\DOMNode $n) => $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : '';
        $first = fn (string $q, \DOMNode $ctx) => $xp->query($q, $ctx)->item(0);

        $pages = [];
        foreach ($xp->query("//div[{$cls('tp-page')}]") as $page) {
            $p = [];
            $p['letterhead'] = $xp->query(".//td[{$cls('tp-sheet-head')}]", $page)->length > 0;
            $wm = $first(".//div[{$cls('tp-watermark')}]/span", $page);
            $p['watermark'] = $text($wm);
            $p['watermarkPx'] = $wm && preg_match('/font-size:\s*(\d+)px/', $wm->getAttribute('style'), $m) ? (int) $m[1] : 56;
            $p['title'] = $text($first(".//div[{$cls('tp-doc-title')}]/h2", $page)) ?: 'Academic Transcript';
            $p['subtitle'] = $text($first(".//div[{$cls('tp-doc-subtitle')}]", $page));

            $p['info'] = [];
            foreach ($xp->query(".//div[{$cls('tp-info-row')}]", $page) as $row) {
                $cells = [];
                foreach ($xp->query("./div[{$cls('tp-info-cell')}]", $row) as $c) {
                    $cells[] = $text($c);
                }
                $p['info'][] = $cells;
            }

            $p['scaleTitle'] = $text($first(".//div[{$cls('tp-grade-scale-top')}]/div[{$cls('tp-grade-scale-title')}]", $page));
            $p['scale'] = [];
            foreach ($xp->query(".//div[{$cls('tp-grade-scale-top')}]//div[{$cls('tp-grade-scale-item')}]", $page) as $it) {
                $p['scale'][] = [
                    $text($first(".//span[{$cls('tp-gs-grade')}]", $it)),
                    $text($first(".//span[{$cls('tp-gs-point')}]", $it)),
                    $text($first(".//span[{$cls('tp-gs-range')}]", $it)),
                ];
            }

            $p['semesters'] = [];
            $parseSemester = function (\DOMNode $tbody) use ($xp, $text) {
                $sem = ['header' => '', 'cols' => [], 'rows' => [], 'subtotal' => [], 'gpa' => []];
                foreach ($xp->query('./tr', $tbody) as $tr) {
                    /** @var DOMElement $tr */
                    $c = ' ' . $tr->getAttribute('class') . ' ';
                    $cells = [];
                    foreach ($xp->query('./td|./th', $tr) as $td) {
                        /** @var DOMElement $td */
                        $cells[] = [$text($td), max(1, (int) $td->getAttribute('colspan'))];
                    }
                    if (str_contains($c, ' tp-sem-header ')) {
                        $sem['header'] = $cells[0][0] ?? '';
                    } elseif (str_contains($c, ' tp-col-headers ')) {
                        $sem['cols'] = array_column($cells, 0);
                    } elseif (str_contains($c, ' tp-sem-subtotal ')) {
                        $sem['subtotal'] = $cells;
                    } elseif (str_contains($c, ' tp-sem-gpa ')) {
                        $sem['gpa'] = $cells;
                    } else {
                        $sem['rows'][] = array_column($cells, 0);
                    }
                }
                return $sem;
            };
            foreach ($xp->query(".//table[{$cls('tp-records-table')}]/tbody", $page) as $tbody) {
                $p['semesters'][] = $parseSemester($tbody);
            }
            // Sideways: the page's own two columns, as laid out for print.
            $p['columns'] = [];
            foreach ($xp->query(".//div[{$cls('tp-sem-cols')}]/div[{$cls('tp-sem-col')}]", $page) as $col) {
                $column = [];
                foreach ($xp->query(".//table[{$cls('tp-records-table')}]/tbody", $col) as $tbody) {
                    $column[] = $parseSemester($tbody);
                }
                $p['columns'][] = $column;
            }

            $p['summary'] = [];
            foreach ($xp->query(".//div[{$cls('tp-summary-item')}]", $page) as $it) {
                $p['summary'][] = [
                    $text($first(".//span[{$cls('tp-summary-label')}]", $it)),
                    $text($first(".//span[{$cls('tp-summary-value')}]", $it)),
                ];
            }
            $p['keyTitle'] = $text($first(".//div[{$cls('tp-key')}]/div[{$cls('tp-grade-scale-title')}]", $page));
            $p['key'] = [];
            foreach ($xp->query(".//div[{$cls('tp-key-item')}]", $page) as $it) {
                $term = $text($first(".//span[{$cls('tp-key-term')}]", $it));
                $all = $text($it);
                $p['key'][] = [$term, trim(Str::after($all, $term))];
            }

            $verify = $first(".//div[{$cls('tp-verify-text')}]", $page);
            $p['verifyTitle'] = $text($verify ? $first('./strong', $verify) : null);
            $body = trim(Str::after($text($verify), $p['verifyTitle']));
            $p['verifyUrl'] = preg_match('#https?://\S+#', $body, $m) ? $m[0] : '';
            $p['verifyLines'] = $body === '' ? [] : array_values(array_filter(array_map('trim',
                preg_split('/(?=' . preg_quote(__('Reference'), '/') . ':)/u', $body, 2))));
            $p['registrar'] = $text($first(".//div[{$cls('tp-sig-label')}]", $page)) ?: 'Registrar';
            $p['end'] = $text($first(".//div[{$cls('tp-end-marker')}]", $page));

            $pages[] = $p;
        }

        return $pages;
    }
}
