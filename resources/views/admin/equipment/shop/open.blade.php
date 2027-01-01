@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('One till for each seller. Everything you sell until you close it is counted on it.') }}</p></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-till'])
    @if(!$items)<div class="eq-info" style="margin-bottom:14px">{{ __('The shop has no item to sell yet.') }} @can('shop-manage')<a href="{{ route('admin.equipment.shop.items.create') }}"><b>{{ __('Add the first item') }}</b></a>@endcan</div>@endif
    <div class="eq-card"><form method="post" action="{{ route('admin.equipment.shop.tills.open.store') }}" class="eq-form">@csrf
        <div><label class="t" for="place_id">{{ __('Where are you selling from?') }}</label><select class="eq-select select2" id="place_id" name="place_id" required><option value="">{{ __('Choose') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id', $usual ?: ($places->count() === 1 ? $p->id : null)) == $p->id)>{{ $p->name }}</option>@endforeach</select><span class="help">{{ __('The items you sell leave the stock of this room.') }} @if($places->isEmpty()) @can('equipment-manage')<a href="{{ route('admin.equipment.places.index') }}">{{ __('Add a room first') }}</a>@else{{ __('There is no room yet. Ask the administration to add one.') }}@endcan @endif</span></div>
        <div><label class="t" for="opening_change">{{ __('Change already in the drawer, in FCFA') }}</label><input class="eq-input" id="opening_change" name="opening_change" inputmode="numeric" value="{{ old('opening_change', '0') }}" required style="max-width:240px"><span class="help">{{ __('Coins and notes you start with, before the first sale. Write 0 if the drawer is empty.') }}</span></div>
        @error('refused')<span class="err" role="alert">{{ $message }}</span>@enderror
        <div><button class="eq-btn eq-btn-good" type="submit"><i class="fas fa-cash-register"></i> {{ __('Open the till') }}</button></div>
    </form></div>
</div></div>
@endsection
