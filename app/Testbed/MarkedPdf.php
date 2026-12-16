<?php

namespace App\Testbed;

use Barryvdh\DomPDF\PDF;

/** A PDF with "TESTBED - NOT VALID" across every page. */
class MarkedPdf extends PDF
{
    public const MARK = 'TESTBED - NOT VALID';

    public function render(): void
    {
        parent::render();

        $canvas = $this->dompdf->getCanvas();
        $font = $this->dompdf->getFontMetrics()->getFont('helvetica', 'bold');
        $w = $canvas->get_width();
        $h = $canvas->get_height();
        $size = min($w, $h) / 11;
        $length = $this->dompdf->getFontMetrics()->getTextWidth(self::MARK, $font, $size);

        // Drawn from the lower left towards the upper right, centred.
        $canvas->page_text(
            ($w - $length * 0.707) / 2, ($h + $length * 0.707) / 2 - $size,
            self::MARK, $font, $size, [0.95, 0.72, 0.72], 0, 0, -45
        );
        $canvas->page_text(12, 6, 'TESTBED: for training only. This document is not valid.', $font, 7, [0.75, 0.1, 0.1]);
    }
}
