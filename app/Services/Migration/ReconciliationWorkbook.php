<?php

namespace App\Services\Migration;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The reconciliation report as an Excel workbook, to share with the school
 * and keep with the sign-off: one sheet per section of the page.
 */
class ReconciliationWorkbook
{
    private const STATES = [
        'match' => 'Matches', 'differs' => 'Differs', 'explained' => 'Explained',
        'missing' => 'No figure yet', 'open' => 'To add to the course list',
    ];

    /** Writes the workbook to a temporary file and returns its path. */
    public function write(array $r): string
    {
        $book = new Spreadsheet();
        $state = fn ($s) => __(self::STATES[$s] ?? (string) $s);

        $summary = $book->getActiveSheet()->setTitle(__('Summary'));
        $rows = [[__('Migration reconciliation'), now()->format('d/m/Y H:i')], []];
        foreach ($r['figures'] as $what => $n) {
            $rows[] = [ucfirst(str_replace('_', ' ', $what)), $n];
        }
        $rows[] = [];
        $rows[] = [$r['blockers'] ? __('Not ready to sign off') : __('Ready to sign off')];
        foreach ($r['blockers'] as $b) {
            $rows[] = ['- ' . $b];
        }
        if ($r['signoff']) {
            $rows[] = [];
            $rows[] = [__('Last signed off'), $r['signoff']->created_at->format('d/m/Y H:i'),
                trim(optional($r['signoff']->signer)->first_name . ' ' . optional($r['signoff']->signer)->last_name),
                $r['signed_off'] ? __('Figures unchanged since') : __('Figures have changed since')];
        }
        $this->fill($summary, $rows);

        $this->sheet($book, __('Counts'), [__('What'), __('Programme'), __('Detail'), __('In the system'), __("School's figure"), __('Result'), __('Note')],
            $r['counts']->map(fn ($x) => [$x['group'], $x['programme'], $x['what'], $x['system'], $x['expected'], $state($x['state']), $x['note']]));

        $gpaHeads = [__('Matricule'), __('Name'), __('Programme'), __('Year'), __('Semester'), __('Printed'), __('Computed'), __('Difference'), __('Result'), __('Note')];
        $gpaRow = fn ($x) => [$x['matricule'], $x['name'], $x['programme'], $x['year'], $x['semester'], $x['printed'], $x['computed'], $x['difference'], $state($x['state']), $x['note']];
        $this->sheet($book, __('Semester GPA'), $gpaHeads, $r['gpa']->map($gpaRow));
        $this->sheet($book, __('CGPA'), $gpaHeads, $r['cgpa']->map($gpaRow));

        $this->sheet($book, __('GPA by year'), [__('Year'), __('Compared'), __('Differ'), __('Share %'), __('Average difference'), __('Pattern')],
            $r['years']->map(fn ($y) => [$y['year'], $y['compared'], $y['differ'], $y['share'], $y['average'],
                $y['cluster'] ? __('Most differ: the grading scale may have changed') : '']));

        $this->sheet($book, __('Courses to map'), [__('Matricule'), __('Name'), __('Programme'), __('Course'), __('Title'), __('Credits'), __('Best mark'), __('Failed in'), __('Result'), __('Note')],
            $r['courses']->map(fn ($x) => [$x['matricule'], $x['name'], $x['programme'], $x['code'], $x['title'], $x['credits'], $x['best'], $x['from'], $state($x['state']), $x['note']]));

        $this->sheet($book, __('Transcript sample'), [__('Matricule'), __('Name'), __('Programme'), __('Status'), __('Years'), __('CGPA'), __('Outcome'), __('Note'), __('Checked by'), __('On')],
            $r['sample']['rows']->map(fn ($x) => [$x['matricule'], $x['name'], $x['programme'], $x['status'], $x['years'], $x['cgpa'],
                $x['outcome'] === 'matches' ? __('Matches') : ($x['outcome'] === 'differs' ? __('Differs') : __('Not compared yet')),
                $x['note'], $x['checked_by'], optional($x['checked_at'])->format('d/m/Y')]));

        $book->setActiveSheetIndex(0);
        $path = tempnam(sys_get_temp_dir(), 'recon') . '.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return $path;
    }

    private function sheet(Spreadsheet $book, string $title, array $heads, $rows): void
    {
        $sheet = $book->createSheet()->setTitle(mb_substr($title, 0, 31));
        $this->fill($sheet, array_merge([$heads], collect($rows)->values()->all()));
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
    }

    private function fill(Worksheet $sheet, array $rows): void
    {
        $sheet->fromArray($rows, null, 'A1', true);
        foreach (range(1, max(1, count($rows[0] ?? [1]))) as $i) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
    }
}
