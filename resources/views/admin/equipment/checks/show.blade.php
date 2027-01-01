@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php
    $conditions = \App\Models\Equipment\Item::conditionLabels(); $counting = $check->state === 'counting';
    $group = fn (string $r) => $lines->where('result', $r);
@endphp
<style>
    .rc-l { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 12px; align-items: center; padding: 10px 14px; border-bottom: 1px solid var(--eq-rule); } .rc-l:last-child { border-bottom: 0; }
    .rc-l b { color: var(--eq-ink); } .rc-l small { display: block; color: var(--eq-muted); font-size: 13px; } .rc-l .w { color: var(--eq-warn); }
    .rc-l.seen { background: var(--eq-good-tint); } .rc-l.now { box-shadow: inset 0 0 0 2px var(--eq-good); }
    .rc-l .do { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; } .rc-l select { width: auto; min-height: 34px; padding: 4px 8px; font-size: 13px; }
    .rc-bar { height: 10px; margin: 8px 0 2px; border-radius: 5px; background: #dfe6f0; overflow: hidden; } .rc-bar i { display: block; height: 100%; background: var(--eq-good); transition: width .2s; }
    @media (max-width: 575px) { .rc-l.seen { grid-template-columns: minmax(0, 1fr); } .rc-l.seen .do { justify-content: flex-start; } }
    dialog.rc-ask { width: min(460px, calc(100vw - 28px)); padding: 20px; border: 0; border-radius: 14px; color: #334155; box-shadow: 0 18px 60px rgba(24, 43, 73, .35); } dialog.rc-ask::backdrop { background: rgba(24, 43, 73, .5); }
</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Checked by :name, started :date', ['name' => $check->counter?->name, 'date' => $check->created_at->format('d/m/Y')]) }}</p></div>
        <div class="eq-head-side"><span class="eq-pill {{ $check->stateColour() }}">{{ $check->stateLabel() }}</span><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.checks.index') }}">{{ __('All rooms') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => $counting ? 'room-check' : 'room-check-approve'])
    @if($errors->any())<div class="eq-stop" role="alert" style="margin:0 0 14px;font-size:15px">{{ $errors->first() }}</div>@endif

    @if($counting && !$writing)<div class="eq-card"><div class="eq-empty">{{ __('The room is still being checked. Come back when it is handed in.') }}</div></div>
    @elseif($counting)
    <div class="eq-desk" id="rc">
        <section class="eq-card" aria-label="{{ __('Scanner') }}">
            <div id="rc-reader" class="eq-reader" hidden></div>
            <button type="button" id="rc-cam" class="eq-btn eq-btn-ghost eq-btn-wide"><i class="fas fa-camera"></i> <span>{{ __('Use the camera') }}</span></button>
            <label for="rc-code" class="eq-lbl">{{ __('Or scan with the handheld scanner, or type the code') }}</label>
            <form id="rc-scan" class="eq-scanform" autocomplete="off"><input id="rc-code" class="eq-input scan" autocomplete="off" spellcheck="false" placeholder="{{ __('Sticker') }}" autofocus><button type="submit" class="eq-btn eq-btn-primary">{{ __('Seen') }}</button></form>
            <div id="rc-flash" class="eq-flash" role="status" aria-live="polite"></div>
            <div style="margin-top:14px"><b id="rc-n" style="font-size:25px;color:var(--eq-ink)"></b> <span id="rc-of"></span><div class="rc-bar"><i id="rc-i" style="width:0"></i></div></div>
        </section>
        <div style="display:grid;gap:16px;min-width:0">
            <section class="eq-card" id="rc-x" style="padding:0" hidden><h5 class="eq-h" style="padding:14px 14px 0">{{ __('Seen here, but not on the list of this room') }}</h5><div id="rc-extra"></div></section>
            <section class="eq-card" style="padding:0"><h5 class="eq-h" style="padding:14px 14px 0">{{ __('On the list of this room') }}</h5><div id="rc-list"></div><div class="eq-empty" id="rc-none" hidden>{{ __('Nothing is listed in this room. Scan what you find.') }}</div></section>
            <form method="post" action="{{ route('admin.equipment.checks.hand-in', $check->id) }}" id="rc-send" class="eq-card eq-form" style="max-width:none">@csrf
                <div><label class="t" for="rc-note">{{ __('Note') }} ({{ __('optional') }})</label><input class="eq-input" id="rc-note" name="note" maxlength="250" value="{{ old('note') }}" placeholder="{{ __('Things without a sticker, a broken window, a lock that does not close') }}"></div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Finished: hand it in') }}</button> <span class="eq-hint">{{ __('Everything is kept as you go. You can stop and go on later.') }}</span></div>
                <dialog class="rc-ask" id="rc-ask" aria-labelledby="rc-t"><h5 id="rc-t" style="margin:0 0 10px;font-size:19px;color:#182b49"></h5><p id="rc-p"></p><div style="display:flex;gap:8px;justify-content:flex-end"><button class="eq-btn eq-btn-ghost" type="button" id="rc-no">{{ __('Look again') }}</button><button class="eq-btn eq-btn-primary" type="button" id="rc-yes">{{ __('Hand it in') }}</button></div></dialog>
            </form>
            <form method="post" action="{{ route('admin.equipment.checks.destroy', $check->id) }}" onsubmit="return confirm(@js(__('Drop this check? What you scanned is forgotten.')))">@csrf @method('DELETE')<button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Drop this check') }}</button></form>
        </div>
    </div>
    @else
        @php $seen = $group('seen'); $missing = $group('missing'); $extra = $group('extra'); $away = $group('away'); @endphp
        <div class="eq-tiles">
            <div class="eq-tile"><b>{{ $seen->count() }}</b>{{ __('there, as listed') }}</div>
            <div class="eq-tile {{ $missing->isNotEmpty() ? 'bad' : '' }}"><b>{{ $missing->count() }}</b>{{ __('missing') }}</div>
            <div class="eq-tile {{ $extra->isNotEmpty() ? 'warn' : '' }}"><b>{{ $extra->count() }}</b>{{ __('here, but not on the list') }}</div>
            <div class="eq-tile"><b>{{ $away->count() }}</b>{{ __('lent, in repair or moved') }}</div>
        </div>
        @if($check->note)<div class="eq-info" style="margin-bottom:14px">{{ $check->note }}</div>@endif
        <form method="post" action="{{ route('admin.equipment.checks.decide', $check->id) }}" style="display:grid;gap:16px">@csrf
        @foreach([['missing', $missing, __('Missing')], ['extra', $extra, __('Here, but not on the list of this room')]] as [$kind, $set, $head])
            @if($set->isNotEmpty())<section class="eq-card" style="padding:0"><h5 class="eq-h" style="padding:14px 14px 0">{{ $head }}</h5>
            @foreach($set as $l)<div class="rc-l"><span><b>{{ $l->item->code }}</b> {{ $l->item->name }}@if($l->where_now)<small class="w">{{ $l->where_now }}</small>@endif @if($l->item->serial_number)<small>{{ $l->item->serial_number }}</small>@endif</span>
                <span class="do">@if($mayDecide)<select class="eq-select" name="actions[{{ $l->id }}]" aria-label="{{ __('What to do with :code', ['code' => $l->item->code]) }}">
                    @if($kind === 'missing')<option value="looking">{{ __('Go on looking for it') }}</option><option value="lost" @selected(old('actions.' . $l->id) === 'lost')>{{ __('Mark as lost') }}</option>
                    @elseif($l->item->trashed())<option value="left">{{ __('Leave it off the list') }}</option>
                    @else<option value="left">{{ __('Take it back where it belongs') }}</option><option value="moved" @selected(old('actions.' . $l->id) === 'moved')>{{ __('It stays in this room now') }}</option>@endif</select>
                    @elseif($l->action)<span class="eq-pill {{ ['lost' => 'bad', 'looking' => 'warn', 'moved' => 'good'][$l->action] ?? 'muted' }}">{{ \App\Models\Equipment\CheckLine::actionLabels()[$l->action] ?? '' }}</span>@endif</span></div>@endforeach</section>@endif
        @endforeach
        @if($mayDecide)
            <section class="eq-card eq-form" style="max-width:none">
                <p style="margin:0">{{ $missing->isEmpty() && $extra->isEmpty() ? __('Everything is in its place.') : __('Choose what happens to each item above. Nothing changes before you approve.') }}</p>
                <div><label class="t" for="note">{{ __('Note') }}</label><input class="eq-input" id="note" name="note" maxlength="250" value="{{ old('note') }}" placeholder="{{ __('Needed only when you refuse') }}"></div>
                <div class="eq-inline"><button class="eq-btn eq-btn-good" type="submit" name="answer" value="yes">{{ __('Approve') }}</button><button class="eq-btn eq-btn-bad" type="submit" name="answer" value="no">{{ __('Refuse: check again') }}</button></div>
            </section>
        @endif
        </form>
        @if($check->state === 'waiting' && !$mayDecide)<p class="eq-hint">{{ __('Somebody else, who manages property, now looks at it. The property list has not changed yet.') }}</p>
        @elseif($check->decider)<p class="eq-hint">{{ $check->stateLabel() }}: {{ $check->decider->name }}, {{ $check->decided_at?->format('d/m/Y H:i') }}. {{ $check->decision_note }}</p>@endif
        @foreach([[$away, __('Not in the room, and it is known why')], [$seen, __('There, as listed')]] as [$set, $head])
            @if($set->isNotEmpty())<details class="eq-card eq-act" style="margin-top:16px" @if($loop->first) open @endif><summary>{{ $head }} ({{ $set->count() }})</summary>
                @foreach($set as $l)<div class="rc-l" style="padding-left:0;padding-right:0"><span><b>{{ $l->item->code }}</b> {{ $l->item->name }}@if($l->where_now)<small class="w">{{ $l->where_now }}{{ $l->result === 'seen' ? '. ' . __('It is here: check it in at the lending desk.') : '' }}</small>@endif</span><span>{{ $l->condition ? $conditions[$l->condition] ?? '' : '' }}</span></div>@endforeach</details>@endif
        @endforeach
    @endif
</div></div>
@if($writing)
@php
    $rcLines = $lines->map(fn ($l) => ['id' => $l->id, 'code' => $l->item->code, 'name' => $l->item->name, 'kind' => $l->item->category, 'listed' => $l->listed, 'seen' => (bool) $l->seen_at, 'condition' => $l->condition ?: $l->item->condition, 'where' => $where[$l->equipment_item_id][1] ?? null])->values();
    $rcText = [
        'seen' => __('I see it'), 'not' => __('Not seen'), 'remove' => __('Wrong scan'), 'got' => __(':code seen'), 'again' => __(':code was already seen'), 'extra' => __(':code is not on the list of this room. :where'),
        'of' => __('of :n seen'), 'cond' => __('Condition of :code'), 'camOn' => __('Use the camera'), 'camOff' => __('Stop the camera'), 'camFail' => __('The camera could not start. Allow camera access, or use the handheld scanner.'), 'fail' => __('No connection. Scan it again.'),
        'all' => __('You saw everything.'), 'some' => __(':n not seen'), 'someP' => __('Did you look everywhere? What is lent or in repair is not counted as missing.'), 'allP' => __('Somebody else now approves the check.'),
    ];
@endphp
<script src="{{ asset('dashboard/js/html5-qrcode.min.js') }}"></script>
<script>
{
    const $ = id => document.getElementById(id), T = @json($rcText), C = @json($conditions), TOKEN = @json(csrf_token()), BASE = @json(route('admin.equipment.checks.show', $check->id, false));
    const fill = (s, v) => s.replace(/:(\w+)/g, (m, k) => (k in v ? v[k] : m)), lines = new Map(@json($rcLines).map(l => [l.id, l]));
    const el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x !== undefined && x !== null) e.textContent = x; return e; };
    let audio = null, latest = null;
    const beep = ok => { try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); const o = audio.createOscillator(), g = audio.createGain(); o.frequency.value = ok ? 880 : 220; g.gain.value = 0.06; o.connect(g); g.connect(audio.destination); o.start(); o.stop(audio.currentTime + (ok ? 0.08 : 0.25)); } catch (e) {} };
    const flash = (m, ok) => { const f = $('rc-flash'); f.textContent = m; f.className = 'eq-flash ' + (ok ? 'ok' : 'no'); };
    const post = async (url, data) => { try { const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': TOKEN, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(data) }), b = await r.json(); return r.ok && b.ok ? b : { message: b.message || T.fail }; } catch (e) { return { message: T.fail }; } };
    const keep = l => { if (l.gone) lines.delete(l.id); else lines.set(l.id, l); draw(); };
    const send = async (l, path, data) => { const r = await post(BASE + '/lines/' + l.id + path, data); if (!r.line) { beep(false); flash(r.message, false); draw(); return; } $('rc-flash').className = 'eq-flash'; latest = null; keep(r.line); };
    const row = l => {
        const d = el('div', 'rc-l' + (l.seen ? ' seen' : '') + (l.id === latest ? ' now' : '')), s = el('span'), act = el('span', 'do'); d.dataset.line = l.id;
        s.append(el('b', '', l.code), ' ' + l.name); if (l.where) s.append(el('small', 'w', l.where)); d.append(s, act);
        if (l.seen) {
            const c = el('select', 'eq-select'); c.setAttribute('aria-label', fill(T.cond, { code: l.code })); Object.entries(C).forEach(([k, v]) => { const o = el('option', '', v); o.value = k; o.selected = k === l.condition; c.append(o); }); c.onchange = () => send(l, '/condition', { condition: c.value });
            const x = el('button', 'eq-btn eq-btn-ghost eq-btn-sm', l.listed ? T.not : T.remove); x.type = 'button'; x.onclick = () => { x.disabled = true; send(l, '', { seen: false }); }; act.append(c, x);
        } else { const b = el('button', 'eq-btn eq-btn-ghost eq-btn-sm', T.seen); b.type = 'button'; b.onclick = () => { b.disabled = true; send(l, '', { seen: true }); }; act.append(b); }
        return d;
    };
    const missing = () => [...lines.values()].filter(l => l.listed && !l.seen && !l.where).length;
    function draw() {
        const all = [...lines.values()], listed = all.filter(l => l.listed), extra = all.filter(l => !l.listed), n = listed.filter(l => l.seen).length;
        // What still has to be found comes first.
        listed.sort((a, b) => a.seen - b.seen); $('rc-list').replaceChildren(...listed.map(row)); $('rc-extra').replaceChildren(...extra.map(row));
        $('rc-x').hidden = !extra.length; $('rc-none').hidden = !!listed.length; $('rc-n').textContent = n; $('rc-of').textContent = fill(T.of, { n: listed.length }); $('rc-i').style.width = (listed.length ? 100 * n / listed.length : 0) + '%';
    }
    async function scan(code) {
        code = String(code || '').trim(); if (!code) return;
        const r = await post(BASE + '/scan', { code }); if (!r.line) { beep(false); flash(r.message, false); return; }
        const old = lines.get(r.line.id), again = old && old.seen; latest = r.line.id; beep(r.line.listed); keep(r.line);
        flash(again ? fill(T.again, { code: r.line.code }) : r.line.listed ? fill(T.got, { code: r.line.code }) : fill(T.extra, { code: r.line.code, where: r.line.where || '' }), r.line.listed);
    }
    $('rc-scan').addEventListener('submit', e => { e.preventDefault(); const v = $('rc-code').value; $('rc-code').value = ''; scan(v); });
    let cam = null, last = '', lastAt = 0;
    $('rc-cam').addEventListener('click', async () => {
        const label = $('rc-cam').querySelector('span');
        if (cam) { try { await cam.stop(); } catch (e) {} cam = null; $('rc-reader').hidden = true; label.textContent = T.camOn; return; }
        $('rc-reader').hidden = false;
        try { cam = new Html5Qrcode('rc-reader'); await cam.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 250, height: 170 } }, text => { if (text === last && Date.now() - lastAt < 2500) return; last = text; lastAt = Date.now(); scan(text); }); label.textContent = T.camOff; }
        catch (e) { cam = null; $('rc-reader').hidden = true; flash(T.camFail, false); }
    });
    let sure = false; const form = $('rc-send'), ask = $('rc-ask');
    form.addEventListener('submit', e => { if (sure) return; e.preventDefault(); e.stopImmediatePropagation(); const m = missing(); $('rc-t').textContent = m ? fill(T.some, { n: m }) : T.all; $('rc-p').textContent = m ? T.someP : T.allP; ask.showModal(); }, true);
    $('rc-no').onclick = () => ask.close(); $('rc-yes').onclick = e => { sure = true; e.target.disabled = true; ask.close(); form.requestSubmit ? form.requestSubmit() : form.submit(); };
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
    draw();
}
</script>
@endif
@endsection
