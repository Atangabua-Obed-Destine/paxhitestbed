@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<style>
    .gv-item { display: grid; grid-template-columns: minmax(0, 1fr) 96px; gap: 4px 12px; align-items: center; padding: 9px 0; border-bottom: 1px solid var(--eq-rule); } .gv-item b { color: var(--eq-ink); } .gv-item small { display: block; color: var(--eq-muted); }
    .gv-item.no { opacity: .55; }
    .gv-people { display: grid; gap: 5px; margin-top: 8px; } .gv-people button { min-height: 44px; padding: 7px 11px; border: 1px solid var(--eq-line); border-radius: 8px; background: #fff; text-align: left; color: var(--eq-ink); cursor: pointer; } .gv-people small { display: block; color: var(--eq-muted); }
    .gv-who { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 9px; background: var(--eq-good-tint); } .gv-who b { color: var(--eq-ink); } .gv-who small { display: block; color: var(--eq-muted); }
    .gv-total { display: flex; justify-content: space-between; align-items: baseline; margin: 14px 0; } .gv-total b { font-size: 25px; color: var(--eq-ink); }
    dialog.gv-ask { width: min(460px, calc(100vw - 28px)); padding: 20px; border: 0; border-radius: 14px; color: #334155; box-shadow: 0 18px 60px rgba(24, 43, 73, .35); } dialog.gv-ask::backdrop { background: rgba(24, 43, 73, .5); }
    .gv-ask ul { margin: 10px 0; padding: 10px 0; list-style: none; border-top: 1px solid #eef1f6; border-bottom: 1px solid #eef1f6; max-height: 40vh; overflow-y: auto; } .gv-ask li { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; }
</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('One sheet for each person. They sell without using the system.') }}</p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.given.index') }}">{{ __('All sheets') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-events'])
    @if($errors->any())<div class="eq-stop" role="alert" style="margin:0 0 14px;font-size:15px">{{ $errors->first() }}</div>@endif
    @if($products->isEmpty())
    <div class="eq-card"><div class="eq-empty"><p>{{ __('The shop has no item to sell yet.') }}</p>@can('shop-manage')<a class="eq-btn eq-btn-primary" href="{{ route('admin.equipment.shop.items.create') }}">{{ __('Add the first item') }}</a>@else{{ __('Ask the person who manages the shop to add the items and their prices.') }}@endcan</div></div>
    @else
    <form method="post" action="{{ route('admin.equipment.shop.given.store') }}" id="gv" class="eq-two" novalidate>
        @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}"><input type="hidden" name="total" value="0"><input type="hidden" name="holder_type" value=""><input type="hidden" name="holder_id" value="">
        <div class="eq-card">
            <h5 class="eq-h">{{ __('1. What they take') }}</h5>
            <label class="eq-lbl" for="gv-place">{{ __('From which room') }}</label>
            <select class="eq-select" id="gv-place" name="place_id">@foreach($places as $p)<option value="{{ $p->id }}" @selected(old('place_id', $usual) == $p->id)>{{ $p->name }}</option>@endforeach</select>
            <div style="margin-top:10px">
            @php $i = 0; $oldRows = collect((array) old('rows'))->pluck('quantity', 'item'); @endphp
            @foreach($products as $p)@foreach($p->sizes as $s)
            <div class="gv-item" data-item="{{ $s->id }}" data-price="{{ (int) $s->sale_price }}"><label for="gvq{{ $s->id }}" style="margin:0"><b data-name>{{ $p->name }}{{ $s->size ? ', ' . $s->size : '' }}</b><small>{{ __(':n FCFA', ['n' => number_format($s->sale_price)]) }}, <span data-left></span></small></label>
                <span><input type="hidden" name="rows[{{ $i }}][item]" value="{{ $s->id }}"><input class="eq-input" id="gvq{{ $s->id }}" type="number" min="0" inputmode="numeric" name="rows[{{ $i++ }}][quantity]" value="{{ $oldRows[$s->id] ?? '' }}" placeholder="0"></span></div>
            @endforeach @endforeach
            </div>
            <div class="gv-total"><span>{{ __('To account for') }}</span><span><b id="gv-total">0</b> FCFA</span></div>
        </div>
        <div class="eq-card eq-form" style="align-self:start">
            <div><h5 class="eq-h">{{ __('2. Who takes them') }}</h5>
                <div id="gv-pick"><div class="eq-scanform"><input class="eq-input" id="gv-who" autocomplete="off" placeholder="{{ __('Scan the card, or type matricule or name') }}" aria-label="{{ __('Who takes them') }}"><button class="eq-btn eq-btn-ghost" type="button" id="gv-look">{{ __('Find') }}</button></div>
                    <div class="eq-flash no" id="gv-no" role="alert" hidden></div><div class="gv-people" id="gv-people"></div><p class="eq-hint"><a href="#" id="gv-other">{{ __('Somebody who is not in the system') }}</a></p></div>
                <div id="gv-chosen" hidden></div>
                <div id="gv-outside" hidden style="margin-top:8px"><label class="t" for="gv-name">{{ __('Full name') }}</label><input class="eq-input" id="gv-name" name="holder_name" maxlength="145" value="{{ old('holder_name') }}" disabled></div>
                <div style="margin-top:10px"><label class="t" for="gv-phone">{{ __('Phone number') }} <span id="gv-phone-o">({{ __('optional') }})</span></label><input class="eq-input" id="gv-phone" name="holder_phone" type="tel" maxlength="28" value="{{ old('holder_phone') }}"></div></div>
            <div><h5 class="eq-h">{{ __('3. For which event') }}</h5>
                <select class="eq-select" id="gv-event" name="event_id" aria-label="{{ __('Event') }}"><option value="">{{ __('A new event') }}</option>@foreach($events as $e)<option value="{{ $e->id }}" data-on="{{ $e->held_on->format('Y-m-d') }}" @selected(old('once') ? old('event_id') == $e->id : ($event ? $event === $e->id : $loop->first && $e->held_on->gte(today())))>{{ $e->name }} ({{ $e->held_on->format('d/m/Y') }})</option>@endforeach</select>
                <div class="eq-grid2" id="gv-new" style="margin-top:10px"><div><label class="t" for="gv-en">{{ __('Name of the event') }}</label><input class="eq-input" id="gv-en" name="event_name" maxlength="115" value="{{ old('event_name') }}" placeholder="{{ __('Graduation 2027') }}"></div><div><label class="t" for="gv-eo">{{ __('Day of the event') }}</label><input class="eq-input" id="gv-eo" type="date" name="event_on" value="{{ old('event_on', today()->toDateString()) }}"></div></div></div>
            <div><label class="t" for="gv-due">{{ __('Bring back the money and the rest by') }}</label><input class="eq-input" id="gv-due" type="date" name="due_on" min="{{ today()->toDateString() }}" value="{{ old('due_on', today()->toDateString()) }}"></div>
            <div><label class="t" for="gv-note">{{ __('Note') }} ({{ __('optional') }})</label><input class="eq-input" id="gv-note" name="note" maxlength="250" value="{{ old('note') }}"></div>
            <div class="eq-flash no" id="gv-stop" role="alert" hidden></div>
            <button class="eq-btn eq-btn-good eq-btn-wide" type="submit">{{ __('Check and give out') }}</button>
        </div>
        <dialog class="gv-ask" id="gv-ask" aria-labelledby="gv-ask-t"><h5 id="gv-ask-t" style="margin:0;font-size:19px;color:#182b49"></h5><ul id="gv-ask-l"></ul><p id="gv-ask-p" style="margin:4px 0 16px"></p>
            <div style="display:flex;gap:8px;justify-content:flex-end"><button class="eq-btn eq-btn-ghost" type="button" id="gv-back">{{ __('Go back') }}</button><button class="eq-btn eq-btn-good" type="button" id="gv-yes">{{ __('Yes, print the sheet') }}</button></div></dialog>
    </form>
    @endif
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const $ = id => document.getElementById(id), form = $('gv'); if (!form) return;
    const f = form.elements, left = @json((object) $left), who = @json(route('admin.equipment.shop.who', [], false));
    const T = { left: @json(__(':n in this room')), none: @json(__('none in this room')), much: @json(__('There are not that many of :i in this room.')), nothing: @json(__('Write how many of at least one item.')), noWho: @json(__('Say who takes the items.')), out: @json(__('For somebody who is not in the system, write the full name and the phone number.')), noEvent: @json(__('Write the name of the event.')), noDue: @json(__('Write the day they have to bring it back.')),
        other: @json(__('Somebody who is not in the system')), swap: @json(__('Change')), fail: @json(__('No connection. Try again.')), takes: @json(__(':who takes')), sure: @json(__('They bring back the money and the rest by :d. Together it is worth :t FCFA. Did you count the items with them?')), open: @json(__('Still has to account for :n FCFA from before.')) };
    const money = n => Number(n).toLocaleString('en-US'), el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x !== undefined) e.textContent = x; return e; };
    const rows = [...form.querySelectorAll('[data-item]')].map(r => ({ r, id: r.dataset.item, price: +r.dataset.price, name: r.querySelector('[data-name]').textContent, q: r.querySelector('input[type="number"]') }));
    let holder = @json($holder), sure = false;
    const have = id => ((left[f.place_id.value] || {})[id]) || 0, picked = () => rows.filter(x => +x.q.value > 0), total = () => picked().reduce((t, x) => t + x.q.value * x.price, 0);
    const draw = () => { rows.forEach(x => { const n = have(x.id); x.r.querySelector('[data-left]').textContent = n ? T.left.replace(':n', n) : T.none; x.r.classList.toggle('no', !n); x.q.max = n; }); $('gv-total').textContent = money(total()); f.total.value = total(); };
    const stop = m => { $('gv-stop').hidden = !m; $('gv-stop').textContent = m || ''; };
    const person = () => {
        const c = $('gv-chosen'), other = !!holder && holder.type === 'other'; c.textContent = ''; c.hidden = !holder; $('gv-pick').hidden = !!holder; f.holder_type.value = holder ? holder.type : ''; f.holder_id.value = holder && holder.id ? holder.id : '';
        $('gv-outside').hidden = !other; f.holder_name.disabled = !other; $('gv-phone-o').hidden = other; if (!holder) return;
        const w = el('div', 'gv-who'), d = el('span'); d.append(el('b', '', holder.name), el('small', '', holder.detail || ''));
        const x = el('button', 'eq-btn eq-btn-ghost eq-btn-sm', T.swap); x.type = 'button'; x.onclick = () => { holder = null; person(); $('gv-who').value = ''; $('gv-who').focus(); }; w.append(d, x); c.append(w);
        if (holder.owes) c.append(el('div', 'eq-stop', T.open.replace(':n', money(holder.owes))));
    };
    const ask = async query => { const no = $('gv-no'), L = $('gv-people'); no.hidden = true; L.textContent = '';
        try { const r = await fetch(who + query, { headers: { Accept: 'application/json' } }), j = await r.json(); if (!j.ok) { no.hidden = false; no.textContent = j.message || T.fail; return; }
            if (j.person) { holder = j.person; person(); return; }
            j.people.forEach(p => { const b = el('button', '', p.name); b.type = 'button'; b.append(el('small', '', p.detail)); b.onclick = () => ask('?type=' + p.type + '&id=' + p.id); L.append(b); });
        } catch (e) { no.hidden = false; no.textContent = T.fail; } };
    const look = () => { const c = $('gv-who').value.trim(); if (c) ask('?code=' + encodeURIComponent(c)); };
    $('gv-look').onclick = look; $('gv-other').onclick = e => { e.preventDefault(); holder = { type: 'other', name: T.other }; person(); $('gv-name').focus(); };
    form.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); if (e.target.id === 'gv-who') look(); } });
    const event = () => { const o = f.event_id.selectedOptions[0]; $('gv-new').hidden = !!f.event_id.value; return o; };
    const due = on => { if (on && on >= f.due_on.min) f.due_on.value = on; };
    f.event_id.addEventListener('change', () => due(event().dataset.on)); f.event_on.addEventListener('change', () => due(f.event_on.value));
    f.place_id.addEventListener('change', draw); rows.forEach(x => x.q.addEventListener('input', draw));
    form.addEventListener('submit', e => {
        if (sure) return; e.preventDefault(); e.stopImmediatePropagation();
        const p = picked(), bad = p.find(x => +x.q.value > have(x.id)), o = event();
        if (!p.length) return stop(T.nothing); if (bad) return stop(T.much.replace(':i', bad.name)); if (!holder) return stop(T.noWho);
        if (holder.type === 'other' && (!f.holder_name.value.trim() || f.holder_phone.value.replace(/\D/g, '').length < 8)) return stop(T.out);
        if (!f.event_id.value && f.event_name.value.trim().length < 3) return stop(T.noEvent); if (!f.due_on.value) return stop(T.noDue);
        stop(''); const L = $('gv-ask-l'); L.textContent = ''; $('gv-ask-t').textContent = T.takes.replace(':who', holder.type === 'other' ? f.holder_name.value.trim() : holder.name);
        p.forEach(x => { const li = el('li'); li.append(el('span', '', x.q.value + ' × ' + x.name), el('span', '', money(x.q.value * x.price))); L.append(li); });
        $('gv-ask-p').textContent = T.sure.replace(':d', f.due_on.value.split('-').reverse().join('/')).replace(':t', money(total())); $('gv-ask').showModal();
    }, true);
    $('gv-back').onclick = () => $('gv-ask').close();
    $('gv-yes').onclick = () => { sure = true; $('gv-yes').disabled = true; $('gv-ask').close(); form.requestSubmit ? form.requestSubmit() : form.submit(); };
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
    if (!holder && @json(old('holder_type')) === 'other') holder = { type: 'other', name: T.other };
    person(); const o = event(); if (!@json((bool) old('due_on'))) due(o.dataset.on); draw();
});
</script>
@endsection
