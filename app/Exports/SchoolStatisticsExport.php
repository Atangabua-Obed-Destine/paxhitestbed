<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** The school statistics as a workbook: a summary, then one tab for each table. */
class SchoolStatisticsExport implements WithMultipleSheets
{
    public function __construct(private array $data, private string $institution)
    {
    }

    public function sheets(): array
    {
        $d = $this->data;
        $summary = [];
        foreach (['students' => __('Students'), 'staff' => __('Staff, active today')] as $k => $label) {
            if ($d[$k]) {
                $summary[] = $this->line($label, $d[$k]);
            }
        }
        foreach ($d['checks'] as $check) {
            $summary[] = [$check['label'], '', '', '', $check['count']];
        }

        $sheets = [$this->sheet(__('Summary'), __('School statistics'), '', $summary)];
        foreach ($d['studentTables'] as $table) {
            $sheets[] = $this->table(__('Students'), $table, $d['students']);
        }
        if ($d['years']->count() > 1) {
            $sheets[] = $this->sheet(__('Students - School years'), __('Students each school year'), __('School year'), $d['years']->map(fn ($y) => $this->line($y['label'], $y))->all());
        }
        foreach ($d['staffTables'] as $table) {
            $sheets[] = $this->table(__('Staff'), $table, $d['staff'], __('Staff as they are today'));
        }

        return $sheets;
    }

    private function table(string $who, array $table, array $total, ?string $scope = null): ReportSheet
    {
        $rows = $table['rows']->map(fn ($r) => $this->line($r['label'], $r))->all();
        $rows[] = $this->line(__('Total'), $total);

        return $this->sheet($who . ' - ' . $table['title'], $who . ': ' . $table['title'], $table['title'], $rows, [count($rows) - 1], $scope);
    }

    private function line(string $label, array $r): array
    {
        return [$label, $r['m'], $r['f'], $r['u'], $r['total']];
    }

    private function sheet(string $name, string $heading, string $first, array $rows, array $bold = [], ?string $scope = null): ReportSheet
    {
        return new ReportSheet(
            $name,
            [$this->institution, $heading, ($scope ?? $this->data['stats']->scope()) . '. ' . __('Printed :when', ['when' => now()->format('d M Y H:i')])],
            [$first, __('gender_male'), __('gender_female'), __('Other or not filled in'), __('Total')],
            $rows,
            $bold
        );
    }
}
