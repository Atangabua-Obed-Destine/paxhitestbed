@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('What suppliers brought, and whether it is on a bill.') }}</p></div>
            <div class="eq-head-side">@can('item-supplier-view')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.item-supplier.index') }}">{{ __('Suppliers') }}</a>@endcan @can('supply-store')<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.supplies.deliveries.create') }}"><i class="fas fa-plus"></i> {{ __('Receive a delivery') }}</a>@endcan</div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-receive'])
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Delivery') }}</th><th>{{ __('Supplier') }}</th><th>{{ __('What came') }}</th><th class="eq-num">{{ __('Worth') }}</th><th>{{ __('Bill') }}</th></tr></thead>
            <tbody>
            @forelse($deliveries as $d)
                <tr><td class="nw"><a href="{{ route('admin.equipment.supplies.deliveries.show', $d->id) }}"><b>{{ $d->received_on->format('d/m/Y') }}</b></a><small>{{ __('to :place', ['place' => $d->place?->name]) }}</small></td>
                <td>{{ $d->supplier?->title }}<small>{{ $d->reference }}</small></td>
                <td>{{ $d->lines->take(3)->map(fn ($l) => $l->supply?->name . ' (' . \App\Models\Supply\Supply::number($l->quantity) . ')')->implode(', ') }}{{ $d->lines->count() > 3 ? ' ' . __('and :n more', ['n' => $d->lines->count() - 3]) : '' }}</td>
                <td class="eq-num">{{ number_format($d->total()) }}</td>
                <td>@if($d->undone_at)<span class="eq-pill bad">{{ __('Cancelled') }}</span>@elseif($b = $d->liveBill())<span class="eq-pill {{ $b->status === 'approved' ? 'good' : 'warn' }}">{{ $b->number }}: {{ $b->status === 'approved' ? __('approved') : __('draft') }}</span>@else<span class="eq-pill muted">{{ __('Not on a bill') }}</span>@endif</td></tr>
            @empty
                <tr><td colspan="5"><div class="eq-empty">{{ __('No delivery yet.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        {{ $deliveries->links() }}
    </div>
</div>
@endsection
