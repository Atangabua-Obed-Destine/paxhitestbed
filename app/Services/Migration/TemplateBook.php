<?php

namespace App\Services\Migration;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The common shape of every migration template: a "Read me" sheet, a "Fill in"
 * sheet (headings, then rows) and, where useful, a "Codes" sheet.
 */
class TemplateBook
{
    private Spreadsheet $book;

    public function __construct()
    {
        $this->book = new Spreadsheet();
        $this->book->getActiveSheet()->setTitle('Read me');
    }

    /** @param list<string> $lines  @param array<string,string> $columns column => what to write */
    public function readMe(string $title, array $lines, array $columns = []): self
    {
        $sheet = $this->book->getSheetByName('Read me');
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $row = 3;
        foreach ($lines as $line) {
            $sheet->setCellValue('A' . $row++, $line);
        }
        if ($columns) {
            $row++;
            $sheet->setCellValue('A' . $row, 'Column');
            $sheet->setCellValue('B' . $row, 'What to write');
            $sheet->getStyle("A{$row}:B{$row}")->getFont()->setBold(true);
            $row++;
            foreach ($columns as $column => $help) {
                $sheet->setCellValue('A' . $row, $column);
                $sheet->setCellValue('B' . $row, $help);
                $row++;
            }
        }
        $sheet->getColumnDimension('A')->setWidth(26);
        $sheet->getColumnDimension('B')->setWidth(95);

        return $this;
    }

    /**
     * @param list<string> $headings
     * @param list<list<string>> $rows written as text, so Excel keeps matricules and dates as typed
     * @param int $prefilledColumns leading columns shaded as "do not change"
     */
    public function fillIn(array $headings, array $rows, int $prefilledColumns = 0): self
    {
        $sheet = $this->book->createSheet();
        $sheet->setTitle('Fill in');
        foreach ($headings as $i => $heading) {
            $sheet->getCellByColumnAndRow($i + 1, 1)->setValue($heading);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth(max(11, min(34, strlen($heading) + 3)));
        }
        foreach ($rows as $r => $row) {
            foreach ($row as $i => $value) {
                $sheet->getCellByColumnAndRow($i + 1, $r + 2)->setValueExplicit((string) $value, DataType::TYPE_STRING);
            }
        }
        $last = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DCE6F1');
        if ($prefilledColumns > 0 && count($rows) > 0) {
            $lastPre = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($prefilledColumns);
            $sheet->getStyle('A2:' . $lastPre . (count($rows) + 1))->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
        }
        $sheet->freezePane($prefilledColumns > 0 ? \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($prefilledColumns + 1) . '2' : 'A2');

        return $this;
    }

    /** @param list<list<string>> $rows first row is the heading */
    public function codes(array $rows): self
    {
        $sheet = $this->book->createSheet();
        $sheet->setTitle('Codes');
        $sheet->fromArray($rows, null, 'A1');
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        foreach (range('A', $sheet->getHighestColumn()) as $col) {
            $sheet->getColumnDimension($col)->setWidth(28);
        }

        return $this;
    }

    public function bytes(): string
    {
        $this->book->setActiveSheetIndex($this->book->getSheetCount() > 1 ? 1 : 0);
        ob_start();
        (new Xlsx($this->book))->save('php://output');

        return (string) ob_get_clean();
    }
}
