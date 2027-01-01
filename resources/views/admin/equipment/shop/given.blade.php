@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php $give = auth('web')->user()->canAny(['shop-sell', 'shop-manage']); @endphp
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('For ceremonies: who took items to sell, what came back, and the money they still have to bring.') }}</p></div>
        <div class="eq-head-side">@if($give)<a class="eq-btn eq-btn-good eq-btn-sm" href="{{ route('admin.equipment.shop.given.create') }}"><i class="fas fa-hand-holding"></i> {{ __('Give items out') }}</a>@endif</div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-events'])
    <div class="eq-tiles">
        <a class="eq-tile" href="{{ route('admin.equipment.shop.given.index', ['state' => 'out']) }}"><b>{{ $numbers['out'] }}</b>{{ __('people selling now') }}</a>
        <a class="eq-tile {{ $numbers['late'] ? 'bad' : '' }}" href="{{ route('admin.equipment.shop.given.index', ['state' => 'late']) }}"><b>{{ $numbers['late'] }}</b>{{ __('past the day to bring it back') }}</a>
        <a class="eq-tile {{ $numbers['owes'] ? 'warn' : '' }}" href="{{ route('admin.equipment.shop.given.index', ['state' => 'owes']) }}"><b>{{ number_format($numbers['owed']) }}</b>{{ __('FCFA missing after counting') }}</a>
    </div>
    <form method="get" class="eq-filters">
        <input class="eq-input" style="flex:1 1 200px;max-width:320px" type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Name or sheet number') }}" aria-label="{{ __('Name or sheet number') }}">
        <select class="eq-select" name="event" aria-label="{{ __('Event') }}"><option value="">{{ __('Every event') }}</option>@foreach($events as $e)<option value="{{ $e->id }}" @selected(request('event') == $e->id)>{{ $e->name }}</option>@endforeach</select>
        <select class="eq-select" name="state" aria-label="{{ __('State') }}"><option value="">{{ __('All') }}</option>@foreach(['out' => __('Selling'), 'owes' => __('Money missing'), 'late' => __('Late'), 'done' => __('Finished')] as $k => $l)<option value="{{ $k }}" @selected($state === $k)>{{ $l }}</option>@endforeach</select>
        <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
    </form>
    <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Person') }}</th><th>{{ __('Event') }}</th><th>{{ __('Took') }}</th><th>{{ __('Bring back by') }}</th><th class="eq-num">{{ __('Still to account for') }}</th><th>{{ __('State') }}</th></tr></thead>
        <tbody>@forelse($sheets as $s)<tr><td><a href="{{ route('admin.equipment.shop.given.show', $s->id) }}"><b>{{ $s->holder() }}</b></a><small>{{ $s->number() }}{{ $s->holder_phone ? ', ' . $s->holder_phone : '' }}</small></td><td><a href="{{ route('admin.equipment.shop.events.show', $s->event_id) }}">{{ $s->event?->name }}</a></td><td>{{ $s->lines->map(fn ($l) => $l->given . ' × ' . $l->name)->implode('; ') }}</td><td class="nw">{{ $s->due_on->format('d/m/Y') }}</td><td class="eq-num">{{ number_format($s->owed) }}</td><td><span class="eq-pill {{ $s->stateColour() }}">{{ $s->stateLabel() }}</span>@if($s->isLate()) <span class="eq-pill bad">{{ __('Late') }}</span>@endif</td></tr>
        @empty<tr><td colspan="6"><div class="eq-empty">{{ request()->query() ? __('Nothing matches. Change the filters above.') : __('Nothing was given out to sell yet.') }}</div></td></tr>@endforelse</tbody>
    </table></div></div>
    {{ $sheets->links() }}
</div></div>
@endsection
