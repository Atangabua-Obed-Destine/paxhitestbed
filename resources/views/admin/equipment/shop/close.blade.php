@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<style>.sh-count { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 9px 14px; } .sh-count label { display: grid; grid-template-columns: 66px minmax(0, 1fr); align-items: center; gap: 8px; margin: 0; font-weight: 600; color: var(--eq-ink); } .sh-count .n { text-align: right; }</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Open since :when, :n.', ['when' => $till->opened_at->format('d/m/Y H:i'), 'n' => trans_choice('{0} no sale|{1} 1 sale|[2,*] :count sales', $count, ['count' => $count])]) }}</p></div>
        @unless($till->isStale())<div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.sell') }}">{{ __('Back to selling') }}</a></div>@endunless</div>
    @if($till->isStale())<div class="eq-stop" style="margin:0 0 14px">{{ __('This till is still open from :day. Count it and close it, then open a new one for today.', ['day' => $till->opened_at->format('d/m/Y')]) }}</div>@endif
    @include('admin.equipment._guide', ['topic' => 'shop-till'])
    <div class="eq-card"><form method="post" action="{{ route('admin.equipment.shop.tills.close.store') }}" class="eq-form" id="sh-close">@csrf
        <div><span class="t" style="display:block;margin-bottom:8px;font-size:13px;font-weight:600;color:var(--eq-ink)">{{ __('How many of each are in the drawer? Count everything, also the change you started with.') }}</span>
            <div class="sh-count">@foreach(\App\Models\Shop\Till::NOTES as $n)<label><span class="n">{{ number_format($n) }}</span><input class="eq-input" name="notes[{{ $n }}]" data-note="{{ $n }}" inputmode="numeric" maxlength="6" value="{{ old("notes.$n") }}"></label>@endforeach</div></div>
        <div><label class="t" for="counted_cash">{{ __('Cash in the drawer, in FCFA') }}</label><input class="eq-input" id="counted_cash" name="counted_cash" inputmode="numeric" maxlength="20" value="{{ old('counted_cash') }}" style="max-width:240px;font-size:20px;font-weight:700"><span class="help">{{ __('It adds up by itself from the boxes above. You can also write only this total.') }}</span></div>
        <div><label class="t" for="close_note">{{ __('Something to say about it') }}</label><input class="eq-input" id="close_note" name="close_note" maxlength="500" value="{{ old('close_note') }}" placeholder="{{ __('Optional') }}"></div>
        @error('refused')<span class="err" role="alert">{{ $message }}</span>@enderror
        <div class="eq-info">{{ __('After closing you see if it is right. A closed till cannot be opened again; you open a new one to sell more.') }}</div>
        <div><button class="eq-btn eq-btn-primary" type="submit"><i class="fas fa-lock"></i> {{ __('Close the till') }}</button></div>
    </form></div>
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const boxes = [...document.querySelectorAll('[data-note]')], sum = document.getElementById('counted_cash');
    const add = () => { const any = boxes.some(b => b.value.trim() !== ''); sum.readOnly = any; if (any) sum.value = boxes.reduce((t, b) => t + (parseInt(b.value, 10) || 0) * b.dataset.note, 0).toLocaleString('en-US'); };
    boxes.forEach(b => b.addEventListener('input', () => { add(); if (boxes.every(x => x.value.trim() === '')) sum.value = ''; })); add();
});
</script>
@endsection
