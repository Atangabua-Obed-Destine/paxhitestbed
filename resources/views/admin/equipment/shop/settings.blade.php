@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-settings'])
    <div class="eq-card"><form method="post" action="{{ route('admin.equipment.shop.settings.save') }}" class="eq-form">@csrf @method('PUT')
        <div><label class="t" for="income_category_id">{{ __('Income category for the money of the shop') }}</label>
            <select class="eq-select select2" id="income_category_id" name="income_category_id"><option value="">{{ __('Not chosen yet') }}</option>@foreach($categories as $h => $items)<optgroup label="{{ $h }}">@foreach($items as $c)<option value="{{ $c['id'] }}" @selected(old('income_category_id', $setting->income_category_id) == $c['id'])>{{ $c['title'] }}</option>@endforeach</optgroup>@endforeach</select>
            <span class="help">{{ __('The list shows only categories that are under a budget line and linked to an account. For a line of its own, the accountant first adds a category such as "School shop", files it under a budget line and links it to the account for sales of goods (701).') }}</span>
            @error('income_category_id')<span class="err">{{ $message }}</span>@enderror
            @if($notReady && $setting->income_category_id)<span class="err">{{ $notReady }}</span>@endif</div>
        <div><label class="t" for="return_days">{{ __('A seller may take things back for this many days') }}</label><input class="eq-input" id="return_days" type="number" min="0" max="365" name="return_days" required value="{{ old('return_days', $setting->return_days) }}" style="max-width:140px"><span class="help">{{ __('After that, only the person who manages the shop.') }}</span>@error('return_days')<span class="err">{{ $message }}</span>@enderror</div>
        <div><label class="t" for="receipt_note">{{ __('Line at the bottom of the receipt') }}</label><input class="eq-input" id="receipt_note" name="receipt_note" maxlength="200" value="{{ old('receipt_note', $setting->receipt_note) }}" placeholder="{{ __('Keep this receipt to change the size.') }}"></div>
        <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Save') }}</button></div>
    </form></div>
</div></div>
@endsection
