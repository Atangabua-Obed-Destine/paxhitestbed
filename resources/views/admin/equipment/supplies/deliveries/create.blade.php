@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Count what came before you write it. It goes into the stock at once; the money is a separate step.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.deliveries.index') }}">{{ __('All deliveries') }}</a></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-receive'])
        <div class="eq-card">
            <form method="post" action="{{ route('admin.equipment.supplies.deliveries.store') }}" class="eq-form" style="max-width:900px">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                <div class="eq-grid2">
                    <div>@include('admin.equipment.supplies._place', ['label' => __('Where you put it')])</div>
                    <div><label class="t" for="received_on">{{ __('Day it came') }}</label><input class="eq-input" type="date" id="received_on" name="received_on" value="{{ old('received_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required>@error('received_on')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><label class="t" for="supplier_id">{{ __('Supplier') }}</label><select class="eq-select select2" id="supplier_id" name="supplier_id"><option value="">{{ __('A shop or market, no account') }}</option>@foreach($suppliers as $s)<option value="{{ $s->id }}" @selected(old('supplier_id') == $s->id)>{{ $s->title }}</option>@endforeach</select>@can('item-supplier-create')<span class="help"><a href="{{ route('admin.item-supplier.create') }}" target="_blank">{{ __('Add a supplier') }}</a>, {{ __('then open this page again.') }}</span>@endcan</div>
                    <div><label class="t" for="reference">{{ __('Number on their invoice or delivery note') }}</label><input class="eq-input" id="reference" name="reference" value="{{ old('reference') }}" maxlength="100"></div>
                </div>
                @include('admin.equipment.supplies._lines', ['mode' => 'receive'])
                <span class="help">{{ __('Is it not in the list?') }} <a href="{{ route('admin.equipment.supplies.create') }}" target="_blank">{{ __('Add the supply first') }}</a>, {{ __('with nothing on the shelf.') }}</span>
                <div><label class="t" for="notes">{{ __('Notes') }}</label><input class="eq-input" id="notes" name="notes" value="{{ old('notes') }}" maxlength="250" placeholder="{{ __('Two boxes were open, sent back') }}"></div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Put it in stock') }}</button></div>
            </form>
        </div>
    </div>
</div>
@endsection
