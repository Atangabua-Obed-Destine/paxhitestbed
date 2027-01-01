@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ $sale->created_at->format('d/m/Y H:i') }}, {{ __('sold by :name', ['name' => $sale->seller?->name]) }}</p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.sales.index') }}">{{ __('All receipts') }}</a><a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.shop.receipt', $sale->id) }}"><i class="fas fa-print"></i> {{ __('Print it again') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => 'shop-back'])
    @if($errors->any())<div class="eq-stop" role="alert" style="margin:0 0 14px">{{ $errors->first() }}</div>@endif
    <div class="eq-card" style="margin-bottom:16px"><dl class="eq-facts" style="margin:0">
        <div><dt>{{ __('Buyer') }}</dt><dd>{{ $sale->buyer() }}</dd></div><div><dt>{{ __('Total') }}</dt><dd><b>{{ number_format($sale->total) }} FCFA</b></dd></div><div><dt>{{ __('Paid by') }}</dt><dd>{{ $sale->methodLabel() }} {{ $sale->reference }}</dd></div>
        @canany(['shop-manage', 'shop-cash'])<div><dt>{{ __('Till') }}</dt><dd><a href="{{ route('admin.equipment.shop.tills.show', $sale->till_id) }}">{{ __('No. :n', ['n' => $sale->till_id]) }}</a></dd></div>@endcanany
    </dl></div>
    @can('shop-sell')
        @if(!$may)<div class="eq-info" style="margin-bottom:14px">{{ __('This was sold more than :n days ago. Only the person who manages the shop can take it back.', ['n' => $days]) }}</div>
        @elseif(!$till)<div class="eq-info" style="margin-bottom:14px">{{ __('To take something back, open your till first.') }} <a href="{{ route('admin.equipment.shop.sell') }}"><b>{{ __('Open the till') }}</b></a></div>@endif
    @endcan
    <div class="eq-card">
        @foreach($sale->lines as $l)
        @php $others = $l->supply ? ($sizes[$l->supply->shop_product_id] ?? collect())->where('id', '<>', $l->supply_item_id)->filter(fn ($s) => abs($s->sale_price - $l->price) < 0.01) : collect(); @endphp
        <div style="padding:12px 0;{{ $loop->last ? '' : 'border-bottom:1px solid var(--eq-rule)' }}">
            <div class="eq-inline" style="justify-content:space-between"><span><b style="color:var(--eq-ink)">{{ $l->quantity }} × {{ $l->name }}</b>@if($l->sheet_id) <a href="{{ route('admin.equipment.shop.given.show', $l->sheet_id) }}">{{ __('Open the sheet') }}</a>@endif @if($l->returned)<span class="eq-pill warn">{{ $l->kept() ? __(':n came back', ['n' => $l->returned]) : __('Came back') }}</span>@endif</span><span>{{ number_format($l->price) }} FCFA</span></div>
            @if($may && $till && $l->kept() > 0 && (!($l->loan_id || $l->sheet_id) || auth('web')->user()->can('shop-manage')))
            <details class="eq-act" style="margin-top:6px" @if(old('line') == $l->id) open @endif><summary>{{ __('Take it back') }}</summary>
                <form method="post" action="{{ route('admin.equipment.shop.back', $l->id) }}" class="eq-form" data-back>@csrf<input type="hidden" name="once" value="{{ Str::uuid() }}"><input type="hidden" name="line" value="{{ $l->id }}">
                    <div class="eq-inline" style="gap:8px 18px"><label class="eq-check" style="margin:0"><input type="radio" name="what" value="money" @checked(old('what', $others->isEmpty() ? 'money' : 'size') === 'money' || $others->isEmpty())> {{ __('Give the money back') }}</label>@if($others->isNotEmpty())<label class="eq-check" style="margin:0"><input type="radio" name="what" value="size" @checked(old('what', 'size') === 'size')> {{ __('Another size') }}</label>@endif</div>
                    <div class="eq-grid2">
                        <div><label class="t" for="q{{ $l->id }}">{{ __('How many') }}</label><input class="eq-input" id="q{{ $l->id }}" type="number" name="quantity" min="1" max="{{ $l->kept() }}" value="1" required></div>
                        @if($others->isNotEmpty())<div data-size><label class="t" for="n{{ $l->id }}">{{ __('New size') }}</label><select class="eq-select" id="n{{ $l->id }}" name="new_id"><option value="">{{ __('Choose') }}</option>@foreach($others as $s)<option value="{{ $s->id }}">{{ $s->size ?: $s->name }}</option>@endforeach</select></div>@endif
                        @if($l->supply_item_id)<div><label class="t" for="s{{ $l->id }}">{{ __('The item is') }}</label><select class="eq-select" id="s{{ $l->id }}" name="state"><option value="good">{{ __('As new, it goes back in the stock') }}</option><option value="bad">{{ __('Used or damaged, it cannot be sold again') }}</option></select></div>@endif
                        <div><label class="t" for="w{{ $l->id }}">{{ __('Why') }}</label><input class="eq-input" id="w{{ $l->id }}" name="reason" maxlength="250" required placeholder="{{ __('Too small') }}"></div>
                    </div>
                    <div><button class="eq-btn eq-btn-primary eq-btn-sm" type="submit" data-confirm-money="{{ __('Pay back :n FCFA in :how? This cannot be undone.', ['how' => $sale->methodLabel()]) }}" data-price="{{ (int) $l->price }}">{{ __('Save') }}</button></div>
                </form></details>
            @endif
        </div>
        @endforeach
    </div>
    @if($sale->returns->isNotEmpty())
    <div class="eq-section"><h5>{{ __('Brought back') }}</h5><div class="eq-card">@foreach($sale->returns as $b)<div style="padding:7px 0;font-size:14px">{{ $b->created_at->format('d/m/Y H:i') }}: {{ $b->quantity }} × {{ $b->line?->name }}, {{ $b->newLine ? __('exchanged for :a', ['a' => $b->newLine->name]) : __(':n FCFA paid back', ['n' => number_format($b->amount)]) }}. {{ $b->reason }} <small style="color:var(--eq-muted)">{{ $b->doer?->name }}</small></div>@endforeach</div></div>
    @endif
</div></div>
<script>
document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-back]').forEach(f => {
    const size = f.querySelector('[data-size]'), is = () => f.querySelector('[name="what"]:checked').value;
    const show = () => { if (size) { size.hidden = is() !== 'size'; size.querySelector('select').required = is() === 'size'; } };
    f.querySelectorAll('[name="what"]').forEach(r => r.addEventListener('change', show)); show();
    const b = f.querySelector('[data-confirm-money]');
    b.addEventListener('click', e => { if (f.checkValidity() && is() === 'money' && !confirm(b.dataset.confirmMoney.replace(':n', (b.dataset.price * f.elements.quantity.value).toLocaleString('en-US')))) e.preventDefault(); });
}));
</script>
@endsection
