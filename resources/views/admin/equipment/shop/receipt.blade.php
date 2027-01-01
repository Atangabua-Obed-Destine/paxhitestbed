<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<style>
    @page { margin: 6mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 13px; color: #111; background: #eef1f6; }
    .bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; background: #fff; border-bottom: 1px solid #e3e7ee; }
    .bar p { margin: 0; color: #0f7a3d; font-size: 16px; font-weight: 700; } .bar span { display: flex; flex-wrap: wrap; gap: 8px; }
    .bar a, .bar button { display: inline-flex; align-items: center; min-height: 44px; padding: 8px 18px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: #182b49; font: 700 15px Arial, sans-serif; text-decoration: none; cursor: pointer; }
    .bar .go { background: #1f5fa8; border-color: #1f5fa8; color: #fff; }
    .slip { width: 76mm; max-width: calc(100% - 20px); margin: 16px auto; padding: 5mm 4mm; background: #fff; }
    h1 { margin: 0; font-size: 15px; text-align: center; } .mid { margin: 2px 0 8px; text-align: center; }
    table { width: 100%; border-collapse: collapse; } td { padding: 3px 0; vertical-align: top; overflow-wrap: anywhere; } td:last-child { text-align: right; white-space: nowrap; padding-left: 8px; } td[colspan] { padding-left: 0 !important; }
    .rule td { border-top: 1px dashed #111; padding-top: 6px; } .tot td { font-size: 17px; font-weight: 700; } small { display: block; }
    @media print { body { background: #fff; } .bar { display: none; } .slip { margin: 0; padding: 0; } }
</style>
</head>
<body>
<div class="bar"><p>{{ request('new') ? ($sale->change() > 0 ? __('Sold. Change to give: :n FCFA', ['n' => number_format($sale->change())]) : ($sale->lines->first()?->sheet_id ? __('Money taken.') : __('Sold.'))) : '' }}</p><span>
    <button type="button" class="{{ request('new') ? '' : 'go' }}" onclick="window.print()">{{ __('Print') }}</button>
    @if($sheetId = $sale->lines->first()?->sheet_id)<a class="{{ request('new') ? 'go' : '' }}" href="{{ route('admin.equipment.shop.given.show', $sheetId) }}">{{ __('Back to the sheet') }}</a>@elseif(request('new'))<a class="go" href="{{ route('admin.equipment.shop.sell') }}">{{ __('Next buyer') }}</a>@else<a href="{{ route('admin.equipment.shop.sales.show', $sale->id) }}">{{ __('Back') }}</a>@endif</span></div>
<div class="slip">
    <h1>{{ $school->title ?? config('app.name') }}</h1>
    <p class="mid">{{ __('School shop') }}@if(!empty($school->phone))<br>{{ $school->phone }}@endif</p>
    <table>
        <tr><td>{{ __('Receipt') }}</td><td><b>{{ $sale->number }}</b></td></tr>
        <tr><td>{{ __('Date') }}</td><td>{{ $sale->created_at->format('d/m/Y H:i') }}</td></tr>
        @if($sale->buyer_name)<tr><td colspan="2" style="text-align:left;white-space:normal">{{ __('Buyer') }}: <b>{{ $sale->buyer_name }}</b></td></tr>@endif
        @foreach($sale->lines as $l)
        @php $ex = $sale->returns->firstWhere('new_line_id', $l->id); @endphp
        <tr @class(['rule' => $loop->first])><td>{{ $l->quantity }} × {{ $l->name }}@if($l->price && $l->quantity > 1)<small>{{ __(':n each', ['n' => number_format($l->price)]) }}</small>@endif @if($ex)<small>{{ __('Exchanged on :d for :a', ['d' => $ex->created_at->format('d/m/Y'), 'a' => $ex->line?->name]) }}</small>@endif</td><td>{{ $ex ? '-' : number_format($l->quantity * $l->price) }}</td></tr>
        @endforeach
        <tr class="rule tot"><td>{{ __('Total') }}</td><td>{{ number_format($sale->total) }} FCFA</td></tr>
        <tr><td>{{ __('Paid by') }}</td><td>{{ $sale->methodLabel() }}</td></tr>
        @if($sale->reference)<tr><td colspan="2" style="text-align:left">{{ __('Transaction') }}: {{ $sale->reference }}</td></tr>@endif
        @if($sale->given)<tr><td>{{ __('Given') }}</td><td>{{ number_format($sale->given) }}</td></tr><tr><td>{{ __('Change') }}</td><td>{{ number_format($sale->change()) }}</td></tr>@endif
        @foreach($sale->returns->where('amount', '>', 0) as $b)<tr @class(['rule' => $loop->first])><td>{{ __('Paid back on :d', ['d' => $b->created_at->format('d/m/Y')]) }}<small>{{ $b->quantity }} × {{ $b->line?->name }}</small></td><td>-{{ number_format($b->amount) }}</td></tr>@endforeach
        <tr class="rule"><td colspan="2" style="text-align:center;white-space:normal">{{ __($sale->lines->first()?->sheet_id ? 'Received by :name' : 'Sold by :name', ['name' => $sale->seller?->name]) }}@if($note)<br>{{ $note }}@endif</td></tr>
    </table>
</div>
</body>
</html>
