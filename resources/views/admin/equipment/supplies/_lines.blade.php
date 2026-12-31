{{-- The lines of one form: what, how many, and beside it how many are in the
     chosen room. $mode: give | ask | receive | move | found. Needs $supplies;
     $stock (supply id => room id => quantity) for give, move and ask. --}}
@php
    $receive = $mode === 'receive'; $dated = in_array($mode, ['receive', 'found'], true);
    $rows = array_values(old('rows', [])) ?: ($mode === 'found' ? [] : [[], [], []]);
    if (count($rows) === 1 && !$rows[0] && $supplies->count() === 1) { $rows = [['item' => $supplies->first()->id]]; }
@endphp
<div class="eq-lines" data-mode="{{ $mode }}">
    <div class="eq-line eq-line-head" aria-hidden="true"><span>{{ __('Supply') }}</span><span>{{ __('How many') }}</span>@if($dated)<span>{{ __('Expiry date') }}</span>@endif @if($receive)<span>{{ __('Price of one') }}</span>@endif<span></span></div>
    <div class="eq-line-body">
    @foreach($rows as $i => $r)
        @include('admin.equipment.supplies._line', ['i' => $i, 'r' => $r])
    @endforeach
    </div>
    <template>@include('admin.equipment.supplies._line', ['i' => '__i__', 'r' => []])</template>
    <div class="eq-inline" style="justify-content:space-between;margin-top:8px">
        <button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" data-add-line><i class="fas fa-plus"></i> {{ __('Add a line') }}</button>
        @if($receive)<b>{{ __('Total') }}: <span data-lines-total>0</span> FCFA</b>@endif
    </div>
    @error('refused')<span class="err" role="alert">{{ $message }}</span>@enderror
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const box = document.querySelector('.eq-lines[data-mode="{{ $mode }}"]'), body = box.querySelector('.eq-line-body'), tpl = box.querySelector('template');
    const info = @json($supplies->mapWithKeys(fn ($s) => [$s->id => ['u' => $s->unit, 'e' => $s->expires, 'c' => $receive ? $s->last_cost : null]])), stock = @json((object) ($stock ?? []));
    const place = document.getElementById('place_id'), mode = @json($mode), $ = window.jQuery;
    const T = { here: @json(__(':n in this room')), all: @json(__(':n in the store')), none: @json(__('none in this room')), over: @json(__('only :n in this room')), counted: @json(__('unit: :u')) };
    let next = {{ count($rows) }};
    const num = v => parseFloat(String(v).replace(/\s/g, '').replace(',', '.')) || 0;
    const show = line => {
        const id = line.querySelector('[data-item]').value, note = line.querySelector('[data-note]'), s = info[id], q = num(line.querySelector('[data-qty]').value);
        note.className = 'eq-line-note';
        if (!s) { note.textContent = ''; return; }
        const at = stock[id] || {};
        if (mode === 'give' || mode === 'move') {
            const n = place && place.value ? (at[place.value] || 0) : 0;
            note.textContent = !place || !place.value ? T.counted.replace(':u', s.u) : (!n ? T.none : (q > n ? T.over : T.here).replace(':n', n + ' ' + s.u));
            if (place && place.value && q > n) note.classList.add('bad');
        } else if (mode === 'ask') {
            note.textContent = T.all.replace(':n', Object.values(at).reduce((a, b) => a + b, 0) + ' ' + s.u);
        } else {
            note.textContent = T.counted.replace(':u', s.u);
        }
        const exp = line.querySelector('[data-expiry]'); if (exp) exp.required = !!s.e;
    };
    const total = () => { const t = box.querySelector('[data-lines-total]'); if (t) t.textContent = [...body.querySelectorAll('.eq-line')].reduce((a, l) => a + num(l.querySelector('[data-qty]').value) * num(l.querySelector('[data-cost]').value), 0).toLocaleString('en-US', { maximumFractionDigits: 2 }); };
    const ready = line => {
        const sel = line.querySelector('[data-item]');
        const chosen = () => { const s = info[sel.value], c = line.querySelector('[data-cost]'); if (c && s && !c.value && s.c !== null) c.value = s.c; show(line); total(); };
        if ($ && $.fn.select2) { $(sel).select2({ width: '100%' }).on('change', chosen); } else { sel.addEventListener('change', chosen); }
        line.addEventListener('input', () => { show(line); total(); });
        line.querySelector('[data-drop]').addEventListener('click', () => { line.remove(); total(); });
        show(line);
    };
    body.querySelectorAll('.eq-line').forEach(ready);
    box.querySelector('[data-add-line]').addEventListener('click', () => {
        const d = document.createElement('div'); d.innerHTML = tpl.innerHTML.replaceAll('__i__', next++);
        const line = d.querySelector('.eq-line'); body.appendChild(line); ready(line);
    });
    if (place) { const again = () => body.querySelectorAll('.eq-line').forEach(show); $ && $.fn.select2 ? $(place).on('change', again) : place.addEventListener('change', again); }
    total();
});
</script>
