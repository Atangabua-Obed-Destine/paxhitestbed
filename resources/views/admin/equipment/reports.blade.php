@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('For the yearly report, and to decide what to buy or repair.') }}</p></div>
        <div class="eq-head-side"><button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" onclick="window.print()"><i class="fas fa-print"></i> {{ __('Print') }}</button></div></div>
    @include('admin.equipment._guide', ['topic' => 'reports'])
    <style>
        .rp-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; } .rp-tabs a[aria-current] { background: var(--eq-ink); border-color: var(--eq-ink); color: #fff !important; }
        .eq-table tfoot td { font-weight: 700; color: var(--eq-ink); background: var(--eq-tint); }
        @media print { .eq-help, .rp-tabs, .eq-filters, .eq-head-side, .rp-x, .pcoded-navbar, .pcoded-header { display: none !important; } .pcoded-main-container { margin: 0 !important; } .eq-card { border: 0; } .eq-table tr { break-inside: avoid; } }
    </style>
    <nav class="rp-tabs" aria-label="{{ __('Reports') }}">@foreach($tabs as $k => $t)<a class="eq-btn eq-btn-ghost eq-btn-sm" @if($k === $what) aria-current="page" @endif href="{{ route('admin.equipment.reports', ['what' => $k, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">{{ $t }}</a>@endforeach</nav>
    @if($what !== 'property')
    <form method="get" class="eq-filters"><input type="hidden" name="what" value="{{ $what }}">
        <label class="eq-inline" style="margin:0">{{ __('From') }} <input class="eq-input" style="flex:none" type="date" name="from" value="{{ $from->toDateString() }}"></label>
        <label class="eq-inline" style="margin:0">{{ __('to') }} <input class="eq-input" style="flex:none" type="date" name="to" value="{{ $to->toDateString() }}"></label>
        <button class="eq-btn eq-btn-ghost eq-btn-sm" style="min-height:38px" type="submit">{{ __('Show') }}</button></form>
    @error('to')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
    @endif
    @foreach($tables as $n => $t)
    @php $num = fn ($v) => is_int($v) ? number_format($v) : (is_float($v) ? \App\Models\Supply\Supply::number($v) : $v); @endphp
    <div class="eq-section" @if($loop->first) style="margin-top:0" @endif>
        <div class="eq-inline" style="justify-content:space-between;margin-bottom:8px"><h5 style="margin:0">{{ $t['title'] }}</h5>@if($t['rows'])<a class="eq-btn eq-btn-ghost eq-btn-sm rp-x" href="{{ route('admin.equipment.reports', ['what' => $what, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'file' => $n]) }}"><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a>@endif</div>
        @if($t['note'])<p class="eq-hint" style="margin:0 0 8px">{{ $t['note'] }}</p>@endif
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr>@foreach($t['head'] as $c => $h)<th class="{{ $t['rows'] && !is_string($t['rows'][0][$c]) && $t['rows'][0][$c] !== null ? 'eq-num' : '' }}">{{ $h }}</th>@endforeach</tr></thead>
            <tbody>@forelse($t['rows'] as $r)<tr>@foreach($r as $v)<td class="{{ is_int($v) || is_float($v) ? 'eq-num' : '' }}">{{ $num($v) }}</td>@endforeach</tr>
            @empty<tr><td colspan="{{ count($t['head']) }}"><div class="eq-empty">{{ $what === 'property' ? __('Nothing is listed yet.') : __('Nothing in this period.') }}</div></td></tr>@endforelse</tbody>
            @if(count($t['rows']) > 1 && array_filter($t['total'], fn ($v) => $v !== null))<tfoot><tr>@foreach($t['total'] as $c => $v)<td class="{{ $v !== null ? 'eq-num' : '' }}">{{ $v !== null ? $num($v) : ($c === 0 ? __('Together') : '') }}</td>@endforeach</tr></tfoot>@endif
        </table></div></div>
    </div>
    @endforeach
</div></div>
@endsection
