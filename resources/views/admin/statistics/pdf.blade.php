<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('School statistics') }}</title>
    {!! $letterheadStyles !!}
    <style>
        @page { margin: 12mm 13mm 14mm 13mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1d2530; }
        .masthead { font-size: 13px; font-weight: bold; text-transform: uppercase; margin-bottom: 6px; }
        h1 { font-size: 16px; margin: 6px 0 2px; }
        h2 { font-size: 11.5px; margin: 16px 0 6px; padding-bottom: 2px; border-bottom: 1px solid #1d2530; }
        .lede, .note { color: #4a5563; margin: 0 0 8px; }
        table.figures { border-collapse: collapse; width: 100%; margin: 0 0 11px; }
        .figures th, .figures td { border: .5px solid #b9c0ca; padding: 3px 6px; text-align: left; }
        thead { display: table-header-group; }
        .figures thead th { background: #e8ebef; font-size: 8.5px; }
        tr { page-break-inside: avoid; }
        .figures .n { text-align: right; width: 12%; }
        .figures .total td { font-weight: bold; background: #f4f6f8; }
    </style>
</head>
<body>
@if(trim($letterhead) !== ''){!! $letterhead !!}@else<div class="masthead">{{ $institution }}</div>@endif
<h1>{{ __('School statistics') }}</h1>
<p class="lede">{{ $stats->scope() }}. {{ __('Printed :when', ['when' => now()->format('d M Y H:i')]) }}</p>

@php
    $sheet = function (string $title, $rows, ?array $total, bool $others) {
        $n = fn ($v) => '<td class="n">' . number_format($v) . '</td>';
        $h = '<table class="figures"><thead><tr><th>' . e($title) . '</th><th class="n">' . e(__('gender_male')) . '</th><th class="n">' . e(__('gender_female')) . '</th>'
            . ($others ? '<th class="n">' . e(__('Not filled in')) . '</th>' : '') . '<th class="n">' . e(__('Total')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr><td>' . e($r['label']) . '</td>' . $n($r['m']) . $n($r['f']) . ($others ? $n($r['u']) : '') . $n($r['total']) . '</tr>';
        }
        if ($total) {
            $h .= '<tr class="total"><td>' . e(__('Total')) . '</td>' . $n($total['m']) . $n($total['f']) . ($others ? $n($total['u']) : '') . $n($total['total']) . '</tr>';
        }

        return $h . '</tbody></table>';
    };
    $top = array_values(array_filter([
        $students ? ['label' => __('Students')] + $students : null,
        $staff ? ['label' => __('Staff, active today')] + $staff : null,
    ]));
@endphp
{!! $sheet(__('Students and staff'), $top, null, collect($top)->sum('u') > 0) !!}

@if($students && $students['total'])
<h2>{{ __('Students') }}</h2>
@foreach($studentTables as $table){!! $sheet($table['title'], $table['rows'], $students, $students['u'] > 0) !!}@endforeach
@if($years->count() > 1){!! $sheet(__('Each school year'), $years, null, $years->sum('u') > 0) !!}@endif
<p class="note">{{ __('Each student is counted once. Ages are on :day. Regions and religions spelled differently are counted together.', ['day' => $stats->on->format('d M Y')]) }}</p>
@endif

@if($staff && $staff['total'])
<h2>{{ __('Staff') }}</h2>
@foreach($staffTables as $table){!! $sheet($table['title'], $table['rows'], $staff, $staff['u'] > 0) !!}@endforeach
@endif
</body>
</html>
