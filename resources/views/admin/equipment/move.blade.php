@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('For a lasting change of room or person. To lend something for a while, use the desk.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.index') }}">{{ __('Back to the list') }}</a></div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'move'])
        <div class="eq-two">
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap" style="max-height:480px;overflow-y:auto"><table class="eq-table">
                <thead><tr><th>{{ __('Code') }}</th><th>{{ __('Item') }}</th><th>{{ __('Now in') }}</th><th>{{ __('Own person') }}</th></tr></thead>
                <tbody>@foreach($items as $i)<tr><td class="nw"><b>{{ $i->code }}</b></td><td>{{ $i->name }}@if($i->openLoan)<small>{{ __('Signed out at the moment') }}</small>@endif</td><td>{{ optional($i->place)->name ?? __('No room') }}</td><td>{{ optional($i->keeper)->name }}</td></tr>@endforeach</tbody>
            </table></div></div>
            <div class="eq-card">
                <form method="post" action="{{ route('admin.equipment.move.store') }}" class="eq-form">
                    @csrf
                    <input type="hidden" name="ids" value="{{ $items->pluck('id')->implode(',') }}">
                    <div>
                        <label class="t" for="place_id">{{ __('New room') }}</label>
                        <select class="eq-select select2" id="place_id" name="place_id"><option value="">{{ __('Stay where they are') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id') == $p->id)>{{ $p->name }}</option>@endforeach</select>
                        @error('place_id')<span class="err">{{ $message }}</span>@enderror
                    </div>
                    <div>
                        <label class="t" for="keeper">{{ __('Person responsible') }}</label>
                        <select class="eq-select select2" id="keeper" name="keeper"><option value="">{{ __('Leave as it is') }}</option><option value="none" @selected(old('keeper') === 'none')>{{ __('Whoever looks after the room') }}</option>@foreach($staff as $u)<option value="{{ $u->id }}" @selected(old('keeper') == $u->id)>{{ $u->name }}{{ $u->staff_id ? ' (' . $u->staff_id . ')' : '' }}</option>@endforeach</select>
                    </div>
                    <div>
                        <label class="t" for="reason">{{ __('Why') }}</label>
                        <input class="eq-input" id="reason" name="reason" value="{{ old('reason') }}" maxlength="250" placeholder="{{ __('New library corner') }}">
                    </div>
                    <div><button class="eq-btn eq-btn-primary" type="submit">{{ trans_choice('Move it|Move them', $items->count()) }}</button></div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
