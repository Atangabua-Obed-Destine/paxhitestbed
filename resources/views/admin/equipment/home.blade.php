@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">{{ $property ? __('Everything the school owns: where it is, who answers for it, and who has borrowed it.') : ($shop && !$s && !$mine ? __('The school shop: sell, and hand the money over.') : ($clearance !== null && !$s && !$mine ? __('Before somebody leaves: see what they still have, and settle it.') : __('The school\'s supplies: ask for what you need, and see what is left.'))) }}</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.guide') }}"><i class="fas fa-lightbulb"></i> {{ __('Guide') }}</a>
                @can('equipment-desk')<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.desk') }}"><i class="fas fa-qrcode"></i> {{ __('Lend or take back') }}</a>@endcan
            </div>
        </div>

        @if($property)
        <form method="get" action="{{ route('admin.equipment.items.index') }}" class="eq-filters">
            <input class="eq-input" style="flex:1 1 220px;max-width:460px" type="search" name="q" placeholder="{{ __('Find an item: code, name, serial number or room') }}" aria-label="{{ __('Find an item') }}">
            <button class="eq-btn eq-btn-ghost eq-btn-sm" style="min-height:38px" type="submit">{{ __('Find') }}</button>
        </form>

        <div class="eq-tiles">
            <a class="eq-tile" href="{{ route('admin.equipment.items.index') }}"><b>{{ number_format($n['items']) }}</b>{{ __('items the school has') }}</a>
            <a class="eq-tile" href="{{ route('admin.equipment.board') }}"><b>{{ $n['out'] }}</b>{{ __('signed out now') }}</a>
            <a class="eq-tile {{ $n['overdue'] ? 'bad' : '' }}" href="{{ route('admin.equipment.board') }}"><b>{{ $n['overdue'] }}</b>{{ __('not back in time') }}</a>
            <a class="eq-tile {{ $n['repair_late'] ? 'bad' : '' }}" href="{{ route('admin.equipment.repairs.index') }}"><b>{{ $n['repair'] }}</b>{{ $n['repair_late'] ? __('being repaired, :n late', ['n' => $n['repair_late']]) : __('being repaired') }}</a>
            @if($n['follow'])<a class="eq-tile warn" href="{{ route('admin.equipment.board') }}"><b>{{ $n['follow'] }}</b>{{ __('came back damaged or incomplete') }}</a>@endif
            @if($n['no_place'])<a class="eq-tile warn" href="{{ route('admin.equipment.items.index', ['missing' => 'place']) }}"><b>{{ $n['no_place'] }}</b>{{ __('without a room') }}</a>@endif
            @if($n['no_keeper'])<a class="eq-tile warn" href="{{ route('admin.equipment.items.index', ['missing' => 'keeper']) }}"><b>{{ $n['no_keeper'] }}</b>{{ __('nobody answers for') }}</a>@endif
            @if($n['warranty'])<a class="eq-tile warn" href="{{ route('admin.equipment.items.index', ['missing' => 'warranty']) }}"><b>{{ $n['warranty'] }}</b>{{ __('warranty ends within 60 days') }}</a>@endif
            @if($n['lost'])<a class="eq-tile" href="{{ route('admin.equipment.items.index', ['state' => 'lost']) }}"><b>{{ $n['lost'] }}</b>{{ __('lost') }}</a>@endif
            @if($n['checks'])<a class="eq-tile warn" href="{{ route('admin.equipment.checks.index') }}"><b>{{ $n['checks'] }}</b>{{ __('room checks waiting for approval') }}</a>@endif
            @if($n['unchecked'])<a class="eq-tile" href="{{ route('admin.equipment.checks.index') }}"><b>{{ $n['unchecked'] }}</b>{{ __('rooms not checked for a year') }}</a>@endif
        </div>

        @endif

        @if($s)
        <h5 class="eq-h">{{ __('Supplies') }}</h5>
        <div class="eq-tiles">
            <a class="eq-tile" href="{{ route('admin.equipment.supplies.index') }}"><b>{{ $s['supplies'] }}</b>{{ __('kinds of supplies in the store') }}</a>
            <a class="eq-tile {{ $s['low'] ? 'warn' : '' }}" href="{{ route('admin.equipment.supplies.index', ['show' => 'low']) }}"><b>{{ $s['low'] }}</b>{{ __('nearly finished or finished') }}</a>
            <a class="eq-tile {{ $s['waiting'] ? 'warn' : '' }}" href="{{ route('admin.equipment.supplies.requests.index', ['state' => 'waiting']) }}"><b>{{ $s['waiting'] }}</b>{{ __('requests waiting for an answer') }}</a>
            <a class="eq-tile {{ $s['to_give'] ? 'warn' : '' }}" href="{{ route('admin.equipment.supplies.requests.index', ['state' => 'approved']) }}"><b>{{ $s['to_give'] }}</b>{{ __('approved requests to give') }}</a>
            @if($s['expiring'])<a class="eq-tile warn" href="{{ route('admin.equipment.supplies.index', ['show' => 'expiring']) }}"><b>{{ $s['expiring'] }}</b>{{ __('expire within 60 days') }}</a>@endif
            @if($s['expired'])<a class="eq-tile bad" href="{{ route('admin.equipment.supplies.index', ['show' => 'expired']) }}"><b>{{ $s['expired'] }}</b>{{ __('expired, still on the shelf') }}</a>@endif
            @if($s['counts'])@canany(['supply-store', 'supply-approve'])<a class="eq-tile warn" href="{{ route('admin.equipment.supplies.counts.index') }}"><b>{{ $s['counts'] }}</b>{{ __('counts waiting for approval') }}</a>@endcanany @endif
        </div>
        @endif
        @if($shop)
        <div class="eq-inline" style="justify-content:space-between;margin-bottom:10px"><h5 class="eq-h" style="margin:0">{{ __('School shop') }}</h5>@can('shop-sell')<a class="eq-btn eq-btn-good eq-btn-sm" href="{{ route('admin.equipment.shop.sell') }}"><i class="fas fa-cash-register"></i> {{ $shop['till'] ? __('Sell') : __('Open the till') }}</a>@endcan</div>
        @if($shop['not_ready'])<div class="eq-info" style="margin-bottom:10px">{{ $shop['not_ready'] }} <a href="{{ route('admin.equipment.shop.settings') }}"><b>{{ __('Shop settings') }}</b></a></div>@endif
        <div class="eq-tiles">
            @can('shop-manage')<a class="eq-tile" href="{{ route('admin.equipment.shop.items.index') }}"><b>{{ $shop['items'] }}</b>{{ __('items the shop sells') }}</a>@endcan
            @if($shop['today'] !== null)<a class="eq-tile" href="{{ route('admin.equipment.shop.sales.index', ['from' => today()->toDateString()]) }}"><b>{{ number_format($shop['today']) }}</b>{{ __('FCFA sold today') }}</a>
            <a class="eq-tile" href="{{ route('admin.equipment.shop.tills.index', ['state' => 'open']) }}"><b>{{ $shop['open'] }}</b>{{ __('tills open now') }}</a>
            <a class="eq-tile {{ $shop['waiting'] ? 'warn' : '' }}" href="{{ route('admin.equipment.shop.tills.index', ['state' => 'closed']) }}"><b>{{ $shop['waiting'] }}</b>{{ __('closed tills, money to receive') }}</a>
            @else<a class="eq-tile" href="{{ route('admin.equipment.shop.sales.index') }}"><b><i class="fas fa-receipt" aria-hidden="true"></i></b>{{ __('My sales') }}</a><a class="eq-tile" href="{{ route('admin.equipment.shop.tills.index') }}"><b><i class="fas fa-cash-register" aria-hidden="true"></i></b>{{ __('My tills') }}</a>@endif
            @if($shop['events']['out'] + $shop['events']['owes'] > 0)<a class="eq-tile {{ $shop['events']['late'] || $shop['events']['owes'] ? 'warn' : '' }}" href="{{ route('admin.equipment.shop.given.index') }}"><b>{{ $shop['events']['out'] + $shop['events']['owes'] }}</b>{{ __('people with items or money from an event') }}</a>@endif
        </div>
        @endif
        @if($clearance !== null)
        <h5 class="eq-h">{{ __('People who leave') }}</h5>
        <div class="eq-tiles">
            <a class="eq-tile" href="{{ route('admin.equipment.clearance.index') }}"><b><i class="fas fa-user-check" aria-hidden="true"></i></b>{{ __('Give a clearance') }}</a>
            @if($clearance)<a class="eq-tile warn" href="{{ route('admin.equipment.clearance.index') }}"><b>{{ $clearance }}</b>{{ __('already gone, and still have something') }}</a>@endif
        </div>
        @endif
        @if($mine && ($mine->isNotEmpty() || !$property))
        <div class="eq-card" style="margin-bottom:16px">
            <div class="eq-inline" style="justify-content:space-between"><h5 class="eq-h" style="margin:0">{{ __('My requests for supplies') }}</h5><a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.create') }}">{{ __('Ask for supplies') }}</a></div>
            @forelse($mine as $a)<div style="padding:8px 0;border-bottom:1px solid var(--eq-rule);font-size:14px"><a href="{{ route('admin.equipment.supplies.requests.show', $a->id) }}"><b>{{ __('No. :n', ['n' => $a->id]) }}</b></a> {{ $a->lines->take(3)->map(fn ($l) => $l->supply?->name)->implode(', ') }} <span class="eq-pill {{ $a->stateColour() }}">{{ $a->stateLabel() }}</span></div>
            @empty<div class="eq-empty">{{ __('You have not asked for anything yet.') }}</div>@endforelse
        </div>
        @endif

        @if($property)
        @can('equipment-manage')
        @if($left)
        <div class="eq-card" style="margin-bottom:16px">
            <h5 class="eq-h" style="margin-bottom:2px">{{ __('Getting started') }}</h5>
            <p class="eq-sub">{{ trans_choice(':count step left. Each one is ticked by itself once it is done.|:count steps left. Each one is ticked by itself once it is done.', $left, ['count' => $left]) }}</p>
            <ol class="eq-steps">
                @foreach($steps as $s)
                <li class="{{ $s['done'] ? 'done' : '' }}">
                    <span class="n">@if($s['done'])<i class="fas fa-check" aria-label="{{ __('Done') }}"></i>@else{{ $loop->iteration }}@endif</span>
                    <span><b>{{ $s['title'] }}</b><small>{{ $s['text'] }} <a href="{{ route('admin.equipment.guide') }}#{{ $s['topic'] }}">{{ __('How?') }}</a></small></span>
                    <span class="go">@unless($s['done'])<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ $s['to'] }}">{{ $s['go'] }}</a>@if(!empty($s['also']))<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ $s['also'][0] }}">{{ $s['also'][1] }}</a>@endif @endunless</span>
                </li>
                @endforeach
            </ol>
        </div>
        @endif
        @endcan

        <div class="eq-two">
            <div class="eq-card">
                <h5 class="eq-h">{{ __('Rooms and labs') }}</h5>
                <div class="eq-table-wrap"><table class="eq-table">
                    <thead><tr><th>{{ __('Room') }}</th><th>{{ __('Looked after by') }}</th><th>{{ __('Items') }}</th></tr></thead>
                    <tbody>
                    @forelse($places as $p)
                        <tr><td><a href="{{ route('admin.equipment.places.show', $p->id) }}"><b>{{ $p->name }}</b></a><small>{{ $p->kindLabel() }}</small></td><td>{{ optional($p->keeper)->name ?? __('Nobody yet') }}</td><td>{{ $p->items_count }}</td></tr>
                    @empty
                        <tr><td colspan="3"><div class="eq-empty">{{ __('No rooms yet.') }}</div></td></tr>
                    @endforelse
                    </tbody>
                </table></div>
                <p style="margin:12px 0 0"><a href="{{ route('admin.equipment.places.index') }}">{{ __('All rooms and labs') }}</a></p>
            </div>
            <div class="eq-card">
                <h5 class="eq-h">{{ __('Last moves') }}</h5>
                @forelse($moves as $m)
                    <div style="padding:8px 0;border-bottom:1px solid var(--eq-rule);font-size:14px">
                        @if($m->item)<a href="{{ route('admin.equipment.history.item', $m->equipment_item_id) }}"><b>{{ $m->item->code }}</b></a>@endif
                        {{ __('to :where', ['where' => collect([optional($m->toPlace)->name, optional($m->toKeeper)->name])->filter()->implode(', ') ?: __('no room')]) }}
                        <small style="display:block;color:var(--eq-muted)">{{ $m->created_at->format('D j M, H:i') }}{{ $m->mover ? ' · ' . $m->mover->name : '' }}</small>
                    </div>
                @empty
                    <div class="eq-empty">{{ __('Nothing has been moved yet.') }}</div>
                @endforelse
            </div>
        </div>
        @endif
    </div>
</div>
@endsection
