@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.index') }}">{{ __('All supplies') }}</a></div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'supply-add'])
        <div class="eq-card">
            <form method="post" action="{{ $supply->exists ? route('admin.equipment.supplies.update', $supply->id) : route('admin.equipment.supplies.store') }}" class="eq-form">
                @csrf @if($supply->exists) @method('PUT') @endif
                <div class="eq-grid2">
                    <div><label class="t" for="name">{{ __('What is it?') }}</label><input class="eq-input" id="name" name="name" value="{{ old('name', $supply->name) }}" maxlength="150" required placeholder="{{ __('A4 paper') }}">@error('name')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><label class="t" for="unit">{{ __('Counted in') }}</label><input class="eq-input" id="unit" name="unit" list="eq-units" value="{{ old('unit', $supply->unit) }}" maxlength="40" required placeholder="{{ __('ream, box, litre, piece') }}"><datalist id="eq-units">@foreach($units as $u)<option value="{{ $u }}">@endforeach</datalist><span class="help">{{ __('Use the smallest thing you give out. If you give single gloves, count gloves, not boxes.') }}</span>@error('unit')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><label class="t" for="kind">{{ __('Kind') }}</label><input class="eq-input" id="kind" name="kind" list="eq-kinds" value="{{ old('kind', $supply->kind ?? request('kind')) }}" maxlength="80" placeholder="{{ __('Stationery, Cleaning, Nursing lab') }}"><datalist id="eq-kinds">@foreach($kinds as $k)<option value="{{ $k }}">@endforeach</datalist></div>
                    <div><label class="t" for="least">{{ __('Warn me when this many are left') }}</label><input class="eq-input" id="least" name="least" type="number" min="0" step="0.01" value="{{ old('least', $supply->least) }}"><span class="help">{{ __('In all rooms together. Empty: no warning.') }}</span>@error('least')<span class="err">{{ $message }}</span>@enderror</div>
                </div>
                <label class="eq-check"><input type="checkbox" name="expires" value="1" @checked(old('expires', $supply->expires))> {{ __('It has an expiry date') }}</label>

                @unless($supply->exists)
                <fieldset>
                    <legend>{{ __('What is on the shelf today') }}</legend>
                    <div class="eq-grid2">
                        <div><label class="t" for="quantity">{{ __('How many') }}</label><input class="eq-input" id="quantity" name="quantity" inputmode="decimal" value="{{ old('quantity') }}"><span class="help">{{ __('Leave it empty if there is none.') }}</span>@error('quantity')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="place">{{ __('In which store or room') }}</label><select class="eq-select select2" id="place" name="place_id"><option value="">{{ __('Choose') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id', request('place', $places->count() === 1 ? $p->id : null)) == $p->id)>{{ $p->name }}</option>@endforeach</select></div>
                        <div><label class="t" for="expiry">{{ __('Expiry date, if it has one') }}</label><input class="eq-input" id="expiry" type="date" name="expiry" value="{{ old('expiry') }}">@error('expiry')<span class="err">{{ $message }}</span>@enderror</div>
                    </div>
                </fieldset>
                @endunless

                <fieldset>
                    <legend>{{ __('For the accountant') }}</legend>
                    <div class="eq-grid2">
                        <div><label class="t" for="last_cost">{{ __('Price of one, in FCFA') }}</label><input class="eq-input" id="last_cost" name="last_cost" type="number" min="0" step="0.01" value="{{ old('last_cost', $supply->last_cost) }}"><span class="help">{{ __('A note. The next delivery changes it.') }}</span></div>
                        <div><label class="t" for="expense_category_id">{{ __('Expense category for its bills') }}</label><select class="eq-select select2" id="expense_category_id" name="expense_category_id"><option value="">{{ __('Decide later') }}</option>@foreach($categories as $h => $items)<optgroup label="{{ $h }}">@foreach($items as $c)<option value="{{ $c['id'] }}" @selected(old('expense_category_id', $supply->expense_category_id) == $c['id'])>{{ $c['title'] }}</option>@endforeach</optgroup>@endforeach</select></div>
                    </div>
                </fieldset>
                <div><label class="t" for="notes">{{ __('Notes') }}</label><input class="eq-input" id="notes" name="notes" value="{{ old('notes', $supply->notes) }}" maxlength="500"></div>
                @if($supply->exists)<div><label class="eq-check"><input type="checkbox" name="status" value="1" @checked(old('status', $supply->status))> {{ __('Still used') }}</label>@error('status')<span class="err">{{ $message }}</span>@enderror</div>@endif
                <div class="eq-inline">
                    <button class="eq-btn eq-btn-primary" type="submit">{{ $supply->exists ? __('Save') : __('Add') }}</button>
                    @unless($supply->exists)<button class="eq-btn eq-btn-ghost" type="submit" name="another" value="1">{{ __('Add, then another one') }}</button>@endunless
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
