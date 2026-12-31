@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.places.show', $place->id) }}">{{ __('Back to the room') }}</a></div>
        </div>
        <div class="eq-card">
            <form method="post" action="{{ route('admin.equipment.places.update', $place->id) }}" class="eq-form">
                @csrf @method('PUT')
                @include('admin.equipment.places._fields')
                <div>
                    <label class="eq-check"><input type="hidden" name="status" value="0"><input type="checkbox" name="status" value="1" @checked(old('status', $place->status))> {{ __('In use') }}</label>
                    @error('status')<span class="err">{{ $message }}</span>@enderror
                </div>
                <div class="eq-inline"><button class="eq-btn eq-btn-primary" type="submit">{{ __('Save') }}</button></div>
            </form>
            @if(!$place->items_count)
            <form method="post" action="{{ route('admin.equipment.places.destroy', $place->id) }}" style="margin-top:22px;padding-top:16px;border-top:1px solid var(--eq-rule)" onsubmit="return confirm(@json(__('Remove :room?', ['room' => $place->name])))">
                @csrf @method('DELETE')
                <button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Remove this room') }}</button>
            </form>
            @endif
        </div>
    </div>
</div>
@endsection
