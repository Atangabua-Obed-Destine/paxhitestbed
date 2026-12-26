<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Performance') }}</title>
    {!! $letterheadStyles !!}
    <style>
        @page { margin: 12mm 13mm 14mm 13mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #1d2530; }
        .masthead { font-size: 13px; font-weight: bold; text-transform: uppercase; margin-bottom: 6px; }
        h1 { font-size: 16px; margin: 6px 0 2px; }
        h2 { font-size: 11.5px; margin: 14px 0 5px; padding-bottom: 2px; border-bottom: 1px solid #1d2530; page-break-after: avoid; }
        .lede, .note { color: #4a5563; margin: 0 0 7px; }
        .draft { border: 1px solid #a33; color: #a33; font-weight: bold; padding: 4px 7px; margin: 0 0 8px; }
        table.figures { border-collapse: collapse; width: 100%; margin: 0 0 9px; }
        .figures th, .figures td { border: .5px solid #b9c0ca; padding: 3px 5px; text-align: left; vertical-align: top; }
        thead { display: table-header-group; }
        .figures thead th { background: #e8ebef; font-size: 8px; }
        tr { page-break-inside: avoid; }
        .figures .n { text-align: right; white-space: nowrap; }
        .figures thead .n { white-space: normal; }
    </style>
</head>
<body>
@if(trim($letterhead) !== ''){!! $letterhead !!}@else<div class="masthead">{{ $institution }}</div>@endif
<h1>{{ $heading ?? __('Performance') }}</h1>
<p class="lede">{{ $of->scopeLine() }}. {{ __('Printed :when', ['when' => now()->format('d M Y H:i')]) }}</p>
@if($early ?? $of->marked()->contains(fn ($r) => $r->step < 4))<p class="draft">{{ __('Some of these results are not published yet. Only for the people who check them.') }}</p>@endif
@forelse($sections as $s)
<h2>{{ $s['title'] }}</h2>
@if($s['note'])<p class="note">{{ $s['note'] }}</p>@endif
<table class="figures">
    @if(array_filter($s['head']))<thead><tr>@foreach($s['head'] as $i => $h)<th @if(in_array($i, $s['right'], true)) class="n" @endif>{{ $h }}</th>@endforeach</tr></thead>@endif
    <tbody>@foreach($s['rows'] as $row)<tr>@foreach($row as $i => $v)<td @if(in_array($i, $s['right'], true)) class="n" @endif>{{ $v }}</td>@endforeach</tr>@endforeach</tbody>
</table>
@empty
<p>{{ __('No marks yet for these choices.') }}</p>
@endforelse
</body>
</html>
