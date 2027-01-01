@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php $me = auth('web')->user(); $mayGive = $me->canAny(['clearance-give', 'clearance-manage']) && !$self && !$fresh; $manage = $me->can('clearance-manage'); @endphp
<style>
    .cl-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 14px; align-items: center; padding: 12px 0; border-bottom: 1px solid var(--eq-rule); } .cl-row:last-child { border-bottom: 0; }
    .cl-row b { color: var(--eq-ink); } .cl-row small { display: block; font-size: 13.5px; color: var(--eq-ink-2); overflow-wrap: anywhere; } .cl-row .where { color: var(--eq-muted); font-size: 12.5px; }
    dialog.cl-ask { width: min(460px, calc(100vw - 28px)); padding: 20px; border: 0; border-radius: 14px; color: #334155; box-shadow: 0 18px 60px rgba(24, 43, 73, .35); } dialog.cl-ask::backdrop { background: rgba(24, 43, 73, .5); }
</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4></div><div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.clearance.index') }}">{{ __('Another person') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'clearance'])
    @if($errors->any())<div class="eq-stop" role="alert" style="margin:0 0 14px;font-size:15px">{{ $errors->first() }}</div>@endif

    <div class="eq-card" style="margin-bottom:16px"><div class="eq-ent" style="border:0;padding:0">
        <span class="eq-av">@if($person['photo'])<img src="{{ $person['photo'] }}" alt="">@else{{ $person['initials'] }}@endif</span>
        <div><span class="eq-name">{{ $person['name'] }}</span><span class="eq-meta">{{ $person['role'] }}{{ $person['code'] ? ', ' . $person['code'] : '' }}</span>
            <div class="eq-pills">@unless($person['active'])<span class="eq-pill muted">{{ __('No longer active') }}</span>@endunless
                @if($last)<span class="eq-pill good">{{ __('Cleared on :date, :no', ['date' => $last->created_at->format('d/m/Y'), 'no' => $last->number()]) }}</span>@endif</div></div>
    </div>
    @if($last)<div class="eq-acts"><a class="eq-btn eq-btn-primary eq-btn-sm" target="_blank" href="{{ route('admin.equipment.clearance.paper', $last->id) }}"><i class="fas fa-print"></i> {{ __('Print the clearance') }}</a></div>@endif
    </div>

    <div class="eq-two">
        <div class="eq-card">
            <h5 class="eq-h">{{ $open->isEmpty() ? __('Nothing left') : trans_choice(':count thing to settle|:count things to settle', $open->count(), ['count' => $open->count()]) }}</h5>
            @forelse($open as $r)
            <div class="cl-row"><span><b>{{ $r['what'] }}</b><small>{{ $r['shown'] }}@if($r['shown_amount']), <b>{{ number_format($r['shown_amount']) }} FCFA</b>@endif</small><small class="where">{{ $r['where'] }}</small></span>
                <span>@if($r['link'])<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ $r['link'] }}">{{ __('Settle') }}</a>@endif</span></div>
            @empty
            <div class="eq-flash ok" style="margin:0">{{ $person['type'] === 'student' ? __('No borrowed item, no library book, no shop money, no hostel room and no school fees.') : __('No borrowed item, no library book, no shop money, no room or item to answer for, and no salary advance.') }}</div>
            @endforelse
            @if($open->isNotEmpty())<p class="eq-hint">{{ __('Each line goes away by itself once it is settled where it belongs. Then open this page again.') }}</p>@endif
        </div>

        <div style="display:grid;gap:16px;min-width:0">
        @if($self)<div class="eq-info">{{ __('This is you. Somebody else gives you your clearance.') }}</div>
        @elseif($mayGive && $open->isNotEmpty() && !$manage)<div class="eq-info">{{ __('The clearance can be given when everything on the list is settled. Only the person who manages clearances can let somebody go before that.') }}</div>
        @elseif($mayGive)
        <form method="post" action="{{ route('admin.equipment.clearance.store', [$person['type'], $person['id']]) }}" class="eq-card eq-form" id="cl" style="max-width:none">@csrf
            <h5 class="eq-h" style="margin:0">{{ $open->isEmpty() ? __('Give the clearance') : __('Let this person go all the same') }}</h5>
            <div><label class="t" for="cl-r">{{ __('Why do they leave?') }}</label><select class="eq-select" id="cl-r" name="reason" required><option value="">{{ __('Choose') }}</option>@foreach($reasons as $k => $v)<option value="{{ $k }}" @selected(old('reason') === $k)>{{ $v }}</option>@endforeach</select></div>
            @if($open->isNotEmpty())<div><label class="t" for="cl-b">{{ __('Why may they go with things still open?') }}</label><input class="eq-input" id="cl-b" name="because" minlength="5" maxlength="250" required value="{{ old('because') }}"><span class="help">{{ __('It is written on the paper, with the list.') }}</span></div>@endif
            <div><label class="t" for="cl-n">{{ __('Note') }} ({{ __('optional') }})</label><input class="eq-input" id="cl-n" name="note" maxlength="250" value="{{ old('note') }}"></div>
            <div><button class="eq-btn {{ $open->isEmpty() ? 'eq-btn-good' : 'eq-btn-bad' }}" type="submit">{{ __('Check and give') }}</button></div>
            <dialog class="cl-ask" id="cl-ask" aria-labelledby="cl-t"><h5 id="cl-t" style="margin:0 0 10px;font-size:19px;color:#182b49">{{ __('Give :name a clearance?', ['name' => $person['name']]) }}</h5>
                <p>{{ $open->isEmpty() ? __('Nothing is left. The paper gets a number and your name.') : trans_choice(':count thing is still open. It stays in the system under this name, and the paper says so.|:count things are still open. They stay in the system under this name, and the paper says so.', $open->count(), ['count' => $open->count()]) }}</p>
                <div style="display:flex;gap:8px;justify-content:flex-end"><button class="eq-btn eq-btn-ghost" type="button" id="cl-no">{{ __('Go back') }}</button><button class="eq-btn eq-btn-good" type="button" id="cl-yes">{{ __('Yes, give it') }}</button></div></dialog>
        </form>
        @endif
        @if($last && $manage)
        <details class="eq-card eq-act" @if($errors->has('why')) open @endif><summary>{{ __('Cancel clearance :no', ['no' => $last->number()]) }}</summary>
            <form method="post" action="{{ route('admin.equipment.clearance.undo', $last->id) }}" class="eq-form">@csrf<div><label class="t" for="cl-w">{{ __('Why?') }}</label><input class="eq-input" id="cl-w" name="why" minlength="5" maxlength="250" required value="{{ old('why') }}"></div><div><button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Cancel it') }}</button></div></form></details>
        @endif
        @if($before->count() > ($last ? 1 : 0))
        <div class="eq-card"><h5 class="eq-h">{{ __('Earlier') }}</h5>@foreach($before->where('id', '<>', $last?->id) as $c)<div style="padding:8px 0;border-bottom:1px solid var(--eq-rule);font-size:14px"><b>{{ $c->number() }}</b>, {{ $c->created_at->format('d/m/Y') }}, {{ $c->giver?->name }}@if($c->undone_at)<small style="display:block;color:var(--eq-bad)">{{ __('Cancelled on :date by :name: :why', ['date' => $c->undone_at->format('d/m/Y'), 'name' => $c->undoer?->name, 'why' => $c->undo_reason]) }}</small>@endif</div>@endforeach</div>
        @endif
        </div>
    </div>
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const f = document.getElementById('cl'), d = document.getElementById('cl-ask'); let sure = false;
    if (f) {
        f.addEventListener('submit', e => { if (sure) return; e.preventDefault(); e.stopImmediatePropagation(); d.showModal(); }, true);
        document.getElementById('cl-no').onclick = () => d.close();
        document.getElementById('cl-yes').onclick = e => { sure = true; e.target.disabled = true; d.close(); f.requestSubmit ? f.requestSubmit() : f.submit(); };
    }
    // Back from settling something: show the list as it is now.
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
});
</script>
@endsection
