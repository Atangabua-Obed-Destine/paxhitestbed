@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ $mine ? __('What you asked for, and what became of it.') : __('Who needs what, what was approved, and what is still to be given.') }}</p></div>
            <div class="eq-head-side">
                @if($all)<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.index', $mine ? [] : ['mine' => 1]) }}">{{ $mine ? __('Everybody\'s') : __('Only mine') }}</a>@endif
                @canany(['supply-request', 'supply-store', 'supply-approve'])<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.create') }}"><i class="fas fa-plus"></i> {{ __('Ask for supplies') }}</a>@endcanany
            </div>
        </div>
        @include('admin.equipment._guide', ['topic' => auth('web')->user()->can('supply-approve') ? 'supply-approve' : 'supply-ask'])
        <div class="eq-sum">
            <a class="eq-pill {{ $state ? 'muted' : 'acc' }}" href="{{ route('admin.equipment.supplies.requests.index', array_filter(['mine' => request('mine')])) }}">{{ __('All') }} {{ $n->sum() }}</a>
            @foreach(\App\Models\Supply\Ask::stateLabels() as $k => $l)@if($n[$k] ?? 0)<a class="eq-pill {{ $state === $k ? 'acc' : 'muted' }}" href="{{ route('admin.equipment.supplies.requests.index', array_filter(['state' => $k, 'mine' => request('mine')])) }}">{{ $l }} {{ $n[$k] }}</a>@endif @endforeach
        </div>
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Request') }}</th><th>{{ __('Asked for') }}</th><th>{{ __('By') }}</th><th>{{ __('Needed on') }}</th><th>{{ __('Now') }}</th></tr></thead>
            <tbody>
            @forelse($asks as $a)
                <tr>
                    <td><a href="{{ route('admin.equipment.supplies.requests.show', $a->id) }}"><b>{{ __('No. :n', ['n' => $a->id]) }}</b></a><small>{{ $a->created_at->format('d/m/Y') }}</small></td>
                    <td>{{ $a->lines->take(3)->map(fn ($l) => $l->supply?->name . ' (' . \App\Models\Supply\Supply::number($l->asked) . ')')->implode(', ') }}{{ $a->lines->count() > 3 ? ' ' . __('and :n more', ['n' => $a->lines->count() - 3]) : '' }}<small>{{ $a->purpose }}</small></td>
                    <td>{{ $a->asker?->name }}<small>{{ $a->department?->title }}</small></td>
                    <td class="nw">{{ $a->needed_on?->format('d/m/Y') }}@if($a->needed_on && $a->needed_on->isPast() && !$a->needed_on->isToday() && in_array($a->state, ['waiting', 'approved']))<small style="color:var(--eq-bad)">{{ __('late') }}</small>@endif</td>
                    <td><span class="eq-pill {{ $a->stateColour() }}">{{ $a->stateLabel() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5"><div class="eq-empty">{{ __('No request here.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        {{ $asks->links() }}
    </div>
</div>
@endsection
