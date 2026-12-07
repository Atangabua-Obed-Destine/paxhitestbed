<?php

namespace App\Services\Migration;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;

/**
 * Reads a filled-in migration template, whatever Excel saved.
 *
 * Schools fill templates in Excel and save them however the computer is set
 * up. Taken from EduTrust's SchoolCsv, where it is proven on real files:
 *
 *   - .xlsx / .xls: the sheet named "Fill in" if there is one, else the first;
 *   - .csv: commas or semicolons (a French Excel saves semicolons), a "sep="
 *     first line, a byte-order mark, and Windows-1252 text from old Excel;
 *   - headings in English or French, any case, with or without the * that
 *     marks a required column ("Date de naissance*", "DOB" -> date_of_birth).
 *
 * Values are returned as text. Dates and numbers are read by the importer,
 * which knows which column is which (self::date, self::number).
 */
class SheetReader
{
    /**
     * @param  array<string, string>  $aliases  heading people write => our heading
     * @return array{0: list<string>, 1: list<list<string>>} headings, then the rows (blank rows dropped)
     */
    public static function read(string $path, string $originalName, array $aliases = []): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $raw = in_array($extension, ['xlsx', 'xls', 'ods'], true)
            ? self::readSpreadsheet($path)
            : self::readCsv($path);

        // The first row that is not empty holds the headings.
        while ($raw !== [] && self::isBlank($raw[0])) {
            array_shift($raw);
        }
        if ($raw === []) {
            throw new RuntimeException(__('The file is empty.'));
        }

        $headers = array_map(fn ($h) => self::key((string) $h, $aliases), array_shift($raw));

        $rows = [];
        foreach ($raw as $row) {
            if (self::isBlank($row)) {
                continue;
            }
            $row = array_map(fn ($v) => trim((string) $v), $row);
            $rows[] = array_pad(array_slice($row, 0, count($headers)), count($headers), '');
        }

        return [$headers, $rows];
    }

    /** One row as heading => value. */
    public static function combine(array $headers, array $row): array
    {
        $out = [];
        foreach ($headers as $i => $header) {
            if ($header !== '' && !array_key_exists($header, $out)) {
                $out[$header] = $row[$i] ?? '';
            }
        }

        return $out;
    }

    /**
     * A heading as we name it: lower case, no accents, words joined by "_",
     * no "*", then the alias table. "Date de naissance*" -> date_de_naissance
     * -> date_of_birth.
     */
    public static function key(string $heading, array $aliases = []): string
    {
        $heading = str_replace('*', '', $heading);
        $heading = self::ascii(mb_strtolower(trim($heading)));
        $heading = trim(preg_replace('/[^a-z0-9]+/', '_', $heading), '_');

        return $aliases[$heading] ?? $heading;
    }

    /**
     * A date as the school writes it: day first (18/09/2002, 18-09-02,
     * 18.09.2002), ISO (2002-09-18), or an Excel date number. Null when it
     * cannot be read: never a guess at the month.
     */
    public static function date(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value) && (float) $value > 1000 && (float) $value < 80000) {
            return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
        }

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/', $value, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($y < 100) {
                // Two-digit years: a birth year is in the last century unless
                // that would make the person over 100.
                $y += ($y + 2000 <= (int) date('Y')) ? 2000 : 1900;
            }
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** "25 000", "25.000", "25,000 FCFA" -> 25000.0; null when it is not a number. */
    public static function number(?string $value): ?float
    {
        $value = trim(str_ireplace(['fcfa', 'cfa', 'xaf', 'frs', 'f'], '', (string) $value));
        if ($value === '') {
            return null;
        }
        $value = str_replace(["\u{00A0}", ' '], '', $value);
        // A comma or point followed by exactly three digits groups thousands.
        $value = preg_replace('/[.,](?=\d{3}(\D|$))/', '', $value);
        $value = str_replace(',', '.', $value);

        return is_numeric($value) ? (float) $value : null;
    }

    private static function readSpreadsheet(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        $sheet = $book->getSheetByName('Fill in') ?? $book->getSheet(0);

        // Raw values: dates stay Excel date numbers, read by self::date.
        return $sheet->toArray(null, true, false, false);
    }

    private static function readCsv(string $path): array
    {
        $text = (string) file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split('/\r\n|\r|\n/', $text);
        $delimiter = null;
        if ($lines !== [] && preg_match('/^sep=(.)\s*$/i', $lines[0], $m)) {
            $delimiter = $m[1];
            array_shift($lines);
        }
        if ($delimiter === null) {
            $first = $lines[0] ?? '';
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        }

        $handle = fopen('php://temp', 'w+');
        fwrite($handle, implode("\n", $lines));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    private static function isBlank(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function ascii(string $text): string
    {
        $map = ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n'];

        return strtr($text, $map);
    }
}
