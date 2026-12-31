<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<style>
    @page { size: A4; margin: 14mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 10pt; color: #182b49; background: #eef1f6; }
    .bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; background: #fff; border-bottom: 1px solid #e3e7ee; }
    .bar p { margin: 0; color: #5f6f86; font-size: 14px; }
    .bar button { min-height: 40px; padding: 8px 18px; border: 0; border-radius: 8px; background: #1f5fa8; color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; }
    .page { max-width: 190mm; margin: 14px auto; padding: 12mm; background: #fff; }
    h1 { margin: 0; font-size: 17pt; } .sub { margin: 2mm 0 5mm; color: #334155; }
    .counts { margin: 0 0 5mm; }
    .wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 0.3mm solid #9fb0c8; padding: 1.6mm 2mm; text-align: left; vertical-align: top; }
    th { background: #f1f4f9; font-size: 9pt; } tr { break-inside: avoid; } thead { display: table-header-group; }
    .tick { width: 14mm; }
    .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 14mm; margin-top: 14mm; break-inside: avoid; }
    .sign div { border-top: 0.3mm solid #182b49; padding-top: 2mm; font-size: 9pt; }
    @media print { body { background: #fff; } .bar { display: none; } .page { margin: 0; padding: 0; max-width: none; } }
</style>
</head>
<body>
<div class="bar"><p>{{ __('Take it along the shelves, write what you see, then type the numbers in the system.') }}</p><span><button type="button" style="background:#fff;color:#1f5fa8" onclick="history.length > 1 ? history.back() : close()">{{ __('Back') }}</button> <button type="button" onclick="window.print()">{{ __('Print') }}</button></span></div>
<div class="page">
    <h1>{{ $title }}</h1>
    <p class="sub">{{ config('app.name') }} · {{ __('Date') }}: ....................</p>
    <div class="wrap"><table>
        <thead><tr><th>{{ __('Supply') }}</th><th>{{ __('Counted in') }}</th><th>{{ __('Expiry date') }}</th><th style="width:28mm">{{ __('How many you see') }}</th><th style="width:45mm">{{ __('Remark') }}</th></tr></thead>
        <tbody>@foreach($lines as $l)<tr><td><b>{{ $l->supply->name }}</b></td><td>{{ $l->supply->unit }}</td><td>{{ \App\Models\Supply\Stock::lotDate($l->lot) }}</td><td></td><td></td></tr>@endforeach
        @for($i = 0; $i < 6; $i++)<tr><td>&nbsp;</td><td></td><td></td><td></td><td></td></tr>@endfor</tbody>
    </table></div>
    <div class="sign"><div>{{ __('Counted by: name, signature, date') }}</div><div>{{ __('Seen by: name, signature, date') }}</div></div>
</div>
</body>
</html>
