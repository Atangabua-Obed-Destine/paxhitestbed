@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<style>
    .sh { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; align-items: start; }
    @media (min-width: 992px) { .sh { grid-template-columns: minmax(0, 1fr) 390px; } .sh-cart { position: sticky; top: 80px; max-height: calc(100vh - 96px); overflow-y: auto; } .sh-bar { display: none !important; } }
    .sh-tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 215px), 1fr)); gap: 12px; margin-top: 12px; }
    .sh-item { display: flex; flex-direction: column; gap: 8px; padding: 13px; border: 1px solid var(--eq-line); border-radius: 12px; background: #fff; }
    .sh-item > b { font-size: 16px; color: var(--eq-ink); line-height: 1.25; overflow-wrap: anywhere; }
    .sh-sizes { display: flex; flex-wrap: wrap; gap: 6px; margin-top: auto; }
    .sh-size { flex: 1 1 88px; min-height: 50px; padding: 5px 9px; border: 1px solid #c7d2e1; border-radius: 9px; background: var(--eq-tint); color: var(--eq-ink); text-align: left; cursor: pointer; line-height: 1.25; }
    .sh-size:hover { border-color: var(--eq-accent); background: var(--eq-accent-tint); }
    .sh-size b { display: block; font-size: 15px; } .sh-size small { color: var(--eq-muted); font-size: 12px; }
    .sh-size:disabled { opacity: .5; cursor: not-allowed; } .sh-size.in { border-color: var(--eq-accent); box-shadow: inset 0 0 0 1px var(--eq-accent); }
    .sh-line { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 10px; align-items: center; padding: 9px 0; border-bottom: 1px solid var(--eq-rule); }
    .sh-line b { color: var(--eq-ink); } .sh-line small { display: block; color: var(--eq-muted); }
    .sh-qty { display: inline-flex; align-items: center; gap: 2px; } .sh-qty button { width: 40px; height: 40px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: var(--eq-ink); font-size: 19px; line-height: 1; cursor: pointer; }
    .sh-qty span { min-width: 30px; text-align: center; font-weight: 700; color: var(--eq-ink); }
    .sh-total { display: flex; justify-content: space-between; align-items: baseline; margin: 12px 0; font-size: 15px; } .sh-total b { font-size: 27px; color: var(--eq-ink); }
    .sh-block { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--eq-rule); } .sh-block h6 { margin: 0 0 7px; font-size: 13px; font-weight: 700; color: var(--eq-muted); }
    .sh-people { display: grid; gap: 5px; margin-top: 8px; } .sh-people button { min-height: 44px; padding: 7px 11px; border: 1px solid var(--eq-line); border-radius: 8px; background: #fff; text-align: left; color: var(--eq-ink); cursor: pointer; } .sh-people small { display: block; color: var(--eq-muted); }
    .sh-who { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 9px; background: var(--eq-good-tint); } .sh-who b { color: var(--eq-ink); } .sh-who small { display: block; color: var(--eq-muted); }
    .sh-bar { position: sticky; bottom: 10px; z-index: 6; display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 14px; padding: 10px 14px; border-radius: 12px; background: var(--eq-ink); color: #fff; }
    .sh dialog, dialog.sh-ask { width: min(430px, calc(100vw - 28px)); padding: 20px; border: 0; border-radius: 14px; color: #334155; box-shadow: 0 18px 60px rgba(24, 43, 73, .35); } dialog.sh-ask::backdrop { background: rgba(24, 43, 73, .5); }
    .sh-ask ul { margin: 10px 0; padding: 10px 0; list-style: none; border-top: 1px solid #eef1f6; border-bottom: 1px solid #eef1f6; max-height: 40vh; overflow-y: auto; } .sh-ask li { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; }
    .sh-ask .big { font-size: 24px; font-weight: 700; color: #182b49; }
</style>
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ __('School shop') }}</h4><p class="eq-sub">{{ __('Till open since :time, in :place.', ['time' => $till->opened_at->format('H:i'), 'place' => $till->place?->name]) }}</p></div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.given.index') }}">{{ __('Given out to sell') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.sales.index') }}">{{ __('Receipts and returns') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.tills.close') }}"><i class="fas fa-lock"></i> {{ __('Close the till') }}</a>
            </div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'shop-sell'])
        @error('refused')<div class="eq-stop" role="alert" style="margin:0 0 14px;font-size:15px">{{ $message }}</div>@enderror
        <div class="sh">
            <div>
                @if($products->isEmpty())
                <div class="eq-card"><div class="eq-empty"><p>{{ __('The shop has no item to sell yet.') }}</p>@can('shop-manage')<a class="eq-btn eq-btn-primary" href="{{ route('admin.equipment.shop.items.create') }}">{{ __('Add the first item') }}</a>@else{{ __('Ask the person who manages the shop to add the items and their prices.') }}@endcan</div></div>
                @else
                <input class="eq-input" id="sh-find" type="search" autocomplete="off" placeholder="{{ __('Find an item') }}" aria-label="{{ __('Find an item') }}">
                <div class="sh-tiles" id="sh-tiles"></div>
                <div class="eq-empty" id="sh-none" hidden>{{ __('No item has this name.') }}</div>
                @endif
                <div class="sh-bar" id="sh-bar" hidden><span id="sh-bar-t"></span><a class="eq-btn eq-btn-good eq-btn-sm" href="#sh-form">{{ __('Go to payment') }}</a></div>
            </div>
            <form method="post" action="{{ route('admin.equipment.shop.sell.store') }}" class="eq-card sh-cart" id="sh-form">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}"><input type="hidden" name="total" value="0">
                <input type="hidden" name="buyer_type" value=""><input type="hidden" name="buyer_id" value=""><div id="sh-hidden"></div>
                <h5 class="eq-h">{{ __('This sale') }}</h5>
                <div id="sh-lines"></div>
                <div class="sh-total"><span>{{ __('Total') }}</span><span><b id="sh-total">0</b> FCFA</span></div>

                <div class="sh-block"><h6>{{ __('1. Who is buying?') }}</h6>
                    <div id="sh-pick">
                        <div class="eq-scanform"><input class="eq-input" id="sh-who" autocomplete="off" placeholder="{{ __('Scan the card, or type matricule or name') }}" aria-label="{{ __('Who is buying?') }}"><button class="eq-btn eq-btn-ghost" type="button" id="sh-look">{{ __('Find') }}</button></div>
                        <div class="eq-flash no" id="sh-who-no" role="alert" hidden></div><div class="sh-people" id="sh-people"></div>
                        <p class="eq-hint"><a href="#" id="sh-other">{{ __('Somebody who is not in the system') }}</a></p>
                    </div>
                    <div id="sh-chosen" hidden></div>
                    <input class="eq-input" name="buyer_name" id="sh-name" maxlength="150" value="{{ old('buyer_name') }}" placeholder="{{ __('Name, if they want it on the receipt') }}" aria-label="{{ __('Name') }}" style="margin-top:8px" hidden disabled>
                </div>
                <div class="sh-block"><h6>{{ __('2. How is it paid?') }}</h6>
                    <input type="hidden" name="method" value="{{ old('method', 1) }}">
                    <div class="eq-seg" id="sh-method">@foreach($methods as $k => $l)<button type="button" data-m="{{ $k }}" aria-pressed="false">{{ $l }}</button>@endforeach</div>
                    <div id="sh-cash" style="margin-top:9px"><label for="sh-given" class="eq-hint" style="margin:0 0 4px;display:block">{{ __('Money the buyer gives (optional, to work out the change)') }}</label><input class="eq-input" id="sh-given" name="given" inputmode="numeric" maxlength="20" autocomplete="off" value="{{ old('given') }}"><div class="eq-flash" id="sh-change" role="status"></div></div>
                    <div id="sh-momo" style="margin-top:9px" hidden><label for="sh-ref" class="eq-hint" style="margin:0 0 4px;display:block">{{ __('Transaction number in the message') }}</label><input class="eq-input" id="sh-ref" name="reference" maxlength="80" autocomplete="off" value="{{ old('reference') }}"></div>
                </div>
                <div class="eq-flash no" id="sh-stop" role="alert" hidden style="margin-top:14px"></div>
                <button class="eq-btn eq-btn-good eq-btn-wide" type="submit" style="margin-top:14px" id="sh-go">{{ __('Take the payment') }}</button>
            </form>
        </div>
        <dialog class="sh-ask" id="sh-ask" aria-labelledby="sh-ask-t">
            <h5 id="sh-ask-t" style="margin:0;font-size:19px;color:#182b49">{{ __('Is the money in your hand?') }}</h5>
            <ul id="sh-ask-l"></ul><div class="big" id="sh-ask-n"></div><p id="sh-ask-p" style="margin:4px 0 16px"></p>
            <div class="eq-inline" style="justify-content:flex-end;display:flex;gap:8px"><button class="eq-btn eq-btn-ghost" type="button" id="sh-no">{{ __('Go back') }}</button><button class="eq-btn eq-btn-good" type="button" id="sh-yes">{{ __('Yes, print the receipt') }}</button></div>
        </dialog>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const products = @json($products), $ = id => document.getElementById(id), form = $('sh-form'), f = form.elements;
    const T = { empty: @json(__('Press an item to add it.')), left: @json(__(':n left')), none: @json(__('none left')), each: @json(__(':n each')), change: @json(__('Change to give: :n FCFA')), less: @json(__('That is :n FCFA less than the total.')), items: @json(__(':n in the sale, :t FCFA')),
        noItem: @json(__('Choose at least one item.')), noBuyer: @json(__('Say who is buying. Scan the card, or choose "Somebody who is not in the system".')), noRef: @json(__('Write the transaction number from the mobile money message.')), other: @json(__('Somebody who is not in the system')), swap: @json(__('Change')), before: @json(__('Bought before')), charges: @json(__('Has to pay for')), add: @json(__('Add')), sheet: @json(__('Took items to sell (:e), :n FCFA to account for.')), open: @json(__('Open the sheet')), remove: @json(__('Take out')), more: @json(__('One more')), fewer: @json(__('One less')), fail: @json(__('No connection. Try again.')), by: @json(__(':who pays by :how')) };
    const items = {}; products.forEach(p => p.sizes.forEach(s => items[s.id] = s));
    const money = n => Number(n).toLocaleString('en-US'), num = v => /^\d+$/.test(String(v).replace(/[\s,]/g, '')) ? Number(String(v).replace(/[\s,]/g, '')) : 0;
    const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; };
    const cart = new Map(), charges = new Map(); let buyer = null;
    @foreach((array) old('rows', []) as $r) if (items[{{ (int) ($r['item'] ?? 0) }}]) cart.set({{ (int) ($r['item'] ?? 0) }}, {{ max(1, (int) ($r['quantity'] ?? 1)) }}); @endforeach
    const oldCharges = @json(array_map('intval', (array) old('charges', [])));

    const total = () => { let t = 0; cart.forEach((n, id) => t += n * items[id].price); charges.forEach(c => t += c.amount); return t; };
    const stop = m => { $('sh-stop').hidden = !m; $('sh-stop').textContent = m || ''; };
    const tiles = () => {
        const box = $('sh-tiles'); if (!box) return;
        const q = $('sh-find').value.trim().toLowerCase(); box.textContent = ''; let any = false;
        products.forEach(p => {
            if (q && !p.name.toLowerCase().includes(q)) return; any = true;
            const c = el('div', 'sh-item'); c.append(el('b', '', p.name)); const s = el('div', 'sh-sizes');
            p.sizes.forEach(z => {
                const left = z.left - (cart.get(z.id) || 0), b = el('button', 'sh-size' + (cart.has(z.id) ? ' in' : '')); b.type = 'button'; b.disabled = left <= 0;
                b.append(el('b', '', (z.size ? z.size + ' · ' : '') + money(z.price)), el('small', '', left > 0 ? T.left.replace(':n', left) : T.none));
                b.addEventListener('click', () => { cart.set(z.id, (cart.get(z.id) || 0) + 1); draw(); }); s.append(b);
            });
            c.append(s); box.append(c);
        });
        $('sh-none').hidden = any;
    };
    const draw = () => {
        const L = $('sh-lines'), H = $('sh-hidden'); L.textContent = ''; H.textContent = '';
        const hide = (n, v) => { const i = el('input'); i.type = 'hidden'; i.name = n; i.value = v; H.append(i); };
        let i = 0, count = 0;
        cart.forEach((n, id) => {
            const z = items[id], r = el('div', 'sh-line'), d = el('span'); d.append(el('b', '', z.label), el('small', '', T.each.replace(':n', money(z.price)) + ' = ' + money(n * z.price)));
            const q = el('span', 'sh-qty'), m = el('button', '', '−'), p = el('button', '', '+'); m.type = p.type = 'button'; m.setAttribute('aria-label', T.fewer + ': ' + z.label); p.setAttribute('aria-label', T.more + ': ' + z.label); p.disabled = n >= z.left;
            m.onclick = () => { n > 1 ? cart.set(id, n - 1) : cart.delete(id); draw(); }; p.onclick = () => { cart.set(id, n + 1); draw(); };
            q.append(m, el('span', '', n), p); r.append(d, q); L.append(r); hide('rows[' + i + '][item]', id); hide('rows[' + i + '][quantity]', n); i++; count += n;
        });
        charges.forEach((c, id) => {
            const r = el('div', 'sh-line'), d = el('span'); d.append(el('b', '', c.name), el('small', '', money(c.amount)));
            const x = el('button', 'eq-btn eq-btn-ghost eq-btn-sm', T.remove); x.type = 'button'; x.onclick = () => { charges.delete(id); draw(); person(); }; r.append(d, x); L.append(r); hide('charges[]', id); count++;
        });
        if (!count) L.append(el('div', 'eq-empty', T.empty));
        const t = total(); f.total.value = t; $('sh-total').textContent = money(t);
        $('sh-bar').hidden = !count; $('sh-bar-t').textContent = T.items.replace(':n', count).replace(':t', money(t));
        stop(''); change(); tiles();
    };
    const change = () => {
        const c = $('sh-change'), g = num(f.given.value), t = total(); c.className = 'eq-flash';
        if (!g || !t) return; c.className = 'eq-flash ' + (g >= t ? 'ok' : 'no'); c.textContent = (g >= t ? T.change.replace(':n', money(g - t)) : T.less.replace(':n', money(t - g)));
    };
    const person = () => {
        const c = $('sh-chosen'); c.textContent = ''; $('sh-pick').hidden = !!buyer; c.hidden = !buyer; f.buyer_type.value = buyer ? buyer.type : ''; f.buyer_id.value = buyer && buyer.id ? buyer.id : '';
        const other = !!buyer && buyer.type === 'other'; $('sh-name').hidden = !other; $('sh-name').disabled = !other;
        if (!buyer) return;
        const w = el('div', 'sh-who'), d = el('span'); d.append(el('b', '', buyer.name), el('small', '', buyer.detail || '')); if ((buyer.before || []).length) d.append(el('small', '', T.before + ': ' + buyer.before.join('; ')));
        const x = el('button', 'eq-btn eq-btn-ghost eq-btn-sm', T.swap); x.type = 'button'; x.onclick = () => { buyer = null; charges.clear(); person(); draw(); $('sh-who').value = ''; $('sh-who').focus(); }; w.append(d, x); c.append(w);
        (buyer.sheets || []).forEach(k => { const s = el('div', 'eq-info'), a = el('a', '', T.open); s.style.marginTop = '8px'; a.href = k.url; s.append(T.sheet.replace(':e', k.text).replace(':n', money(k.owed)) + ' ', a); c.append(s); });
        (buyer.charges || []).filter(k => !charges.has(k.id)).forEach(k => {
            const s = el('div', 'eq-stop eq-inline'); s.style.justifyContent = 'space-between'; s.append(el('span', '', T.charges + ' ' + k.name + ': ' + money(k.amount) + ' FCFA'));
            const a = el('button', 'eq-btn eq-btn-bad eq-btn-sm', T.add); a.type = 'button'; a.onclick = () => { charges.set(k.id, k); draw(); person(); }; s.append(a); c.append(s);
        });
    };
    const look = async code => {
        code = (code || $('sh-who').value).trim(); if (!code) return;
        const no = $('sh-who-no'), L = $('sh-people'); no.hidden = true; L.textContent = '';
        try {
            const r = await fetch(@json(route('admin.equipment.shop.who', [], false)) + '?code=' + encodeURIComponent(code), { headers: { Accept: 'application/json' } }), j = await r.json();
            if (!j.ok) { no.hidden = false; no.textContent = j.message || T.fail; return; }
            if (j.person) { buyer = j.person; charges.clear(); person(); draw(); return; }
            j.people.forEach(p => { const b = el('button', '', p.name); b.type = 'button'; b.append(el('small', '', p.detail)); b.onclick = () => choose(p); L.append(b); });
        } catch (e) { no.hidden = false; no.textContent = T.fail; }
    };
    const choose = async p => {
        try { const r = await fetch(@json(route('admin.equipment.shop.who', [], false)) + '?type=' + p.type + '&id=' + p.id, { headers: { Accept: 'application/json' } }), j = await r.json(); if (!j.ok) throw 0; buyer = j.person; charges.clear(); $('sh-people').textContent = ''; person(); draw(); }
        catch (e) { $('sh-who-no').hidden = false; $('sh-who-no').textContent = T.fail; }
    };
    $('sh-look').onclick = () => look();
    // A scanner types the code and presses Enter.
    $('sh-who').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); look(); } });
    $('sh-other').onclick = e => { e.preventDefault(); buyer = { type: 'other', id: null, name: T.other }; person(); draw(); $('sh-name').focus(); };
    const method = m => { f.method.value = m; $('sh-method').querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b.dataset.m == m)); const cash = m == 1; $('sh-cash').hidden = !cash; $('sh-momo').hidden = cash; f.given.disabled = !cash; f.reference.disabled = cash; stop(''); };
    $('sh-method').querySelectorAll('button').forEach(b => b.onclick = () => method(b.dataset.m));
    f.given.addEventListener('input', change); $('sh-find') && $('sh-find').addEventListener('input', tiles);
    form.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });

    let sure = false;
    form.addEventListener('submit', e => {
        if (sure) return; e.preventDefault(); e.stopImmediatePropagation();
        const t = total(), cash = f.method.value == 1, g = num(f.given.value);
        if (!t) return stop(T.noItem); if (!buyer) return stop(T.noBuyer); if (!cash && f.reference.value.trim().length < 4) return stop(T.noRef); if (cash && f.given.value.trim() && g < t) return stop(T.less.replace(':n', money(t - g)));
        stop(''); const L = $('sh-ask-l'); L.textContent = ''; const li = (a, b) => { const x = el('li'); x.append(el('span', '', a), el('span', '', b)); L.append(x); };
        cart.forEach((n, id) => li(n + ' × ' + items[id].label, money(n * items[id].price))); charges.forEach(c => li(c.name, money(c.amount)));
        $('sh-ask-n').textContent = money(t) + ' FCFA';
        $('sh-ask-p').textContent = T.by.replace(':who', buyer.type === 'other' && f.buyer_name.value.trim() ? f.buyer_name.value.trim() : buyer.name).replace(':how', $('sh-method').querySelector('[aria-pressed="true"]').textContent) + (cash && g > t ? '. ' + T.change.replace(':n', money(g - t)) : '');
        $('sh-ask').showModal();
    }, true);
    $('sh-no').onclick = () => $('sh-ask').close();
    $('sh-yes').onclick = () => { sure = true; $('sh-yes').disabled = true; $('sh-ask').close(); form.requestSubmit ? form.requestSubmit() : form.submit(); };
    // Coming back with the browser's Back button: the page is fresh, not half sent.
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });

    const old = @json($buyer); if (old) { buyer = old; (old.charges || []).filter(c => oldCharges.includes(c.id)).forEach(c => charges.set(c.id, c)); } else if (@json(old('buyer_type')) === 'other') { buyer = { type: 'other', id: null, name: T.other }; }
    method(f.method.value || 1); person(); draw();
});
</script>
@endsection
