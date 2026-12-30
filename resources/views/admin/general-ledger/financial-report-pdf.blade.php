@extends('admin.accounting.reports.pdf.layout')

@section('title', __('Financial report'))
@section('report_title', __('Financial report') . ' ' . $year->name)

@php
    $fmt = fn ($v) => format_amount($v, true);
    $day = fn ($v) => \Carbon\Carbon::parse($v)->format('d/m/Y');
    $two = (bool) $previous;
    $nowHead = $day($from) . ' – ' . $day($to);
    $beforeHead = $two ? $day($prevFrom) . ' – ' . $day($prevTo) : '';
    $actif = ['fixedAssets' => __('Fixed assets') . ' (Actif immobilisé)', 'inventory' => __('Inventory') . ' (Stocks)',
        'receivables' => __('Receivables') . ' (Créances)', 'cashAndBanks' => __('Cash and banks') . ' (Trésorerie-Actif)'];
    $passif = ['financialDebts' => __('Borrowings and provisions') . ' (Dettes financières)',
        'payables' => __('Payables') . ' (Passif circulant)', 'treasuryLiabilities' => __('Bank overdrafts') . ' (Trésorerie-Passif)'];
    // Every account on either date, so one that has gone to zero still shows.
    $both = fn ($key) => $sheet[$key]->concat($two ? $sheetBefore[$key] : collect())->unique('id')->sortBy('account_code');
    $on = fn ($side, $key, $id) => optional($side[$key]->firstWhere('id', $id))->balance ?? 0;
@endphp

@section('content')
<style>
    body { font-size: 10px; }
    th, td { padding: 4px 7px; }
    tr { page-break-inside: avoid; }
    .section-title { margin-top: 0; }
    .part { page-break-before: always; }
    .num { text-align: right; white-space: nowrap; width: 105px; }
    .in { padding-left: 16px; }
    .report-header { margin-bottom: 8px; padding-bottom: 6px; }
    .report-title { margin: 2px 0 4px; }
    .notes td { padding: 3px 6px; font-size: 9px; line-height: 1.25; }
    .sign td { border: none; height: 60px; vertical-align: top; width: 33%; background: #fff; }
    h4 { font-size: 11px; margin: 12px 0 5px; }
</style>

<p class="text-center" style="margin-bottom: 8px;">
    <strong>{{ __('Period') }}:</strong> {{ $nowHead }}@if($interim) &middot; <strong>{{ __('Interim, the year is not finished') }}</strong>@endif
</p>

{{-- 1. The figures on one page, and what to know before reading them. --}}
<div class="section-title">1. {{ __('Summary') }}</div>
<table>
    <thead><tr><th>{{ __('In FCFA') }}</th><th class="num">{{ $nowHead }}</th>@if($two)<th class="num">{{ $beforeHead }}</th>@endif</tr></thead>
    <tbody>
        <tr><td>{{ __('Income') }}</td><td class="num">{{ $fmt($income['totalRevenue']) }}</td>@if($two)<td class="num">{{ $fmt($incomeBefore['totalRevenue']) }}</td>@endif</tr>
        <tr><td>{{ __('Expenditure') }}</td><td class="num">{{ $fmt($income['totalExpenses']) }}</td>@if($two)<td class="num">{{ $fmt($incomeBefore['totalExpenses']) }}</td>@endif</tr>
        <tr class="totals-row"><td>{{ __('Surplus or (deficit)') }}</td><td class="num">{{ $fmt($income['net']) }}</td>@if($two)<td class="num">{{ $fmt($incomeBefore['net']) }}</td>@endif</tr>
        <tr><td>{{ __('Total assets at the end') }}</td><td class="num">{{ $fmt($sheet['totalAssets']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['totalAssets']) }}</td>@endif</tr>
        <tr><td>{{ __('Of which cash and banks') }}</td><td class="num">{{ $fmt($sheet['cashAndBanks']->sum('balance')) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['cashAndBanks']->sum('balance')) }}</td>@endif</tr>
        <tr><td>{{ __('Debts at the end') }}</td><td class="num">{{ $fmt($sheet['totalLiabilities'] - $sheet['totalEquity']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['totalLiabilities'] - $sheetBefore['totalEquity']) }}</td>@endif</tr>
    </tbody>
</table>

<h4 style="margin-top: 0;">{{ __('Notes to read with these figures') }}</h4>
<table class="notes" style="margin-bottom: 10px;">
    <tbody>
        @foreach($notes as $i => $note)
        <tr><td style="width: 120px;"><strong>{{ $i + 1 }}. {{ $note['title'] }}</strong></td><td>{{ $note['text'] }}</td></tr>
        @endforeach
    </tbody>
</table>

<table class="sign" style="margin: 0;">
    <tr>
        <td><strong>{{ __('Prepared by') }}</strong><br>{{ __('Name, signature and date') }}</td>
        <td><strong>{{ __('Finance Director') }}</strong><br>{{ __('Name, signature and date') }}</td>
        <td><strong>{{ __('Head of the institution') }}</strong><br>{{ __('Name, signature and stamp') }}</td>
    </tr>
</table>

{{-- 2 --}}
<div class="part section-title">2. {{ __('Income statement') }} (Compte de résultat)</div>
<table>
    <thead><tr><th>{{ __('In FCFA') }}</th><th class="num">{{ $nowHead }}</th>@if($two)<th class="num">{{ $beforeHead }}</th>@endif</tr></thead>
    <tbody>
        @foreach([['revenue', __('Income') . ' (Produits)', 'totalRevenue', __('Total income')], ['expenses', __('Expenditure') . ' (Charges)', 'totalExpenses', __('Total expenditure')], ['other', __('Other results') . ' (HAO)', 'totalOther', __('Total other results')]] as [$part, $head, $sum, $sumLabel])
        @continue($part === 'other' && $incomeLines[$part]->isEmpty())
        <tr class="font-bold"><td colspan="{{ $two ? 3 : 2 }}">{{ $head }}</td></tr>
        @forelse($incomeLines[$part] as $l)
        <tr><td class="in">{{ $l->code }} - {{ $l->name }}</td><td class="num">{{ $fmt($l->now) }}</td>@if($two)<td class="num">{{ $fmt($l->before) }}</td>@endif</tr>
        @empty
        <tr><td class="in" colspan="{{ $two ? 3 : 2 }}">{{ __('Nothing recorded') }}</td></tr>
        @endforelse
        <tr class="totals-row"><td>{{ $sumLabel }}</td><td class="num">{{ $fmt($income[$sum]) }}</td>@if($two)<td class="num">{{ $fmt($incomeBefore[$sum]) }}</td>@endif</tr>
        @endforeach
        <tr class="totals-row"><td>{{ __('Surplus or (deficit)') }} (Résultat net)</td><td class="num">{{ $fmt($income['net']) }}</td>@if($two)<td class="num">{{ $fmt($incomeBefore['net']) }}</td>@endif</tr>
    </tbody>
</table>

{{-- 3 --}}
<div class="part section-title">3. {{ __('Balance sheet') }} (Bilan)</div>
<table>
    <thead><tr><th>{{ __('What the school owns') }} (Actif)</th><th class="num">{{ $day($to) }}</th>@if($two)<th class="num">{{ $day($prevTo) }}</th>@endif</tr></thead>
    <tbody>
        @foreach($actif as $key => $label)
        <tr class="font-bold"><td>{{ $label }}</td><td class="num">{{ $fmt($sheet[$key]->sum('balance')) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore[$key]->sum('balance')) }}</td>@endif</tr>
        @foreach($both($key) as $l)
        <tr><td class="in">{{ $l->account_code }} - {{ $l->account_name }}</td><td class="num">{{ $fmt($on($sheet, $key, $l->id)) }}</td>@if($two)<td class="num">{{ $fmt($on($sheetBefore, $key, $l->id)) }}</td>@endif</tr>
        @endforeach
        @endforeach
        <tr class="totals-row"><td>{{ __('Total assets') }}</td><td class="num">{{ $fmt($sheet['totalAssets']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['totalAssets']) }}</td>@endif</tr>
    </tbody>
</table>
<table>
    <thead><tr><th>{{ __('Where the money came from') }} (Passif)</th><th class="num">{{ $day($to) }}</th>@if($two)<th class="num">{{ $day($prevTo) }}</th>@endif</tr></thead>
    <tbody>
        <tr class="font-bold"><td>{{ __('Equity') }} (Capitaux propres)</td><td class="num">{{ $fmt($sheet['totalEquity']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['totalEquity']) }}</td>@endif</tr>
        @foreach($both('equity') as $l)
        <tr><td class="in">{{ $l->account_code }} - {{ $l->account_name }}</td><td class="num">{{ $fmt($on($sheet, 'equity', $l->id)) }}</td>@if($two)<td class="num">{{ $fmt($on($sheetBefore, 'equity', $l->id)) }}</td>@endif</tr>
        @endforeach
        <tr><td class="in">{{ __('Results of earlier years') }} (Report à nouveau)</td><td class="num">{{ $fmt($sheet['priorResult']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['priorResult']) }}</td>@endif</tr>
        <tr><td class="in">{{ __('Result of the year') }} (Résultat net)</td><td class="num">{{ $fmt($sheet['yearResult']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['yearResult']) }}</td>@endif</tr>
        @foreach($passif as $key => $label)
        <tr class="font-bold"><td>{{ $label }}</td><td class="num">{{ $fmt($sheet[$key]->sum('balance')) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore[$key]->sum('balance')) }}</td>@endif</tr>
        @foreach($both($key) as $l)
        <tr><td class="in">{{ $l->account_code }} - {{ $l->account_name }}</td><td class="num">{{ $fmt($on($sheet, $key, $l->id)) }}</td>@if($two)<td class="num">{{ $fmt($on($sheetBefore, $key, $l->id)) }}</td>@endif</tr>
        @endforeach
        @endforeach
        <tr class="totals-row"><td>{{ __('Total equity and liabilities') }}</td><td class="num">{{ $fmt($sheet['totalLiabilities']) }}</td>@if($two)<td class="num">{{ $fmt($sheetBefore['totalLiabilities']) }}</td>@endif</tr>
    </tbody>
</table>
@if(abs($sheet['difference']) > 0.01)
<p class="text-danger">{{ __('The two sides differ by') }} {{ $fmt(abs($sheet['difference'])) }} FCFA.</p>
@endif

{{-- 4 --}}
<div class="part section-title">4. {{ __('Cash flow statement') }} (Flux de trésorerie)</div>
<table>
    <thead><tr><th>{{ $nowHead }}</th><th class="num">FCFA</th></tr></thead>
    <tbody>
        <tr class="font-bold"><td>{{ __('Cash at the start') }}</td><td class="num">{{ $fmt($cash['beginning_cash_balance']) }}</td></tr>
        @if(abs($cash['opening_entries_cash']) >= 0.01)<tr><td>&nbsp;&nbsp;{{ __('Of which entered as opening balances') }}</td><td class="num">{{ $fmt($cash['opening_entries_cash']) }}</td></tr>@endif
        @foreach(['operating_activities', 'investing_activities', 'financing_activities'] as $part)
        <tr class="font-bold"><td colspan="2">{{ $cash[$part]['title'] }}</td></tr>
        @forelse($cash[$part]['items'] as $item)
        <tr><td class="in">{{ $item['description'] }}</td><td class="num">{{ $fmt($item['amount']) }}</td></tr>
        @empty
        <tr><td class="in">{{ __('Nothing recorded') }}</td><td class="num">{{ $fmt(0) }}</td></tr>
        @endforelse
        <tr class="totals-row"><td>{{ __('Subtotal') }}</td><td class="num">{{ $fmt($cash[$part]['total']) }}</td></tr>
        @endforeach
        <tr class="totals-row"><td>{{ __('Cash at the end') }}</td><td class="num">{{ $fmt($cash['ending_cash_balance']) }}</td></tr>
    </tbody>
</table>

<h4>{{ __('Income and expenditure month by month') }}</h4>
<table>
    <thead><tr><th>{{ __('Month') }}</th><th class="num">{{ __('Income') }}</th><th class="num">{{ __('Expenditure') }}</th><th class="num">{{ __('Difference') }}</th></tr></thead>
    <tbody>
        @foreach($months as $m)
        <tr><td>{{ $m->label }}</td><td class="num">{{ $fmt($m->income) }}</td><td class="num">{{ $fmt($m->expenses) }}</td><td class="num">{{ $fmt($m->income - $m->expenses) }}</td></tr>
        @endforeach
        <tr class="totals-row"><td>{{ __('Total') }}</td><td class="num">{{ $fmt(collect($months)->sum('income')) }}</td><td class="num">{{ $fmt(collect($months)->sum('expenses')) }}</td><td class="num">{{ $fmt(collect($months)->sum('income') - collect($months)->sum('expenses')) }}</td></tr>
    </tbody>
</table>

{{-- 5 --}}
<div class="part section-title">5. {{ __('Where the money came from and what it was spent on') }}</div>
@foreach([['7', __('Income'), $income['totalRevenue']], ['6', __('Expenditure'), $income['totalExpenses']]] as [$class, $head, $sum])
<h4>{{ $head }}, {{ $nowHead }}</h4>
<table>
    <thead><tr><th>{{ __('Recorded as') }}</th><th>{{ __('Account') }}</th><th class="num">FCFA</th><th class="num" style="width: 45px;">%</th></tr></thead>
    <tbody>
        @foreach($sources->filter(fn ($s) => $s->code[0] === $class) as $s)
        <tr><td>{{ $s->label }}</td><td>{{ $s->code }} - {{ $s->name }}</td><td class="num">{{ $fmt($s->amount) }}</td><td class="num" style="width: 45px;">{{ $sum > 0 ? number_format($s->amount / $sum * 100, 1) : '' }}</td></tr>
        @endforeach
        <tr class="totals-row"><td colspan="2">{{ __('Total') }}</td><td class="num">{{ $fmt($sum) }}</td><td class="num" style="width: 45px;"></td></tr>
    </tbody>
</table>
@endforeach

{{-- 6 --}}
<div class="part section-title">6. {{ __('Equipment and other assets bought') }}</div>
<table>
    <thead><tr><th style="width: 70px;">{{ __('Date') }}</th><th>{{ __('What') }}</th><th class="num">FCFA</th></tr></thead>
    <tbody>
        @forelse($assets as $a)
        <tr><td>{{ $day($a->date) }}</td><td>{{ $a->what }}</td><td class="num">{{ $fmt($a->amount) }}</td></tr>
        @empty
        <tr><td colspan="3">{{ __('Nothing recorded') }}</td></tr>
        @endforelse
        <tr class="totals-row"><td colspan="2">{{ __('Total at cost') }}</td><td class="num">{{ $fmt($assets->sum('amount')) }}</td></tr>
    </tbody>
</table>

{{-- 7 --}}
<div class="part section-title">7. {{ __('Trial balance') }} (Balance de vérification)</div>
<table>
    <thead><tr><th>{{ __('Account') }}</th><th class="num" style="width: 80px;">{{ __('Before') }}</th><th class="num" style="width: 80px;">{{ __('Debit') }}</th><th class="num" style="width: 80px;">{{ __('Credit') }}</th><th class="num" style="width: 80px;">{{ __('Balance') }}</th></tr></thead>
    <tbody>
        @foreach($trial as $a)
        <tr><td>{{ $a->account_code }} - {{ $a->account_name }}</td><td class="num" style="width: 80px;">{{ $fmt($a->opening) }}</td><td class="num" style="width: 80px;">{{ $fmt($a->debit) }}</td><td class="num" style="width: 80px;">{{ $fmt($a->credit) }}</td><td class="num" style="width: 80px;">{{ $fmt($a->closing) }}</td></tr>
        @endforeach
        <tr class="totals-row"><td>{{ __('Total') }}</td><td class="num" style="width: 80px;">{{ $fmt($trial->sum('opening')) }}</td><td class="num" style="width: 80px;">{{ $fmt($trial->sum('debit')) }}</td><td class="num" style="width: 80px;">{{ $fmt($trial->sum('credit')) }}</td><td class="num" style="width: 80px;">{{ $fmt($trial->sum('closing')) }}</td></tr>
    </tbody>
</table>
<p style="font-size: 8px;">{{ __('Balances are debit less credit; brackets show a credit balance.') }}</p>
@endsection
