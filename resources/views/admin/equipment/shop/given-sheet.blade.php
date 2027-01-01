<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<style>
    @page { size: A4; margin: 14mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.45; color: #111; background: #eef1f6; }
    .bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; background: #fff; border-bottom: 1px solid #e3e7ee; } .bar p { margin: 0; color: #0f7a3d; font-size: 16px; font-weight: 700; } .bar span { display: flex; flex-wrap: wrap; gap: 8px; }
    .bar a, .bar button { display: inline-flex; align-items: center; min-height: 44px; padding: 8px 18px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: #182b49; font: 700 15px Arial, sans-serif; text-decoration: none; cursor: pointer; } .bar .go { background: #1f5fa8; border-color: #1f5fa8; color: #fff; }
    .page { width: 190mm; max-width: calc(100% - 20px); margin: 16px auto; padding: 12mm; background: #fff; } @media (max-width: 600px) { .page { padding: 16px; } }
    h1 { margin: 0; font-size: 19px; } h2 { margin: 2px 0 14px; font-size: 16px; font-weight: 400; } .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 8px 20px; margin-bottom: 16px; } .facts small { display: block; color: #555; font-size: 12px; }
    .wrap { overflow-x: auto; } table { width: 100%; border-collapse: collapse; } th, td { padding: 7px 8px; border: 1px solid #999; text-align: left; } th { font-size: 12.5px; background: #f3f5f8; } .n { text-align: right; white-space: nowrap; } .blank { width: 16%; }
    .terms { margin: 14px 0 0; } .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-top: 26px; } .sign div { padding-top: 44px; border-bottom: 1px solid #111; } .sign p { margin: 4px 0 0; font-size: 12.5px; }
    @media print { body { background: #fff; } .bar { display: none; } .page { width: auto; max-width: none; margin: 0; padding: 0; } tr { break-inside: avoid; } .sign { break-inside: avoid; } }
</style>
</head>
<body>
<div class="bar"><p>{{ request('new') ? __('Saved. Print it, and both sign.') : '' }}</p><span><button type="button" class="go" onclick="window.print()">{{ __('Print') }}</button><a href="{{ route('admin.equipment.shop.given.show', $sheet->id) }}">{{ __('Open the sheet') }}</a>@if(request('new'))<a href="{{ route('admin.equipment.shop.given.create', ['event' => $sheet->event_id]) }}">{{ __('Next person') }}</a>@endif</span></div>
<div class="page">
    <h1>{{ $school->title ?? config('app.name') }}</h1><h2>{{ __('Items given out to sell') }}, {{ $sheet->number() }}</h2>
    <div class="facts"><div><small>{{ __('Taken by') }}</small><b>{{ $sheet->holder() }}</b>{{ $sheet->holder_phone ? ', ' . $sheet->holder_phone : '' }}</div><div><small>{{ __('Event') }}</small><b>{{ $sheet->event?->name }}</b>, {{ $sheet->event?->held_on->format('d/m/Y') }}</div>
        <div><small>{{ __('Given on') }}</small>{{ $sheet->created_at->format('d/m/Y H:i') }}</div><div><small>{{ __('Bring back by') }}</small><b>{{ $sheet->due_on->format('d/m/Y') }}</b></div></div>
    <div class="wrap"><table><thead><tr><th>{{ __('Item') }}</th><th class="n">{{ __('Price') }}</th><th class="n">{{ __('Taken') }}</th><th class="n">{{ __('Amount') }}</th><th class="blank">{{ __('Brought back') }}</th><th class="blank">{{ __('Sold') }}</th></tr></thead>
        <tbody>@foreach($sheet->lines as $l)<tr><td>{{ $l->name }}</td><td class="n">{{ number_format($l->price) }}</td><td class="n">{{ $l->given }}</td><td class="n">{{ number_format($l->given * $l->price) }}</td><td></td><td></td></tr>@endforeach
        <tr><td colspan="3"><b>{{ __('Total') }}</b></td><td class="n"><b>{{ number_format($sheet->given()) }} FCFA</b></td><td></td><td></td></tr></tbody></table></div>
    @if($sheet->note)<p class="terms">{{ $sheet->note }}</p>@endif
    <p class="terms">{{ __('I counted these items and received them. I will bring back what is not sold, and the full price of everything else, by the day written above. I ask for a receipt for the money I hand in.') }}</p>
    <div class="sign"><div></div><div></div></div><div class="sign" style="margin-top:0"><p>{{ __('Signature of :name', ['name' => $sheet->holder()]) }}</p><p>{{ __('Given by :name', ['name' => $sheet->giver?->name]) }}</p></div>
</div>
</body>
</html>
