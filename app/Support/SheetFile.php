<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** A plain Excel file: one row of headings, then the rows. */
class SheetFile
{
    public static function download(array $head, array $rows, string $name, string $title)
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle(mb_substr($title, 0, 30));
        $sheet->fromArray($head, null, 'A1');
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $v) {
                // Words always as text: a name that starts with "=" must not become a formula.
                is_float($v) ? $sheet->setCellValueByColumnAndRow($c + 1, $r + 2, $v) : $sheet->setCellValueExplicitByColumnAndRow($c + 1, $r + 2, (string) $v, DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        foreach (range(1, count($head)) as $c) {
            $sheet->getColumnDimensionByColumn($c)->setWidth(20);
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => IOFactory::createWriter($book, 'Xlsx')->save('php://output'),
            $name . '.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
