@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $event->name }}</h4><p class="eq-sub">{{ $event->held_on->format('d/m/Y') }}</p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.given.index') }}">{{ __('All sheets') }}</a><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.events.export', $event->id) }}" download><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-events-result'])
    <div class="eq-tiles">
        <div class="eq-tile"><b>{{ number_format($people->sum('given')) }}</b>{{ __('FCFA, price of what was taken') }}</div>
        <div class="eq-tile"><b>{{ number_format($items->sum('money')) }}</b>{{ __('FCFA sold') }}</div>
        <div class="eq-tile"><b>{{ number_format($people->sum('paid')) }}</b>{{ __('FCFA handed in at the shop') }}</div>
        <div class="eq-tile"><b>{{ number_format($booked) }}</b>{{ __('FCFA already in the accounts') }}</div>
        <div class="eq-tile {{ $people->sum('owed') > 0 ? 'warn' : '' }}"><b>{{ number_format($people->sum('owed')) }}</b>{{ __('FCFA still to account for') }}</div>
        @if($people->sum('waived') > 0)<div class="eq-tile"><b>{{ number_format($people->sum('waived')) }}</b>{{ __('FCFA cancelled') }}</div>@endif
    </div>
    <div class="eq-section" style="margin-top:0"><h5>{{ __('The people') }}</h5><div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Person') }}</th><th class="eq-num">{{ __('Price of what was taken') }}</th><th class="eq-num">{{ __('To hand in') }}</th><th class="eq-num">{{ __('Handed in') }}</th><th class="eq-num">{{ __('Still to account for') }}</th><th>{{ __('State') }}</th></tr></thead>
        <tbody>@forelse($people as $p)<tr><td><a href="{{ route('admin.equipment.shop.given.show', $p->sheet->id) }}"><b>{{ $p->sheet->holder() }}</b></a><small>{{ $p->sheet->number() }}</small></td><td class="eq-num">{{ number_format($p->given) }}</td><td class="eq-num">{{ number_format($p->expected) }}</td><td class="eq-num">{{ number_format($p->paid) }}</td><td class="eq-num">{{ number_format($p->owed) }}</td><td><span class="eq-pill {{ $p->sheet->stateColour() }}">{{ $p->sheet->stateLabel() }}</span>@if($p->sheet->isLate()) <span class="eq-pill bad">{{ __('Late') }}</span>@endif @if($p->waived > 0)<small>{{ __(':n cancelled', ['n' => number_format($p->waived)]) }}</small>@endif</td></tr>
        @empty<tr><td colspan="6"><div class="eq-empty">{{ __('Nobody took items for this event.') }}</div></td></tr>@endforelse</tbody></table></div></div></div>
    <div class="eq-section"><h5>{{ __('The items') }}</h5><div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Item') }}</th><th class="eq-num">{{ __('Given out') }}</th><th class="eq-num">{{ __('Brought back') }}</th><th class="eq-num">{{ __('Damaged or lost') }}</th><th class="eq-num">{{ __('Free') }}</th><th class="eq-num">{{ __('Still out') }}</th><th class="eq-num">{{ __('Sold') }}</th><th class="eq-num">{{ __('Money, FCFA') }}</th></tr></thead>
        <tbody>@foreach($items as $i)<tr><td><b>{{ $i->name }}</b></td>@foreach(['given', 'back', 'damaged', 'free', 'out', 'sold', 'money'] as $k)<td class="eq-num">{{ number_format($i->$k) }}</td>@endforeach</tr>@endforeach</tbody></table></div></div></div>
</div></div>
@endsection
