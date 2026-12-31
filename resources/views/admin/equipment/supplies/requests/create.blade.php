@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Somebody approves it, then you collect it at the store.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.index', ['mine' => 1]) }}">{{ __('My requests') }}</a></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-ask'])
        <div class="eq-card">
            @if($supplies->isEmpty())<div class="eq-empty">{{ __('The store has not put its supplies in the system yet, so there is nothing to choose from.') }}</div>
            @else
            <form method="post" action="{{ route('admin.equipment.supplies.requests.store') }}" class="eq-form">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                @include('admin.equipment.supplies._lines', ['mode' => 'ask'])
                <div><label class="t" for="purpose">{{ __('What is it for?') }}</label><input class="eq-input" id="purpose" name="purpose" value="{{ old('purpose') }}" maxlength="250" required placeholder="{{ __('Practical class, Nursing year 2') }}">@error('purpose')<span class="err">{{ $message }}</span>@enderror</div>
                <div class="eq-grid2">
                    <div><label class="t" for="department_id">{{ __('For which department') }}</label><select class="eq-select select2" id="department_id" name="department_id"><option value="">{{ __('For myself') }}</option>@foreach($departments as $d)<option value="{{ $d->id }}" @selected(old('department_id', $me->department_id) == $d->id)>{{ $d->title }}</option>@endforeach</select></div>
                    <div><label class="t" for="needed_on">{{ __('Needed on') }}</label><input class="eq-input" type="date" id="needed_on" name="needed_on" value="{{ old('needed_on') }}" min="{{ today()->toDateString() }}">@error('needed_on')<span class="err">{{ $message }}</span>@enderror</div>
                </div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Send the request') }}</button></div>
            </form>
            @endif
        </div>
    </div>
</div>
@endsection
