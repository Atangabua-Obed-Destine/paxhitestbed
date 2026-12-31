@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Things that are used up: paper, chalk, gloves, cleaning products. How many are left, and where.') }}</p></div>
            <div class="eq-head-side">
                @can('supply-store')
                <a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.supplies.give') }}"><i class="fas fa-hand-holding"></i> {{ __('Give out') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.deliveries.create') }}"><i class="fas fa-truck"></i> {{ __('Receive a delivery') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.move') }}">{{ __('Move') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.counts.index') }}">{{ __('Count') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.create') }}"><i class="fas fa-plus"></i> {{ __('Add a supply') }}</a>
                @endcan
            </div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'supplies'])

        @if(!$any)
        <div class="eq-card"><div class="eq-empty">
            <p>{{ __('There is no supply in the list yet.') }}</p>
            @can('supply-store')<div class="eq-inline" style="justify-content:center"><a class="eq-btn eq-btn-primary" href="{{ route('admin.equipment.supplies.create') }}">{{ __('Add the first one') }}</a><a class="eq-btn eq-btn-ghost" href="{{ route('admin.equipment.supplies.import') }}">{{ __('Bring in a list from Excel') }}</a></div>@endcan
        </div></div>
        @else
        <div class="eq-tiles">
            <a class="eq-tile" href="{{ route('admin.equipment.supplies.index') }}"><b>{{ $n['supplies'] }}</b>{{ trans_choice('supply in the list|supplies in the list', $n['supplies']) }}</a>
            <a class="eq-tile {{ $n['low'] ? 'warn' : '' }}" href="{{ route('admin.equipment.supplies.index', ['show' => 'low']) }}"><b>{{ $n['low'] }}</b>{{ __('nearly finished or finished') }}</a>
            <a class="eq-tile {{ $n['expiring'] ? 'warn' : '' }}" href="{{ route('admin.equipment.supplies.index', ['show' => 'expiring']) }}"><b>{{ $n['expiring'] }}</b>{{ __('expire within 60 days') }}</a>
            <a class="eq-tile {{ $n['expired'] ? 'bad' : '' }}" href="{{ route('admin.equipment.supplies.index', ['show' => 'expired']) }}"><b>{{ $n['expired'] }}</b>{{ __('expired, still on the shelf') }}</a>
        </div>
        <form method="get" class="eq-filters">
            <input class="eq-input" style="flex:1 1 200px;max-width:340px" type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Find a supply') }}" aria-label="{{ __('Find a supply') }}">
            <select class="eq-select" name="place" aria-label="{{ __('Room') }}"><option value="">{{ __('Every room') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(request('place') == $p->id)>{{ $p->name }}</option>@endforeach</select>
            <select class="eq-select" name="kind" aria-label="{{ __('Kind') }}"><option value="">{{ __('Every kind') }}</option>@foreach($kinds as $k)<option @selected(request('kind') === $k)>{{ $k }}</option>@endforeach</select>
            <select class="eq-select" name="show" aria-label="{{ __('Show') }}"><option value="">{{ __('All in use') }}</option>@foreach(['low' => __('Nearly finished'), 'expiring' => __('Expiring soon'), 'expired' => __('Expired'), 'unused' => __('No longer used')] as $k => $l)<option value="{{ $k }}" @selected(request('show') === $k)>{{ $l }}</option>@endforeach</select>
            <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
            <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.export', request()->only('q', 'place', 'kind', 'show')) }}" download><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a>
            @can('supply-store')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.import') }}">{{ __('Bring in an Excel list') }}</a>@endcan
        </form>
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Supply') }}</th><th class="eq-num">{{ __('Left') }}</th><th>{{ __('Where') }}</th><th>{{ __('Look at this') }}</th></tr></thead>
            <tbody>
            @forelse($supplies as $s)
                <tr>
                    <td><a href="{{ route('admin.equipment.supplies.show', $s->id) }}"><b>{{ $s->name }}</b></a><small>{{ $s->kind }}</small></td>
                    <td class="eq-num"><b>{{ \App\Models\Supply\Supply::number($s->usable) }}</b> {{ $s->unit }}</td>
                    <td>@foreach($s->stocks->groupBy('place_id') as $g)<div>{{ $g->first()->place?->name }}: {{ \App\Models\Supply\Supply::number($g->sum('quantity')) }}</div>@endforeach</td>
                    <td>
                        @if($s->isLow())<span class="eq-pill {{ $s->usable > 0 ? 'warn' : 'bad' }}">{{ $s->usable > 0 ? __('Nearly finished') : __('Finished') }}</span>@endif
                        @foreach($s->stocks->where('lot', '<>', 'none') as $k)
                            @if($k->lot < today()->toDateString())<span class="eq-pill bad">{{ __(':n expired', ['n' => \App\Models\Supply\Supply::number($k->quantity)]) }}</span>
                            @elseif($k->lot <= today()->addDays(60)->toDateString())<span class="eq-pill warn">{{ __(':n expire :date', ['n' => \App\Models\Supply\Supply::number($k->quantity), 'date' => \App\Models\Supply\Stock::lotDate($k->lot)]) }}</span>@endif
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="4"><div class="eq-empty">{{ __('Nothing matches. Change the filters above.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        {{ $supplies->links() }}
        @endif
    </div>
</div>
@endsection
