@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        @php $held = $items->whereIn('state', ['active', 'maintenance']); @endphp
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $place->name }}</h4>
                <p class="eq-sub">{{ $place->kindLabel() }} · {{ $place->keeper ? __('looked after by :name', ['name' => $place->keeper->name]) : __('nobody looks after it yet') }}{{ $place->notes ? ' · ' . $place->notes : '' }}</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.places.index') }}">{{ __('All rooms') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" target="_blank" href="{{ route('admin.equipment.places.sheet', $place->id) }}"><i class="fas fa-print"></i> {{ __('Print the room list') }}</a>
                @can('equipment-manage')
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.places.edit', $place->id) }}">{{ __('Edit') }}</a>
                @if($place->status)<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.items.create', ['place' => $place->id]) }}"><i class="fas fa-plus"></i> {{ __('Add items here') }}</a>@endif
                @endcan
            </div>
        </div>
        <div class="eq-sum">
            <span><b>{{ $held->count() }}</b> {{ trans_choice('item|items', $held->count()) }}</span>
            @foreach($held->groupBy(fn ($i) => $i->category ?: __('Other'))->sortByDesc(fn ($g) => $g->count())->take(8) as $kind => $g)<span><b>{{ $g->count() }}</b> {{ $kind }}</span>@endforeach
        </div>
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Item') }}</th><th>{{ __('Condition') }}</th><th>{{ __('Now') }}</th></tr></thead>
            <tbody>
            @forelse($items as $item)
                <tr>
                    <td class="nw"><a href="{{ route('admin.equipment.history.item', $item->id) }}"><b>{{ $item->code }}</b></a></td>
                    <td>{{ $item->name }}<small>{{ collect([$item->category, $item->serial_number, $item->keeper ? __('answered for by :name', ['name' => $item->keeper->name]) : null])->filter()->implode(' · ') }}</small></td>
                    <td>{{ \App\Models\Equipment\Item::conditionLabels()[$item->condition] ?? '' }}</td>
                    <td>@include('admin.equipment._now')</td>
                </tr>
            @empty
                <tr><td colspan="4"><div class="eq-empty">{{ __('Nothing is listed in this room yet.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        @if($supplies->isNotEmpty())
        <div class="eq-section"><h5>{{ __('Supplies here') }}</h5><div class="eq-sum">@foreach($supplies as $g)<span><a href="{{ route('admin.equipment.supplies.show', $g->first()->supply_item_id) }}">{{ $g->first()->supply->name }}</a> <b>{{ $g->first()->supply->amount($g->sum('quantity')) }}</b></span>@endforeach</div></div>
        @endif
    </div>
</div>
@endsection
