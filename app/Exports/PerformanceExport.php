<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** The performance report as a workbook, one tab for each section. */
class PerformanceExport implements WithMultipleSheets
{
    public function __construct(private array $sections, private string $institution, private string $scope)
    {
    }

    /** "88.4%" and "+3.1" as figures, so the columns can be sorted and averaged; the % goes to the heading. */
    private function figures(array $s): array
    {
        foreach ($s['right'] as $i) {
            $cells = array_filter(array_column($s['rows'], $i), fn ($v) => $v !== '' && $v !== null);
            $percent = array_filter($cells, fn ($v) => str_ends_with((string) $v, '%'));
            if ($percent && count($percent) < count($cells)) {
                continue; // the summary: counts and percentages in one column
            }
            foreach ($s['rows'] as $r => $row) {
                $figure = rtrim((string) $row[$i], '%');
                $s['rows'][$r][$i] = is_numeric($figure) ? $figure + 0 : $row[$i];
            }
            $s['head'][$i] .= $percent ? ' (%)' : '';
        }

        return $s;
    }

    public function sheets(): array
    {
        return array_map(fn ($s) => new ReportSheet(
            $s['title'],
            array_values(array_filter([$this->institution, $s['title'], $this->scope . '. ' . __('Printed :when', ['when' => now()->format('d M Y H:i')]), $s['note']])),
            $s['head'], $s['rows'], [],
            // names and matricules are text, whatever they look like
            array_values(array_diff(array_keys($s['head']), $s['right'])),
        ), array_map([$this, 'figures'], $this->sections) ?: [['title' => __('Performance'), 'note' => __('No marks yet for these choices.'), 'head' => [], 'rows' => [], 'right' => []]]);
    }
}
