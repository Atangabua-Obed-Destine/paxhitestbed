@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('From :a to :b. What was brought back is not counted.', ['a' => \Carbon\Carbon::parse($from)->format('d/m/Y'), 'b' => \Carbon\Carbon::parse($to)->format('d/m/Y')]) }}</p></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-report'])
    <form method="get" class="eq-filters"><input class="eq-input" type="date" name="from" value="{{ $from }}" aria-label="{{ __('From') }}"><input class="eq-input" type="date" name="to" value="{{ $to }}" aria-label="{{ __('To') }}"><button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.export', ['from' => $from, 'to' => $to]) }}" download><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a></form>
    <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Item') }}</th><th class="eq-num">{{ __('Sold') }}</th><th class="eq-num">{{ __('Money, FCFA') }}</th><th class="eq-num">{{ __('More than it cost') }}</th><th class="eq-num">{{ __('Left') }}</th></tr></thead>
        <tbody>@forelse($rows as $r)<tr><td><b>{{ $r->name }}</b></td><td class="eq-num">{{ number_format($r->n) }}@if($r->events)<small>{{ __(':n at events', ['n' => number_format($r->events)]) }}</small>@endif</td><td class="eq-num">{{ number_format($r->money) }}</td><td class="eq-num">{{ $r->gain === null ? __('Cost not known') : number_format($r->gain) }}</td><td class="eq-num">{{ $r->left === null ? '' : number_format($r->left) }}</td></tr>@empty<tr><td colspan="5"><div class="eq-empty">{{ __('Nothing was sold between these dates.') }}</div></td></tr>@endforelse</tbody>
        @if($rows->isNotEmpty())<tfoot><tr><td><b>{{ __('Total') }}</b></td><td></td><td class="eq-num"><b>{{ number_format($rows->sum('money')) }}</b></td><td></td><td></td></tr></tfoot>@endif
    </table></div></div>
    @if($owed > 0 || $waived > 0)<p class="eq-hint">{{ __('Of this money, people who sold at events still have to bring :a FCFA, and :b FCFA was cancelled.', ['a' => number_format($owed), 'b' => number_format($waived)]) }} <a href="{{ route('admin.equipment.shop.given.index', ['state' => 'owes']) }}">{{ __('See who') }}</a></p>@endif
</div></div>
@endsection
