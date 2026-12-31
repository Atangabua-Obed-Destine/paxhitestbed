@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">{{ $item->exists ? __('A change of room or person is kept in its history.') : __('One item, or many alike at once.') }}</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.index') }}">{{ __('Back to the list') }}</a>
            </div>
        </div>

        @unless($item->exists)@include('admin.equipment._guide', ['topic' => 'add'])@endunless

        <div class="eq-card">
            <form method="post" action="{{ $item->exists ? route('admin.equipment.items.update', $item->id) : route('admin.equipment.items.store') }}" class="eq-form" novalidate>
                @csrf
                @if($item->exists) @method('PUT') @endif

                <fieldset>
                    <legend>{{ __('What it is') }}</legend>
                    <div class="eq-grid2">
                        <div>
                            <label class="t" for="name">{{ __('Name') }} <span style="color:var(--eq-bad)">*</span></label>
                            <input class="eq-input" id="name" name="name" value="{{ old('name', $item->name) }}" required maxlength="150" placeholder="{{ __('HP ProBook laptop') }}">
                            @error('name')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        <div>
                            <label class="t" for="category">{{ __('Kind') }}</label>
                            <input class="eq-input" id="category" name="category" list="eq-kinds" value="{{ old('category', $item->category) }}" maxlength="80" placeholder="{{ __('Laptop, projector, chair...') }}">
                            <datalist id="eq-kinds">@foreach($kinds as $k)<option value="{{ $k }}">@endforeach</datalist>
                            <span class="help">{{ __('Use the same word for the same kind, so they are counted together.') }}</span>
                        </div>
                    </div>
                    <div class="eq-grid2">
                        @unless($item->exists)
                        <div>
                            <label class="t" for="how_many">{{ __('How many alike') }}</label>
                            <input class="eq-input" type="number" id="how_many" name="how_many" min="1" max="300" value="{{ old('how_many', 1) }}">
                            <span class="help">{{ __('Each one gets its own code and sticker.') }}</span>
                            @error('how_many')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        @endunless
                        <div>
                            <label class="t" for="code">{{ $item->exists ? __('Code') : __('First code') }}@if($item->exists) <span style="color:var(--eq-bad)">*</span>@endif</label>
                            <input class="eq-input" id="code" name="code" value="{{ old('code', $item->code) }}" @if($item->exists) required @endif maxlength="40" style="text-transform:uppercase" placeholder="{{ $item->exists ? 'PRJ-003' : __('Leave empty: the system gives it') }}">
                            <span class="help">{{ $item->exists ? __('It is what the desk scans. After changing it, print the sticker again.') : __('For example LAP-001. Leave it empty unless your items already carry codes.') }}</span>
                            @error('code')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        <div>
                            <label class="t" for="brand">{{ __('Brand and model') }}</label>
                            <input class="eq-input" id="brand" name="brand" value="{{ old('brand', $item->brand) }}" maxlength="120">
                        </div>
                        @if($item->exists)
                        <div>
                            <label class="t" for="serial_number">{{ __('Serial number') }}</label>
                            <input class="eq-input" id="serial_number" name="serial_number" value="{{ old('serial_number', $item->serial_number) }}" maxlength="120">
                            @error('serial_number')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        @endif
                        <div>
                            <label class="t" for="condition">{{ __('Condition') }}</label>
                            <select class="eq-select" id="condition" name="condition"><option value="">{{ __('Not said') }}</option>@foreach($conditions as $k => $v)<option value="{{ $k }}" @selected(old('condition', $item->condition) === $k)>{{ $v }}</option>@endforeach</select>
                        </div>
                    </div>
                    @unless($item->exists)
                    <div>
                        <label class="t" for="serials">{{ __('Serial numbers') }}</label>
                        <textarea class="eq-textarea" id="serials" name="serials" placeholder="{{ __('One on each line') }}">{{ old('serials') }}</textarea>
                        <span class="help">{{ __('The first line goes to the first item, and so on. You can fill them later.') }}</span>
                    </div>
                    @endunless
                </fieldset>

                <fieldset>
                    <legend>{{ __('Where it is') }}</legend>
                    <div class="eq-grid2">
                        <div>
                            <label class="t" for="place_id">{{ __('Room or lab') }}</label>
                            <select class="eq-select select2" id="place_id" name="place_id"><option value="">{{ __('No room yet') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id', $item->place_id) == $p->id)>{{ $p->name }}</option>@endforeach</select>
                            <span class="help">{{ __('Not in the list?') }} <a href="{{ route('admin.equipment.places.index') }}">{{ __('Add the room') }}</a></span>
                        </div>
                        <div>
                            <label class="t" for="keeper_id">{{ __('Person responsible') }}</label>
                            <select class="eq-select select2" id="keeper_id" name="keeper_id"><option value="">{{ __('Whoever looks after the room') }}</option>@foreach($staff as $u)<option value="{{ $u->id }}" @selected(old('keeper_id', $item->keeper_id) == $u->id)>{{ $u->name }}{{ $u->staff_id ? ' (' . $u->staff_id . ')' : '' }}</option>@endforeach</select>
                            <span class="help">{{ __('Choose someone only when this item is in their own care, like an office laptop.') }}</span>
                        </div>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>{{ __('Lending') }}</legend>
                    <label class="eq-check"><input type="hidden" name="lendable" value="0"><input type="checkbox" id="lendable" name="lendable" value="1" @checked(old('lendable', $item->lendable))> {{ __('Can be lent: people sign it out and bring it back') }}</label>
                    <div id="eq-lending" style="display:grid;gap:14px">
                        <label class="eq-check"><input type="hidden" name="students_may_borrow" value="0"><input type="checkbox" name="students_may_borrow" value="1" @checked(old('students_may_borrow', $item->students_may_borrow))> {{ __('Students may borrow it') }}</label>
                        <div>
                            <label class="t" for="desk_id">{{ __('Lent from') }}</label>
                            <select class="eq-select" id="desk_id" name="desk_id">
                                <option value="">{{ __('Any desk') }}</option>
                                @foreach($desks as $d)<option value="{{ $d->id }}" @selected(old('desk_id', $item->desk_id) == $d->id)>{{ $d->name }}</option>@endforeach
                            </select>
                            <span class="help">{{ __('Printed on the sticker: "Return to the ...".') }}</span>
                        </div>
                        <div>
                            <label class="t" for="accessories">{{ __('What goes with it') }}</label>
                            <textarea class="eq-textarea" id="accessories" name="accessories" maxlength="1000" placeholder="{{ __("Power cable\nRemote\nHDMI cable\nCarry bag") }}">{{ old('accessories', implode("\n", $item->accessoryList())) }}</textarea>
                            <span class="help">{{ __('One per line. The desk lists them when lending and ticks them off when the item comes back.') }}</span>
                        </div>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>{{ __('Buying it') }}</legend>
                    <div class="eq-grid2">
                        <div><label class="t" for="bought_on">{{ __('Date bought') }}</label><input class="eq-input" type="date" id="bought_on" name="bought_on" max="{{ today()->toDateString() }}" value="{{ old('bought_on', optional($item->bought_on)->toDateString()) }}">@error('bought_on')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="cost">{{ __('Cost of one item') }}</label><input class="eq-input" type="number" min="0" step="1" id="cost" name="cost" value="{{ old('cost', $item->cost !== null ? (float) $item->cost : '') }}"><span class="help">{{ __('Only a note: it does not record a payment.') }}</span>@error('cost')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="supplier">{{ __('Bought from') }}</label><input class="eq-input" id="supplier" name="supplier" value="{{ old('supplier', $item->supplier) }}" maxlength="150"></div>
                        <div><label class="t" for="warranty_until">{{ __('Warranty until') }}</label><input class="eq-input" type="date" id="warranty_until" name="warranty_until" value="{{ old('warranty_until', optional($item->warranty_until)->toDateString()) }}">@error('warranty_until')<span class="err">{{ $message }}</span>@enderror</div>
                    </div>
                </fieldset>

                <div class="eq-grid2">
                    @if($item->exists)
                    <div>
                        <label class="t" for="state">{{ __('State') }}</label>
                        <select class="eq-select" id="state" name="state">
                            @foreach($states as $k => $v)<option value="{{ $k }}" @selected(old('state', $item->state) === $k)>{{ $v }}</option>@endforeach
                        </select>
                        @error('state')<span class="err">{{ $message }}</span>@enderror
                    </div>
                    @else
                    <input type="hidden" name="state" value="active">
                    @endif
                    @if($assets->count())
                    <div>
                        <label class="t" for="fixed_asset_id">{{ __('Asset register entry') }}</label>
                        <select class="eq-select select2" id="fixed_asset_id" name="fixed_asset_id">
                            <option value="">{{ __('Not linked') }}</option>
                            @foreach($assets as $a)<option value="{{ $a->id }}" @selected(old('fixed_asset_id', $item->fixed_asset_id) == $a->id)>{{ $a->asset_code }} {{ $a->name }}</option>@endforeach
                        </select>
                    </div>
                    @endif
                </div>

                <div>
                    <label class="t" for="notes">{{ __('Notes') }}</label>
                    <textarea class="eq-textarea" id="notes" name="notes" maxlength="2000" placeholder="{{ __('Anything the next person should know') }}">{{ old('notes', $item->notes) }}</textarea>
                </div>

                <div class="eq-inline">
                    <button class="eq-btn eq-btn-primary" type="submit">{{ $item->exists ? __('Save') : __('Add') }}</button>
                    <a class="eq-btn eq-btn-ghost" href="{{ route('admin.equipment.items.index') }}">{{ __('Cancel') }}</a>
                </div>
            </form>

            @if($item->exists)
            <form method="post" action="{{ route('admin.equipment.items.destroy', $item->id) }}" style="margin-top:22px;padding-top:16px;border-top:1px solid var(--eq-rule)" onsubmit="return confirm(@json(__('Remove :code from the list? Its history is kept.', ['code' => $item->code])))">
                @csrf @method('DELETE')
                <button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Remove from the list') }}</button>
                <span class="eq-hint" style="margin-left:8px">{{ __('For something entered by mistake. If the school no longer uses it, set its state to "Out of service" instead.') }}</span>
            </form>
            @endif
        </div>
    </div>
</div>
@endsection

@section('page_js')
<script>
{
    // The lending details only matter for things that are lent.
    const on = document.getElementById('lendable'), box = document.getElementById('eq-lending');
    const sync = () => { box.style.display = on.checked ? 'grid' : 'none'; };
    on.addEventListener('change', sync); sync();
}
</script>
@endsection
