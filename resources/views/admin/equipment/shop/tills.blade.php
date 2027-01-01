@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ $all ? __('Each closed till waits here until somebody else receives its money. Only then is it in the accounts.') : __('What you sold, and what you handed over.') }}</p></div>
        <div class="eq-head-side">@can('shop-sell')<a class="eq-btn eq-btn-good eq-btn-sm" href="{{ route('admin.equipment.shop.sell') }}"><i class="fas fa-cash-register"></i> {{ __('Sell') }}</a>@endcan</div></div>
    @include('admin.equipment._guide', ['topic' => $all ? 'shop-money' : 'shop-till'])
    <form method="get" class="eq-filters">
        <select class="eq-select" name="state" aria-label="{{ __('State') }}"><option value="">{{ __('All tills') }}</option>@foreach(['open' => __('Open'), 'closed' => __('Waiting to be received'), 'received' => __('Money received')] as $k => $l)<option value="{{ $k }}" @selected($state === $k)>{{ $l }}</option>@endforeach</select>
        @if($all)<select class="eq-select" name="seller" aria-label="{{ __('Seller') }}"><option value="">{{ __('Every seller') }}</option>@foreach($sellers as $u)<option value="{{ $u->id }}" @selected(request('seller') == $u->id)>{{ $u->name }}</option>@endforeach</select>@endif
        <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
    </form>
    <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Till') }}</th><th>{{ __('Seller') }}</th><th class="eq-num">{{ __('Sales') }}</th><th class="eq-num">{{ __('Sold') }}</th><th class="eq-num">{{ __('Received') }}</th><th>{{ __('State') }}</th><th></th></tr></thead>
        <tbody>
        @forelse($tills as $t)
            @php $d = $t->difference(); $m = $t->missing(); @endphp
            <tr>
                <td class="nw"><a href="{{ route('admin.equipment.shop.tills.show', $t->id) }}"><b>{{ __('No. :n', ['n' => $t->id]) }}</b></a><small>{{ $t->opened_at->format('d/m/Y H:i') }}</small></td>
                <td>{{ $t->seller?->name }}<small>{{ $t->place?->name }}</small></td>
                <td class="eq-num">{{ $t->sales_count }}</td>
                <td class="eq-num">{{ $t->state === 'open' ? '' : number_format($t->money->sum('expected')) }}</td>
                <td class="eq-num">{{ $t->state === 'received' ? number_format($t->money->sum('received')) : '' }}</td>
                <td><span class="eq-pill {{ $t->stateColour() }}">{{ $t->stateLabel() }}</span>@if($t->isStale()) <span class="eq-pill bad">{{ __('Since another day') }}</span>@endif</td>
                <td>@if($m !== null && $m != 0)<span class="eq-pill {{ $m < 0 ? 'bad' : 'warn' }}">{{ $m < 0 ? __(':n missing', ['n' => number_format(-$m)]) : __(':n too much', ['n' => number_format($m)]) }}</span>@elseif($m === null && $d)<span class="eq-pill {{ $d < 0 ? 'bad' : 'warn' }}">{{ $d < 0 ? __('Counted :n short', ['n' => number_format(-$d)]) : __('Counted :n over', ['n' => number_format($d)]) }}</span>@endif</td>
            </tr>
        @empty<tr><td colspan="7"><div class="eq-empty">{{ __('No till here.') }}</div></td></tr>@endforelse
        </tbody></table></div></div>
    {{ $tills->links() }}
</div></div>
@endsection
