@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<style>
    .sh-row { display: grid; grid-template-columns: 110px 150px minmax(0, 1fr); gap: 8px; align-items: start; padding: 7px 0; }
    .sh-row.h { padding: 0; font-size: 12.5px; font-weight: 600; color: var(--eq-muted); } .sh-row .last { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; min-height: 42px; font-size: 14px; } .sh-row .last .eq-input { width: 110px; }
    @media (max-width: 575px) { .sh-row { grid-template-columns: 1fr 1fr; border-bottom: 1px solid var(--eq-rule); } .sh-row .last { grid-column: 1 / -1; } .sh-row.h span:last-child { display: none; } }
</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4></div><div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.items.index') }}">{{ __('All items') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-items'])
    <div class="eq-card"><form method="post" action="{{ $product ? route('admin.equipment.shop.items.update', $product->id) : route('admin.equipment.shop.items.store') }}" class="eq-form">@csrf @if($product) @method('PUT') @endif
        <div><label class="t" for="name">{{ __('What is it?') }}</label><input class="eq-input" id="name" name="name" maxlength="110" required value="{{ old('name', $product?->name) }}" placeholder="{{ __('School T-shirt') }}">@error('name')<span class="err">{{ $message }}</span>@enderror</div>
        <div>
            <div class="sh-row h"><span>{{ __('Size') }}</span><span>{{ __('Price, in FCFA') }}</span><span>{{ __('How many are there today') }}</span></div>
            <div id="sh-rows">@foreach($rows as $i => $r)@include('admin.equipment.shop._row', ['i' => $i, 'r' => $r])@endforeach</div>
            <template id="sh-tpl">@include('admin.equipment.shop._row', ['i' => '__i__', 'r' => []])</template>
            <div class="eq-inline" style="margin-top:8px"><button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" id="sh-add"><i class="fas fa-plus"></i> {{ __('Add a size') }}</button><button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" id="sh-all">{{ __('S, M, L, XL, XXL') }}</button></div>
            <span class="help">{{ __('No sizes? Leave the size empty and keep one line.') }}</span>
        </div>
        <div class="eq-grid2">
            <div><label class="t" for="place_id">{{ __('The items counted today are in') }}</label><select class="eq-select select2" id="place_id" name="place_id"><option value="">{{ __('Choose') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id', $places->count() === 1 ? $p->id : null) == $p->id)>{{ $p->name }}</option>@endforeach</select><span class="help">{{ __('Only if you wrote how many there are.') }}</span></div>
            <div><label class="t" for="least">{{ __('Warn me when this many are left of a size') }}</label><input class="eq-input" id="least" type="number" min="0" name="least" value="{{ old('least', $least) }}"></div>
        </div>
        @if($product)<label class="eq-check"><input type="checkbox" name="status" value="1" @checked(old('_token') ? old('status') : $product->status)> {{ __('The shop sells it') }}</label>@endif
        @error('refused')<span class="err" role="alert">{{ $message }}</span>@enderror
        <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Save') }}</button></div>
    </form>
    @if($product)<div class="eq-acts"><details class="eq-act"><summary>{{ __('Remove from the shop') }}</summary><p class="eq-hint" style="margin:0 0 8px">{{ __('Only if it was never sold. What is left stays in the store.') }}</p><form method="post" action="{{ route('admin.equipment.shop.items.destroy', $product->id) }}">@csrf @method('DELETE')<button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Yes, remove it') }}</button></form></details></div>@endif
    </div>
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const rows = document.getElementById('sh-rows'), tpl = document.getElementById('sh-tpl'); let n = {{ count($rows) + 1 }};
    const add = size => { const d = document.createElement('div'); d.innerHTML = tpl.innerHTML.replaceAll('__i__', n++); const r = d.querySelector('.sh-row'); const first = rows.querySelector('[data-price]'); r.querySelector('[data-size]').value = size || ''; if (first && first.value) r.querySelector('[data-price]').value = first.value; rows.appendChild(r); return r; };
    rows.addEventListener('click', e => { if (e.target.closest('[data-drop]')) e.target.closest('.sh-row').remove(); });
    document.getElementById('sh-add').onclick = () => add('').querySelector('[data-size]').focus();
    document.getElementById('sh-all').onclick = () => {
        const has = [...rows.querySelectorAll('[data-size]')];
        ['S', 'M', 'L', 'XL', 'XXL'].forEach(z => { if (has.some(i => i.value.trim().toUpperCase() === z)) return; const free = has.find(i => !i.value.trim() && !i.closest('.sh-row').querySelector('[data-id]').value); free ? free.value = z : add(z); });
    };
});
</script>
@endsection
