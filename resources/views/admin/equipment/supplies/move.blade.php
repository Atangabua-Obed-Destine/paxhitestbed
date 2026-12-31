@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('From the store to a lab, for example. The school still has them, only in another room.') }}</p></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-move'])
        <div class="eq-card">
            <form method="post" action="{{ route('admin.equipment.supplies.move.store') }}" class="eq-form">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                <div class="eq-grid2">
                    <div>@include('admin.equipment.supplies._place', ['label' => __('From')])</div>
                    <div><label class="t" for="to_place_id">{{ __('To') }}</label><select class="eq-select select2" id="to_place_id" name="to_place_id" required><option value="">{{ __('Choose') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('to_place_id') == $p->id)>{{ $p->name }}</option>@endforeach</select>@error('to_place_id')<span class="err">{{ $message }}</span>@enderror</div>
                </div>
                @include('admin.equipment.supplies._lines', ['mode' => 'move'])
                <div><label class="t" for="reason">{{ __('What for') }}</label><input class="eq-input" id="reason" name="reason" value="{{ old('reason') }}" maxlength="250"></div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Move them') }}</button></div>
            </form>
        </div>
    </div>
</div>
@endsection
