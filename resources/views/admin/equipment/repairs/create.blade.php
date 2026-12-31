@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Until it is back, nobody can borrow it.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.repairs.index') }}">{{ __('All repairs') }}</a></div>
        </div>
        <div class="eq-card">
            <form method="post" action="{{ route('admin.equipment.repairs.store') }}" class="eq-form">
                @csrf
                <div>
                    <label class="t" for="item_id">{{ __('Item') }} <span style="color:var(--eq-bad)">*</span></label>
                    <select class="eq-select select2" id="item_id" name="item_id" required><option value="">{{ __('Choose the item') }}</option>@foreach($items as $i)<option value="{{ $i->id }}" @selected(old('item_id', $chosen) == $i->id)>{{ $i->code }} {{ $i->name }}</option>@endforeach</select>
                    <span class="help">{{ __('An item that is signed out is not here: check it in at the desk first.') }}</span>
                    @error('item_id')<span class="err">{{ $message }}</span>@enderror
                </div>
                <div>
                    <label class="t" for="problem">{{ __('What is wrong with it') }} <span style="color:var(--eq-bad)">*</span></label>
                    <textarea class="eq-textarea" id="problem" name="problem" maxlength="500" required placeholder="{{ __('The screen stays black') }}">{{ old('problem') }}</textarea>
                    @error('problem')<span class="err">{{ $message }}</span>@enderror
                </div>
                <div>
                    <label class="t" for="sent_to">{{ __('Who is repairing it') }}</label>
                    <input class="eq-input" id="sent_to" name="sent_to" value="{{ old('sent_to') }}" maxlength="150" placeholder="{{ __('The ICT office, or the name of the shop') }}">
                </div>
                <div class="eq-grid2">
                    <div><label class="t" for="sent_on">{{ __('Day it goes') }}</label><input class="eq-input" type="date" id="sent_on" name="sent_on" max="{{ today()->toDateString() }}" value="{{ old('sent_on', today()->toDateString()) }}" required>@error('sent_on')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><label class="t" for="expected_on">{{ __('Expected back') }}</label><input class="eq-input" type="date" id="expected_on" name="expected_on" value="{{ old('expected_on') }}">@error('expected_on')<span class="err">{{ $message }}</span>@enderror</div>
                </div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Send for repair') }}</button></div>
            </form>
        </div>
    </div>
</div>
@endsection
