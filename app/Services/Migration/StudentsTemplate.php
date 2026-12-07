<?php

namespace App\Services\Migration;

use App\Models\Program;
use App\Models\Semester;
use App\Models\Setting;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The Students template, generated from the school's own setup.
 *
 * Three sheets: "Read me" (what each column means), "Fill in" (the headings
 * and one example row) and "Codes" (the programmes and semesters this school
 * actually has). The system sets the format, so nobody invents a layout.
 */
class StudentsTemplate
{
    /** What each column means, in the order of StudentsImporter::COLUMNS. */
    private const HELP = [
        'matricule' => 'The matricule on the student\'s ID card. Kept exactly. Must be unique.',
        'surname' => 'Family name.',
        'first_names' => 'All other names.',
        'sex' => 'M or F.',
        'date_of_birth' => 'Day first: 18/09/2002.',
        'nationality' => 'Optional.',
        'phone' => 'Optional. The student\'s own number.',
        'email' => 'Optional. The student\'s own address; two students cannot share one.',
        'national_id' => 'Optional. ID card number.',
        'programme' => 'A programme code from the Codes sheet.',
        'intake_year' => 'The year they started, e.g. 2023. Sets their batch.',
        'status' => 'active (studying now), graduated, or left (left without finishing).',
        'current_semester' => 'For active students only: where they are now, e.g. Y2 S1 (Year 2, First Semester).',
        'left_year' => 'For students who left: the year they left, e.g. 2024.',
        'left_reason' => 'For students who left: withdrew, dismissed, transferred out...',
        'guardian_name' => 'Optional.',
        'guardian_phone' => 'Optional.',
        'address' => 'Optional.',
    ];

    private const EXAMPLE = [
        'PAX23MBH014', 'FON', 'Grace Mbuh', 'F', '18/09/2002', 'Cameroonian', '678445120', '', '', '', '2023', 'active', 'Y2 S1', '', '', 'Joseph Fon', '670112233', 'Bamunka, Ndop',
    ];

    public function build(): Spreadsheet
    {
        $book = new Spreadsheet();
        $school = optional(Setting::where('status', '1')->first())->title ?: config('app.name');
        $programmes = Program::where('status', 1)->orderBy('title')->get();

        // Read me
        $readMe = $book->getActiveSheet();
        $readMe->setTitle('Read me');
        $readMe->setCellValue('A1', 'Students for ' . $school . ': one row per student');
        $readMe->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $lines = [
            'Fill in the "Fill in" sheet: one row per student, current students, graduates and students who left.',
            'Columns marked * must be filled. Keep the headings as they are; extra columns are ignored.',
            'Upload this file under Admission > Data migration. Nothing is saved until you have seen the preview and confirmed it.',
            'Sending the same file again is safe: students already imported are skipped.',
            'Results come later, on mark sheets the system generates for each programme, year and semester.',
        ];
        $row = 3;
        foreach ($lines as $line) {
            $readMe->setCellValue('A' . $row++, $line);
        }
        $row++;
        $readMe->setCellValue('A' . $row, 'Column');
        $readMe->setCellValue('B' . $row, 'What to write');
        $readMe->getStyle("A{$row}:B{$row}")->getFont()->setBold(true);
        $row++;
        foreach (StudentsImporter::COLUMNS as $column) {
            $key = rtrim($column, '*');
            $readMe->setCellValue('A' . $row, $column);
            $readMe->setCellValue('B' . $row, self::HELP[$key] ?? '');
            $row++;
        }
        $readMe->getColumnDimension('A')->setWidth(22);
        $readMe->getColumnDimension('B')->setWidth(95);

        // Fill in
        $fill = $book->createSheet();
        $fill->setTitle('Fill in');
        foreach (StudentsImporter::COLUMNS as $i => $column) {
            $cell = $fill->getCellByColumnAndRow($i + 1, 1);
            $cell->setValue($column);
            $fill->getColumnDimensionByColumn($i + 1)->setWidth(max(12, strlen($column) + 4));
        }
        $example = self::EXAMPLE;
        $example[9] = optional($programmes->first())->shortcode ?? '';
        foreach ($example as $i => $value) {
            $fill->getCellByColumnAndRow($i + 1, 2)->setValueExplicit($value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $last = $fill->getHighestColumn();
        $fill->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $fill->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DCE6F1');
        $fill->getStyle("A2:{$last}2")->getFont()->setItalic(true)->getColor()->setRGB('7F7F7F');
        $fill->freezePane('A2');
        // Dates and matricules as text, so Excel does not reformat them.
        $fill->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $fill->getStyle('E:E')->getNumberFormat()->setFormatCode('@');

        // Codes
        $codes = $book->createSheet();
        $codes->setTitle('Codes');
        $codes->fromArray(['Programme code', 'Programme', 'Semesters it has'], null, 'A1');
        $codes->getStyle('A1:C1')->getFont()->setBold(true);
        $r = 2;
        foreach ($programmes as $programme) {
            $semesters = Semester::whereHas('programs', fn ($q) => $q->where('programs.id', $programme->id))
                ->where('is_resit', 0)->where('status', 1)->orderBy('year')->orderBy('semester_type')->get()
                ->map(fn ($s) => 'Y' . $s->year . ' S' . $s->semester_type)->implode(', ');
            $codes->fromArray([$programme->shortcode, $programme->title, $semesters], null, 'A' . $r++);
        }
        $r++;
        $codes->setCellValue('A' . $r, 'status');
        $codes->setCellValue('B' . $r++, 'active, graduated, left');
        $codes->setCellValue('A' . $r, 'sex');
        $codes->setCellValue('B' . $r, 'M, F');
        $codes->getColumnDimension('A')->setWidth(20);
        $codes->getColumnDimension('B')->setWidth(55);
        $codes->getColumnDimension('C')->setWidth(40);

        $book->setActiveSheetIndex(1);

        return $book;
    }

    /** The workbook as bytes, for a download. */
    public function bytes(): string
    {
        $writer = new Xlsx($this->build());
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }
}
