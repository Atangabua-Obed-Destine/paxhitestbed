@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('T-shirts, lab coats, magazines, badges: what the shop sells, and for how much.') }}</p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.shop.items.create') }}"><i class="fas fa-plus"></i> {{ __('Add an item to sell') }}</a>@can('supply-store')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.deliveries.create') }}"><i class="fas fa-truck"></i> {{ __('Receive a delivery') }}</a>@endcan</div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-items'])
    <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Sizes, prices and what is left') }}</th><th></th></tr></thead>
        <tbody>@forelse($products as $p)<tr>
            <td><a href="{{ route('admin.equipment.shop.items.edit', $p->id) }}"><b>{{ $p->name }}</b></a>@unless($p->status)<small><span class="eq-pill muted">{{ __('Not sold') }}</span></small>@endunless</td>
            <td class="wide">@foreach($p->sizes as $s)<div>@if($s->size)<b>{{ $s->size }}</b>: @endif{{ number_format($s->sale_price) }} FCFA, {{ __(':n left', ['n' => \App\Models\Supply\Supply::number($s->usable)]) }} @if(!$s->for_sale)<span class="eq-pill muted">{{ __('Not sold') }}</span>@elseif($s->usable <= 0)<span class="eq-pill bad">{{ __('Finished') }}</span>@elseif($s->isLow())<span class="eq-pill warn">{{ __('Nearly finished') }}</span>@endif</div>@endforeach</td>
            <td><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.items.edit', $p->id) }}">{{ __('Change') }}</a></td></tr>
        @empty<tr><td colspan="3"><div class="eq-empty"><p>{{ __('The shop has no item to sell yet.') }}</p><a class="eq-btn eq-btn-primary" href="{{ route('admin.equipment.shop.items.create') }}">{{ __('Add the first item') }}</a></div></td></tr>@endforelse</tbody>
    </table></div></div>
</div></div>
@endsection
