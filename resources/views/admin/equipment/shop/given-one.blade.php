@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php
    $me = auth('web')->user(); $manage = $me->can('shop-manage'); $count = $me->canAny(['shop-sell', 'shop-manage']) && !$own && $sheet->lines->sum(fn ($l) => $l->rest()) > 0; $counted = (bool) $sheet->counted_at;
@endphp
<style>
    .gs-l { display: grid; grid-template-columns: minmax(0, 1fr); gap: 6px 14px; padding: 11px 0; border-bottom: 1px solid var(--eq-rule); } .gs-l > b { color: var(--eq-ink); } .gs-l small { display: block; font-weight: 400; color: var(--eq-muted); }
    .gs-n { display: flex; gap: 8px; } .gs-n label { flex: 1 1 0; margin: 0; font-size: 12px; font-weight: 600; color: var(--eq-muted); } .gs-n .eq-input { margin-top: 3px; } .gs-l .rest { align-self: end; font-size: 14px; color: var(--eq-ink); }
    @media (min-width: 768px) { .gs-l { grid-template-columns: minmax(0, 1fr) {{ $manage ? '330px' : '130px' }} 120px; } .gs-l .rest { text-align: right; padding-bottom: 10px; } }
</style>
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $sheet->holder() }}</h4><p class="eq-sub">{{ $sheet->number() }}, <a href="{{ route('admin.equipment.shop.events.show', $sheet->event_id) }}">{{ $sheet->event?->name }}</a></p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.given.index') }}">{{ __('All sheets') }}</a><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.given.sheet', $sheet->id) }}"><i class="fas fa-print"></i> {{ __('Print the sheet') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-events-back'])
    @if($errors->any())<div class="eq-stop" role="alert" style="margin:0 0 14px;font-size:15px">{{ $errors->first() }}</div>@endif
    <div class="eq-sum"><span class="{{ $sheet->state === 'owes' ? 'late' : '' }}"><b>{{ number_format($sheet->owed) }}</b> {{ $counted ? __('FCFA still to pay') : __('FCFA to account for') }}</span><span><b>{{ number_format($paid) }}</b> {{ __('FCFA handed in') }}</span>@if($sheet->waived > 0)<span><b>{{ number_format($sheet->waived) }}</b> {{ __('FCFA cancelled') }}</span>@endif<span class="{{ $sheet->isLate() ? 'late' : '' }}">{{ __('Bring back by :d', ['d' => $sheet->due_on->format('d/m/Y')]) }}</span><span>{{ $sheet->stateLabel() }}</span></div>
    @if($own)<div class="eq-info" style="margin-bottom:14px">{{ __('You took these items yourself, so somebody else counts them and takes the money.') }}</div>@endif

    <div style="display:grid;grid-template-columns:minmax(0,1fr);gap:16px">
    <form method="post" action="{{ route('admin.equipment.shop.given.back', $sheet->id) }}" class="eq-card" id="gs">@csrf<input type="hidden" name="once" value="{{ Str::uuid() }}">
        <h5 class="eq-h">{{ $count ? ($counted ? __('Did something more come back?') : __('1. Count what came back')) : __('The items') }}</h5>
        @foreach($sheet->lines as $l)
        <div class="gs-l" data-line data-rest="{{ $l->rest() }}" data-price="{{ (int) $l->price }}"><b>{{ $l->name }}<small>{{ __(':n taken, :p FCFA each', ['n' => $l->given, 'p' => number_format($l->price)]) }}{{ collect([[$l->back, __(':n brought back', ['n' => $l->back])], [$l->damaged, __(':n damaged or lost', ['n' => $l->damaged])], [$l->free, __(':n given free', ['n' => $l->free])]])->filter(fn ($w) => $w[0])->map(fn ($w) => ', ' . $w[1])->implode('') }}</small></b>
            <span class="gs-n">@if($count && $l->rest() > 0)<label>{{ __('As new') }}<input class="eq-input" type="number" min="0" max="{{ $l->rest() }}" name="rows[{{ $l->id }}][back]" value="{{ old("rows.$l->id.back") }}" placeholder="0"></label>
                @if($manage)<label>{{ __('Damaged, lost') }}<input class="eq-input" type="number" min="0" max="{{ $l->rest() }}" name="rows[{{ $l->id }}][damaged]" value="{{ old("rows.$l->id.damaged") }}" placeholder="0" data-why></label><label>{{ __('Given free') }}<input class="eq-input" type="number" min="0" max="{{ $l->rest() }}" name="rows[{{ $l->id }}][free]" value="{{ old("rows.$l->id.free") }}" placeholder="0" data-why></label>@endif @endif</span>
            <span class="rest"><b data-n>{{ $l->rest() }}</b> {{ $counted ? __('sold') : __('not back') }}</span></div>
        @endforeach
        @if($count)
            @if($manage)<div style="margin-top:12px" id="gs-why" hidden><label class="eq-lbl" for="gs-r" style="margin-top:0">{{ __('Why are they damaged, lost or free?') }}</label><input class="eq-input" id="gs-r" name="reason" maxlength="250" value="{{ old('reason') }}"></div>
            @else<p class="eq-hint">{{ __('Damaged, lost or free items are written by the person who manages the shop.') }}</p>@endif
            @if(!$counted)<label class="eq-check" style="margin:14px 0 0"><input type="checkbox" name="all" value="1" id="gs-all" @checked(old('all'))> <span>{{ __('That is everything. The rest was sold.') }}</span></label>@endif
            <p id="gs-sum" style="margin:12px 0;font-size:15px;color:var(--eq-ink)" role="status"></p>
            <button class="eq-btn eq-btn-primary" type="submit">{{ __('Save the count') }}</button>
        @endif
    </form>

    @if($sheet->owed > 0 && !$own)
    <div class="eq-card" @if($counted) style="order:-1" @endif><h5 class="eq-h">{{ $counted ? __('Take the money') : __('Take money already') }}</h5>
        @can('shop-sell')
            @if(!$till)<div class="eq-info">{{ __('To take money, open your till first.') }} <a href="{{ route('admin.equipment.shop.sell') }}"><b>{{ __('Open the till') }}</b></a></div>
            @else<form method="post" action="{{ route('admin.equipment.shop.given.pay', $sheet->id) }}" class="eq-form" id="gp">@csrf<input type="hidden" name="once" value="{{ Str::uuid() }}">
                <div class="eq-grid2"><div><label class="t" for="gp-a">{{ __('Amount, in FCFA') }}</label><input class="eq-input" id="gp-a" name="amount" inputmode="numeric" maxlength="20" autocomplete="off" required value="{{ old('amount', $counted ? (int) $sheet->owed : '') }}"><span class="help">{{ __('Write what is really handed in. It can be a part.') }}</span></div>
                    <div><label class="t" for="gp-m">{{ __('Paid by') }}</label><select class="eq-select" id="gp-m" name="method">@foreach($methods as $k => $l)<option value="{{ $k }}" @selected(old('method') == $k)>{{ $l }}</option>@endforeach</select></div></div>
                <div id="gp-ref" hidden><label class="t" for="gp-r">{{ __('Transaction number in the message') }}</label><input class="eq-input" id="gp-r" name="reference" maxlength="80" autocomplete="off" value="{{ old('reference') }}"></div>
                <div><button class="eq-btn eq-btn-good" type="submit">{{ __('Take the money and print the receipt') }}</button></div></form>@endif
        @else<div class="eq-info">{{ __('The money is taken by a person who sells in the shop, with their till open.') }}</div>@endcan
    </div>
    @endif

    </div>

    @if($manage && ($sheet->state === 'owes' || $sheet->waived > 0))
    <div class="eq-card" style="margin-top:16px">
        @if($sheet->waived > 0)<h5 class="eq-h">{{ __('Cancelled money') }}</h5><p>{{ __(':n FCFA, by :who on :d: :why', ['n' => number_format($sheet->waived), 'who' => $sheet->waiver?->name, 'd' => $sheet->waived_at?->format('d/m/Y'), 'why' => $sheet->waive_reason]) }}</p>@if($mayWaive)<form method="post" action="{{ route('admin.equipment.shop.given.unwaive', $sheet->id) }}">@csrf<button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit" onclick="return confirm(@js(__('Ask :who for this money again?', ['who' => $sheet->holder()])))">{{ __('Ask for it again') }}</button></form>@endif
        @elseif($mayWaive)<details class="eq-act" @if(old('waive')) open @endif><summary>{{ __('The missing money will not be paid') }}</summary><form method="post" action="{{ route('admin.equipment.shop.given.waive', $sheet->id) }}" class="eq-form">@csrf<input type="hidden" name="waive" value="1"><div><label class="t" for="gw">{{ __('Why?') }}</label><input class="eq-input" id="gw" name="reason" maxlength="245" required></div><div><button class="eq-btn eq-btn-bad eq-btn-sm" type="submit" onclick="return this.form.checkValidity() ? confirm(@js(__('Cancel :n FCFA? Your name and the reason stay on the sheet.', ['n' => number_format($sheet->owed)]))) : true">{{ __('Cancel :n FCFA', ['n' => number_format($sheet->owed)]) }}</button></div></form></details>
        @else<p class="eq-hint" style="margin:0">{{ __('To cancel the missing money, ask another person who manages the shop: you gave these items out.') }}</p>@endif
    </div>
    @endif

    @if($sheet->payments->isNotEmpty() || $sheet->backs->isNotEmpty())
    <div class="eq-section"><h5>{{ __('What happened') }}</h5><div class="eq-card">
        <div style="padding:6px 0;font-size:14px">{{ $sheet->created_at->format('d/m/Y H:i') }}: {{ __('given out by :name, from :place', ['name' => $sheet->giver?->name, 'place' => $sheet->place?->name]) }}</div>
        @foreach($sheet->backs as $b)<div class="eq-inline" style="justify-content:space-between;padding:6px 0;font-size:14px"><span @if($b->undone_at) style="text-decoration:line-through;color:var(--eq-muted)" @endif>{{ $b->created_at->format('d/m/Y H:i') }}: {{ $b->line?->name }}, {{ $b->words() }}. {{ $b->reason }} {{ $b->doer?->name }}</span>@if($b->undone_at)<small style="color:var(--eq-muted)">{{ __('undone by :name', ['name' => $b->undoer?->name]) }}</small>@elseif($manage && !$own)<form method="post" action="{{ route('admin.equipment.shop.given.undo-back', $b->id) }}">@csrf<button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit" onclick="return confirm(@js(__('Undo this count? The items leave the stock again.')))">{{ __('Undo') }}</button></form>@endif</div>@endforeach
        @foreach($sheet->payments as $p)<div style="padding:6px 0;font-size:14px">{{ $p->created_at->format('d/m/Y H:i') }}: {{ __(':n FCFA handed in to :name', ['n' => number_format($p->price), 'name' => $p->sale?->seller?->name]) }}, <a href="{{ route('admin.equipment.shop.sales.show', $p->sale_id) }}">{{ $p->sale?->number }}</a> @if(!$p->kept())<span class="eq-pill warn">{{ __('Given back') }}</span>@else<span class="eq-pill {{ $p->sale?->till?->state === 'received' ? 'good' : 'muted' }}">{{ $p->sale?->till?->state === 'received' ? __('In the accounts') : __('Not received by the accountant yet') }}</span>@endif</div>@endforeach
    </div></div>
    @endif
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const money = n => Number(n).toLocaleString('en-US'), g = document.getElementById('gs'), s = document.getElementById('gs-sum'), p = document.getElementById('gp');
    if (g && s) {
        const T = { sold: @json(__('Sold: :n. To hand in: :t FCFA.')), out: @json(__('Still with the person: :n, worth :t FCFA.')), paid: {{ (float) ($paid + $sheet->waived) }}, counted: @json($counted), sure: @json(__('Save this count?')), all: document.getElementById('gs-all'), why: document.getElementById('gs-why') };
        const draw = () => {
            let n = 0, t = 0, why = false;
            g.querySelectorAll('[data-line]').forEach(l => { let r = +l.dataset.rest; l.querySelectorAll('input').forEach(i => { r -= +i.value || 0; if (i.hasAttribute('data-why') && +i.value > 0) why = true; }); r = Math.max(0, r); l.querySelector('[data-n]').textContent = r; n += r; t += r * l.dataset.price; });
            s.textContent = (T.counted || (T.all && T.all.checked) ? T.sold : T.out).replace(':n', n).replace(':t', money(Math.max(0, t - T.paid))); if (T.why) { T.why.hidden = !why; T.why.querySelector('input').required = why; }
        };
        g.addEventListener('input', draw); draw();
        g.addEventListener('submit', e => { if (!confirm(s.textContent + '\n\n' + T.sure)) { e.preventDefault(); e.stopImmediatePropagation(); } }, true);
    }
    if (p) {
        const ref = document.getElementById('gp-ref'), m = p.elements.method, show = () => { ref.hidden = m.value == 1; ref.querySelector('input').required = m.value != 1; }; m.addEventListener('change', show); show();
        p.addEventListener('submit', e => { if (!confirm(@json(__('Is this money in your hand? :n FCFA, :how')).replace(':n', money(String(p.elements.amount.value).replace(/[\s,]/g, ''))).replace(':how', m.selectedOptions[0].text))) { e.preventDefault(); e.stopImmediatePropagation(); } }, true);
    }
});
</script>
@endsection
