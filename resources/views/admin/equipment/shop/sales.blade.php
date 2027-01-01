@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Open a receipt to print it again, or to take something back.') }}</p></div>
        <div class="eq-head-side">@can('shop-sell')<a class="eq-btn eq-btn-good eq-btn-sm" href="{{ route('admin.equipment.shop.sell') }}"><i class="fas fa-cash-register"></i> {{ __('Sell') }}</a>@endcan</div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-back'])
    <form method="get" class="eq-filters">
        <input class="eq-input" style="flex:1 1 220px;max-width:360px" type="search" name="q" value="{{ request('q') }}" placeholder="{{ $all ? __('Receipt, buyer or transaction number') : __('Your buyers, or any full receipt number') }}" aria-label="{{ __('Find a receipt') }}">
        <input class="eq-input" type="date" name="from" value="{{ request('from') }}" aria-label="{{ __('From') }}"><input class="eq-input" type="date" name="to" value="{{ request('to') }}" aria-label="{{ __('To') }}">
        @if($all)<select class="eq-select" name="seller" aria-label="{{ __('Seller') }}"><option value="">{{ __('Every seller') }}</option>@foreach($sellers as $u)<option value="{{ $u->id }}" @selected(request('seller') == $u->id)>{{ $u->name }}</option>@endforeach</select>
        <select class="eq-select" name="method" aria-label="{{ __('Paid by') }}"><option value="">{{ __('Paid any way') }}</option>@foreach(\App\Models\Shop\Till::METHODS as $m)<option value="{{ $m }}" @selected(request('method') == $m)>{{ \App\Support\PaymentMethod::label($m) }}</option>@endforeach</select>@endif
        <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
        @if($all)<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.export', ['what' => 'sales'] + request()->only('q', 'from', 'to', 'seller', 'method')) }}" download><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a>@endif
    </form>
    @if($all)<div class="eq-sum"><span><b>{{ number_format($sum) }}</b> {{ __('FCFA sold') }}</span>@if($back > 0)<span><b>{{ number_format($back) }}</b> {{ __('FCFA paid back') }}</span>@endif</div>@endif
    <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Buyer') }}</th><th>{{ __('Items') }}</th><th class="eq-num">{{ __('Total') }}</th><th>{{ __('Paid by') }}</th>@if($all)<th>{{ __('Sold by') }}</th>@endif</tr></thead>
        <tbody>@forelse($sales as $s)<tr><td class="nw"><a href="{{ route('admin.equipment.shop.sales.show', $s->id) }}"><b>{{ $s->number }}</b></a><small>{{ $s->created_at->format('d/m/Y H:i') }}</small></td><td>{{ $s->buyer() }}</td><td>{{ $s->lines->map(fn ($l) => $l->quantity . ' × ' . $l->name)->implode('; ') }}@if($s->returns->isNotEmpty()) <span class="eq-pill warn">{{ $s->returns->sum('amount') > 0 ? __('Something paid back') : __('Exchanged') }}</span>@endif</td><td class="eq-num">{{ number_format($s->total) }}</td><td>{{ $s->methodLabel() }}</td>@if($all)<td>{{ $s->seller?->name }}</td>@endif</tr>
        @empty<tr><td colspan="6"><div class="eq-empty">{{ request()->query() ? __('Nothing matches. Change the filters above.') : __('Nothing was sold yet.') }}</div></td></tr>@endforelse</tbody>
    </table></div></div>
    {{ $sales->links() }}
</div></div>
@endsection
