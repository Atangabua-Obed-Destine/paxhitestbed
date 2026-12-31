@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">{{ __('Where property is kept, and who looks after each place.') }}</p>
            </div>
        </div>
        @can('equipment-manage')@include('admin.equipment._guide', ['topic' => 'rooms'])@endcan

        <div class="eq-two">
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('Room') }}</th><th>{{ __('Looked after by') }}</th><th>{{ __('Items') }}</th><th></th></tr></thead>
                <tbody>
                @forelse($places as $p)
                    <tr>
                        <td><a href="{{ route('admin.equipment.places.show', $p->id) }}"><b>{{ $p->name }}</b></a><small>{{ $p->kindLabel() }}</small>@unless($p->status)<span class="eq-pill muted">{{ __('Not in use') }}</span>@endunless</td>
                        <td>{{ optional($p->keeper)->name ?? __('Nobody yet') }}</td>
                        <td>{{ $p->items_count }}</td>
                        <td class="nw">@can('equipment-manage')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.places.edit', $p->id) }}">{{ __('Edit') }}</a>@endcan</td>
                    </tr>
                @empty
                    <tr><td colspan="4"><div class="eq-empty">{{ __('No rooms yet. Add the computer lab, the science lab, the store room and every other place that holds school property.') }}</div></td></tr>
                @endforelse
                </tbody>
            </table></div></div>

            @can('equipment-manage')
            <div>
                <div class="eq-card">
                    <h5 class="eq-h">{{ __('Add a room') }}</h5>
                    <form method="post" action="{{ route('admin.equipment.places.store') }}" class="eq-form">
                        @csrf
                        @include('admin.equipment.places._fields', ['place' => new \App\Models\Equipment\Place(['kind' => 'lab'])])
                        <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Add room') }}</button></div>
                    </form>
                </div>
                @if($classrooms->isNotEmpty())
                <div class="eq-card" style="margin-top:16px">
                    <h5 class="eq-h">{{ __('From the timetable') }}</h5>
                    <p class="eq-sub" style="margin-bottom:10px">{{ __('These classrooms are already in the system. Tick the ones that hold property.') }}</p>
                    <form method="post" action="{{ route('admin.equipment.places.from-classrooms') }}">
                        @csrf
                        <div class="eq-ticks" style="max-height:260px;overflow:auto">
                            @foreach($classrooms as $r)<label><input type="checkbox" name="rooms[]" value="{{ $r->id }}"> {{ $r->title }}</label>@endforeach
                        </div>
                        @error('rooms')<span style="color:var(--eq-bad);font-size:13px">{{ $message }}</span>@enderror
                        <div style="margin-top:12px"><button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Add the ticked rooms') }}</button></div>
                    </form>
                </div>
                @endif
            </div>
            @endcan
        </div>
    </div>
</div>
@endsection
