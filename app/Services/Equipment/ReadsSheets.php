<?php

namespace App\Services\Equipment;

use Carbon\Carbon;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as SheetDate;

/** Reading a school's own spreadsheet: cells as people type them. */
trait ReadsSheets
{
    protected function value($sheet, int $col, int $row)
    {
        $cell = $sheet->getCellByColumnAndRow($col, $row);
        try {
            $v = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();
        } catch (\Throwable $e) {
            $v = '';
        }
        if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $v = $v->getPlainText();
        }
        if (is_numeric($v) && !is_string($v) && SheetDate::isDateTime($cell)) {
            return SheetDate::excelToDateTimeObject($v)->format('d/m/Y');
        }

        return is_bool($v) ? ($v ? 'yes' : 'no') : $v;
    }

    protected function plain(string $s): string
    {
        return preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($s)));
    }

    /** @return Carbon|null|false null when empty, false when it is not a date */
    protected function date($v)
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})#', $v, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.\- ](\d{1,2})[/.\- ](\d{4})$#', $v, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return false;
        }

        return checkdate($mo, $d, $y) && $y >= 1950 && $y <= 2100 ? Carbon::create($y, $mo, $d) : false;
    }

    /** "350 000", "350,000", "350.000 FCFA" and 350000 are the same amount. */
    protected function money($v)
    {
        if (is_int($v) || is_float($v)) {
            return $v >= 0 && $v < 1e12 ? round((float) $v, 2) : false;
        }
        $v = trim(preg_replace('/f?cfa|xaf|frs?/i', '', str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) $v)));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{1,3}([ .,]\d{3})+$/', $v)) {
            $v = preg_replace('/[ .,]/', '', $v);
        }

        return is_numeric($v) && $v >= 0 && $v < 1e12 ? round((float) $v, 2) : false;
    }
}
