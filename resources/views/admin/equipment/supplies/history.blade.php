@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Everything that came in and went out. Nothing here can be changed or erased.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.export', ['what' => 'history'] + request()->only('kind', 'supply', 'place', 'department', 'from', 'to')) }}" download><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a></div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'supply-history'])
        @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        <form method="get" class="eq-filters">
            <select class="eq-select" name="kind" aria-label="{{ __('What happened') }}"><option value="">{{ __('Everything') }}</option>@foreach(\App\Models\Supply\Movement::kindLabels() as $k => $l)<option value="{{ $k }}" @selected(request('kind') === $k)>{{ $l }}</option>@endforeach</select>
            <select class="eq-select" style="max-width:220px" name="supply" aria-label="{{ __('Supply') }}"><option value="">{{ __('Every supply') }}</option>@foreach($supplies as $s)<option value="{{ $s->id }}" @selected(request('supply') == $s->id)>{{ $s->name }}</option>@endforeach</select>
            <select class="eq-select" style="max-width:220px" name="department" aria-label="{{ __('Department') }}"><option value="">{{ __('Every department') }}</option>@foreach($departments as $d)<option value="{{ $d->id }}" @selected(request('department') == $d->id)>{{ $d->title }}</option>@endforeach</select>
            <select class="eq-select" name="place" aria-label="{{ __('Room') }}"><option value="">{{ __('Every room') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(request('place') == $p->id)>{{ $p->name }}</option>@endforeach</select>
            <input class="eq-input" type="date" name="from" value="{{ request('from') }}" aria-label="{{ __('From') }}" title="{{ __('From') }}"><input class="eq-input" type="date" name="to" value="{{ request('to') }}" aria-label="{{ __('To') }}" title="{{ __('To') }}">
            <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
        </form>
        @include('admin.equipment.supplies._book')
    </div>
</div>
@endsection
