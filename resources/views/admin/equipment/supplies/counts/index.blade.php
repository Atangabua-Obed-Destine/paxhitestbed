@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Compare the shelves with the system. Do it every term, and whenever something seems wrong.') }}</p></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-count'])
        @can('supply-store')
        <div class="eq-card" style="margin-bottom:16px"><form method="post" action="{{ route('admin.equipment.supplies.counts.store') }}" class="eq-form">@csrf
            <div>@include('admin.equipment.supplies._place', ['label' => __('Which store or room do you count?')])</div>
            @error('refused')<span class="err" role="alert">{{ $message }}</span>@enderror
            <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Start counting') }}</button></div></form></div>
        @endcan
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Room') }}</th><th>{{ __('Started') }}</th><th>{{ __('Lines') }}</th><th>{{ __('Now') }}</th></tr></thead>
            <tbody>
            @forelse($counts as $c)
                <tr><td><a href="{{ route('admin.equipment.supplies.counts.show', $c->id) }}"><b>{{ $c->place?->name }}</b></a></td><td>{{ $c->created_at->format('d/m/Y') }}<small>{{ $c->counter?->name }}</small></td><td>{{ $c->lines_count }}</td><td><span class="eq-pill {{ $c->stateColour() }}">{{ $c->stateLabel() }}</span>@if($c->decider)<small>{{ $c->decider->name }}, {{ $c->decided_at?->format('d/m/Y') }}</small>@endif</td></tr>
            @empty
                <tr><td colspan="4"><div class="eq-empty">{{ __('Nothing has been counted yet.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        {{ $counts->links() }}
    </div>
</div>
@endsection
