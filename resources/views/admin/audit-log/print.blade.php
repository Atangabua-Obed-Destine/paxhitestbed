<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Audit trail') }}</title>
<style>
    @page { size: A4 landscape; margin: 12mm; }
    * { box-sizing: border-box; }
    body { margin: 0; padding: 16px; font: 10.5px/1.4 Arial, Helvetica, sans-serif; color: #111; background: #fff; }
    h1 { margin: 10px 0 2px; font-size: 18px; }
    .sub { margin: 0 0 10px; color: #444; }
    table.list { width: 100%; border-collapse: collapse; }
    table.list thead { display: table-header-group; }
    table.list tr { break-inside: avoid; }
    table.list th, table.list td { border: 1px solid #b9c0ca; padding: 4px 6px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
    table.list th { background: #eef1f5; }
    small, .au-brief, .au-subj { display: block; }
    small { color: #555; font-size: 9.5px; }
    .look { font-weight: bold; }
    .bar { display: flex; gap: 8px; margin-bottom: 12px; }
    .bar button, .bar a { padding: 9px 16px; border: 1px solid #1f5fa8; border-radius: 6px; background: #1f5fa8; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; }
    .bar a { background: #fff; color: #1f5fa8; }
    .sign { display: flex; gap: 60px; margin-top: 34px; break-inside: avoid; }
    .sign div { flex: 1; border-top: 1px solid #111; padding-top: 4px; }
    @media print { .bar { display: none; } body { padding: 0; } }
</style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.print()">{{ __('Print') }}</button><a href="{{ route('admin.audit-log.index', $search->link()) }}">{{ __('Back') }}</a></div>
{!! $letterhead !!}
<h1>{{ __('Audit trail') }}</h1>
<p class="sub">{{ ucfirst($filters->implode(', ')) }}. {{ trans_choice('{0} No actions|{1} 1 action|[2,*] :count actions', $rows->count(), ['count' => number_format($rows->count())]) }}.
    {{ __('Printed on :date by :who.', ['date' => now()->format('d M Y H:i'), 'who' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name)]) }}
    @if($cut)<b>{{ __('Only the newest :n are on this list. Choose a shorter time, or take the Excel file.', ['n' => number_format($most)]) }}</b>@endif</p>
<table class="list">
    <thead><tr><th style="width:9%">{{ __('Date and time') }}</th><th style="width:15%">{{ __('Done by') }}</th><th>{{ __('What was done') }}</th><th style="width:15%">{{ __('Worth a look') }}</th><th style="width:10%">{{ __('From') }}</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        @php $who = $say->who($row); @endphp
        <tr>
            <td>{{ $row->created_at->format('d M Y') }}<small>{{ $row->created_at->format('H:i:s') }}, #{{ $row->id }}</small></td>
            <td>{{ $who['name'] }}<small>{{ $who['as'] ?: $who['kind'] }}</small></td>
            <td><b>{{ $say->headline($row) }}</b>@include('admin.audit-log._said')</td>
            <td>@foreach(array_filter(explode(',', (string) $row->flags)) as $f)<span class="look">{{ __(\App\Services\Audit\Catalogue::FLAGS[$f] ?? $f) }}</span>{{ $loop->last ? '' : '; ' }}@endforeach
                @if($row->outcome === 'stopped'){{ __('Not done') }}@endif</td>
            <td>{{ $row->user_agent === 'Symfony' ? '' : $row->ip_address }}<small>{{ \App\Services\Audit\Narrator::device($row->user_agent) }}</small></td>
        </tr>
    @empty
        <tr><td colspan="5">{{ __('Nothing fits.') }}</td></tr>
    @endforelse
    </tbody>
</table>
<div class="sign"><div>{{ __('Checked by (name and signature)') }}</div><div>{{ __('Date') }}</div></div>
</body>
</html>
