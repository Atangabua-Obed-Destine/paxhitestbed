@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php $may = auth('web')->user()->canAny(['equipment-desk', 'equipment-manage']); $going = $checks->whereIn('state', ['counting', 'waiting'])->keyBy('place_id'); @endphp
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Once a year, go through each room and see that everything is still there.') }}</p></div></div>
    @include('admin.equipment._guide', ['topic' => 'room-check'])
    @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
    @php $held = $rooms->where('items_count', '>', 0); $done = $held->filter(fn ($p) => $p->last_check?->gt(now()->subYear())); @endphp
    @if($held->isNotEmpty())<div class="eq-sum"><span><b>{{ $done->count() }}</b> {{ __('of :n rooms checked in the last 12 months', ['n' => $held->count()]) }}</span></div>@endif
    <div class="eq-two">
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Room') }}</th><th>{{ __('Items') }}</th><th>{{ __('Last checked') }}</th><th></th></tr></thead>
            <tbody>
            @forelse($rooms as $p)
                <tr><td><a href="{{ route('admin.equipment.places.show', $p->id) }}"><b>{{ $p->name }}</b></a><small>{{ $p->keeper?->name }}</small></td><td>{{ $p->items_count }}</td>
                    <td>@if($p->last_check){{ $p->last_check->format('d/m/Y') }}@else<span class="eq-pill {{ $p->items_count ? 'warn' : 'muted' }}">{{ __('Never') }}</span>@endif</td>
                    <td class="nw">@if($g = $going->get($p->id))<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.checks.show', $g->id) }}">{{ $g->state === 'counting' ? __('Go on') : __('Look') }}</a>
                        @elseif($may)<form method="post" action="{{ route('admin.equipment.checks.store') }}" style="margin:0">@csrf<input type="hidden" name="place_id" value="{{ $p->id }}"><button class="eq-btn {{ $p->items_count ? 'eq-btn-primary' : 'eq-btn-ghost' }} eq-btn-sm" type="submit">{{ __('Check') }}</button></form>@endif</td></tr>
            @empty
                <tr><td colspan="4"><div class="eq-empty">{{ __('Add your rooms first, under Rooms and labs.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        <div class="eq-card"><h5 class="eq-h">{{ __('Checks made') }}</h5>
            @forelse($checks as $c)
            <div style="padding:9px 0;border-bottom:1px solid var(--eq-rule);font-size:14px"><a href="{{ route('admin.equipment.checks.show', $c->id) }}"><b>{{ $c->place?->name }}</b></a> <span class="eq-pill {{ $c->stateColour() }}">{{ $c->stateLabel() }}</span>
                <small style="display:block;color:var(--eq-muted)">{{ $c->created_at->format('d/m/Y') }}, {{ $c->counter?->name }}@if($c->state !== 'counting'). {{ __(':m missing, :e from another room', ['m' => $c->missing_count, 'e' => $c->extra_count]) }}@endif</small></div>
            @empty<div class="eq-empty">{{ __('No room has been checked yet.') }}</div>@endforelse
            {{ $checks->links() }}
        </div>
    </div>
</div></div>
@endsection
