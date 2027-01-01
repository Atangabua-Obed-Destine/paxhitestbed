@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
@php $cash = $till->money->firstWhere('method', 1); $d = $till->difference(); $label = fn ($m) => \App\Support\PaymentMethod::label($m); $url = fn ($r) => route("admin.equipment.shop.tills.$r", $till->id); @endphp
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }} <span class="eq-pill {{ $till->stateColour() }}" style="vertical-align:middle">{{ $till->stateLabel() }}</span></h4><p class="eq-sub">{{ $till->seller?->name }}, {{ $till->place?->name }}. {{ $till->opened_at->format('d/m/Y H:i') }}{{ $till->closed_at ? ' - ' . $till->closed_at->format($till->closed_at->isSameDay($till->opened_at) ? 'H:i' : 'd/m/Y H:i') : '' }}</p></div>
        <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.shop.tills.index') }}">{{ __('All tills') }}</a></div></div>
    @include('admin.equipment._guide', ['topic' => auth('web')->user()->can('shop-cash') ? 'shop-money' : 'shop-till'])
    @error('refused')<div class="eq-stop" role="alert" style="margin:0 0 14px">{{ $message }}</div>@enderror

    @if($till->state !== 'open')
    <div class="eq-card" style="margin-bottom:16px">
        <h5 class="eq-h">{{ __('The money') }}</h5>
        <div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Paid by') }}</th><th class="eq-num">{{ __('To hand over') }}</th><th class="eq-num">{{ __('Received') }}</th><th class="eq-num">{{ __('Difference') }}</th></tr></thead>
            <tbody>@foreach($till->money as $m)<tr><td>{{ $label($m->method) }}</td><td class="eq-num"><b>{{ number_format($m->expected) }}</b></td><td class="eq-num">{{ $m->received === null ? __('Not yet') : number_format($m->received) }}</td><td class="eq-num">{{ $m->received === null ? '' : number_format($m->received - $m->expected) }}</td></tr>@endforeach</tbody>
        </table></div>
        <dl class="eq-facts">
            <div><dt>{{ __('Counted in the drawer') }}</dt><dd>{{ number_format($till->counted_cash) }} FCFA</dd></div>
            <div><dt>{{ __('Change it started with, stays with the seller') }}</dt><dd>{{ number_format($till->opening_change) }} FCFA</dd></div>
            <div><dt>{{ __('The count') }}</dt><dd>@if($d == 0)<span class="eq-pill good">{{ __('Right') }}</span>@else<span class="eq-pill {{ $d < 0 ? 'bad' : 'warn' }}">{{ $d < 0 ? __(':n FCFA short', ['n' => number_format(-$d)]) : __(':n FCFA too much', ['n' => number_format($d)]) }}</span>@endif</dd></div>
            @if($till->close_note)<div><dt>{{ __('The seller says') }}</dt><dd>{{ $till->close_note }}</dd></div>@endif
            @if($till->received_at)<div><dt>{{ __('Received by') }}</dt><dd>{{ $till->receiver?->name }}, {{ $till->received_at->format('d/m/Y H:i') }}</dd></div>@endif
            @if($till->receive_note)<div><dt>{{ __('About the difference') }}</dt><dd>{{ $till->receive_note }}</dd></div>@endif
        </dl>
        @if($till->notes_counted)<p class="eq-hint">{{ __('Notes and coins') }}: {{ collect($till->notes_counted)->filter()->map(fn ($k, $n) => $k . ' × ' . number_format($n))->implode(', ') }}</p>@endif
        @if($mayUndo)
        <div class="eq-acts"><details class="eq-act"><summary>{{ __('Cancel the receipt of this money') }}</summary><p class="eq-hint" style="margin:0 0 8px">{{ __('Only for a mistake. The income is taken out of the accounts, and the till waits to be received again.') }}</p><form method="post" action="{{ $url('undo') }}">@csrf<button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Yes, cancel it') }}</button></form></details></div>
        @endif
    </div>
    @endif

    @if($till->state === 'closed')
    @can('shop-cash')
    <div class="eq-card" style="margin-bottom:16px" id="receive">
        @if($notReady)
            <h5 class="eq-h">{{ __('Receive the money') }}</h5><div class="eq-info">{{ $notReady }} <a href="{{ route('admin.equipment.shop.settings') }}"><b>{{ __('Shop settings') }}</b></a></div>
        @elseif(!$may)
            <h5 class="eq-h">{{ __('Receive the money') }}</h5><div class="eq-info">{{ __('This is your own till. Somebody else has to receive its money.') }}</div>
        @elseif($plan)
            <h5 class="eq-h">{{ __('Check before it goes into the accounts') }}</h5>
            <div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('Paid by') }}</th><th class="eq-num">{{ __('To hand over') }}</th><th class="eq-num">{{ __('You received') }}</th><th>{{ __('Goes into') }}</th><th>{{ __('Recorded as') }}</th></tr></thead>
                <tbody>@foreach($plan['lines'] as $l)<tr><td>{{ $l['method'] }}</td><td class="eq-num">{{ number_format($l['expected']) }}</td><td class="eq-num"><b>{{ number_format($l['received']) }}</b></td>
                    @if($l['received'] > 0)<td>{{ $l['account']?->title }}<small>{{ $l['into']?->account_code }} {{ $l['into']?->account_name }}</small></td><td>{{ $plan['category']?->title }}<small>{{ $l['from']?->account_code }} {{ $l['from']?->account_name }}</small></td>@else<td colspan="2">{{ __('Nothing is recorded') }}</td>@endif</tr>@endforeach</tbody>
            </table></div>
            <p style="margin:12px 0">{{ __('Income of :n FCFA under ":c", dated :d.', ['c' => $plan['category']?->title, 'n' => number_format($plan['received']), 'd' => \Carbon\Carbon::parse($plan['date'])->format('d/m/Y')]) }}</p>
            @if($plan['missing'] != 0)<div class="eq-stop" style="margin-bottom:12px">{{ $plan['missing'] < 0 ? __(':n FCFA are missing.', ['n' => number_format(-$plan['missing'])]) : __('There are :n FCFA too much.', ['n' => number_format($plan['missing'])]) }} {{ __('It is recorded on this till under the name of the seller.') }}@if($typed['note'])<br>{{ $typed['note'] }}@endif</div>@endif
            <form method="post" action="{{ $url('receive') }}" class="eq-inline">@csrf
                @foreach($typed['received'] as $k => $v)<input type="hidden" name="received[{{ $k }}]" value="{{ $v }}">@endforeach @foreach($typed['accounts'] as $k => $v)<input type="hidden" name="accounts[{{ $k }}]" value="{{ $v }}">@endforeach<input type="hidden" name="note" value="{{ $typed['note'] }}">
                <button class="eq-btn eq-btn-good" type="submit">{{ __('Yes, I have this money') }}</button><a class="eq-btn eq-btn-ghost" href="{{ $url('show') }}#receive">{{ __('Change it') }}</a>
            </form>
        @else
            <h5 class="eq-h">{{ __('Receive the money') }}</h5>
            <form method="post" action="{{ $url('check') }}" class="eq-form">@csrf
                <p class="eq-sub" style="margin:0">{{ __('Count it with the seller. Write what you really received, without the change the till started with.') }}</p>
                @foreach($till->money as $m)
                <div class="eq-grid2">
                    <div><label class="t" for="r{{ $m->method }}">{{ __('Received: :how', ['how' => $label($m->method)]) }}</label><input class="eq-input" id="r{{ $m->method }}" name="received[{{ $m->method }}]" inputmode="numeric" required maxlength="20" value="{{ old("received.$m->method") }}"><span class="help">{{ __(':n FCFA to hand over', ['n' => number_format($m->expected)]) }}</span></div>
                    @if($accounts->isNotEmpty())<div><label class="t" for="a{{ $m->method }}">{{ __('Put into') }}</label><select class="eq-select" id="a{{ $m->method }}" name="accounts[{{ $m->method }}]"><option value="">{{ __('The usual cash account') }}</option>@foreach($accounts as $a)<option value="{{ $a->id }}" @selected(old("accounts.$m->method") == $a->id)>{{ $a->title }}</option>@endforeach</select></div>@endif
                </div>
                @endforeach
                <div><label class="t" for="note">{{ __('If it is not the same amount, why?') }}</label><input class="eq-input" id="note" name="note" maxlength="500" value="{{ old('note') }}"></div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Check') }}</button></div>
            </form>
        @endif
    </div>
    @elseif((int) $till->seller_id === (int) auth('web')->id())<div class="eq-info" style="margin-bottom:16px">{{ __('Hand this money to the accountant. It stays under your name until they confirm it here.') }}</div>
    @endcan
    @endif

    @if($returns->isNotEmpty())
    <div class="eq-section" style="margin-top:0"><h5>{{ __('Brought back') }}</h5><div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Item') }}</th><th class="eq-num">{{ __('Paid back') }}</th><th>{{ __('Why') }}</th></tr></thead>
        <tbody>@foreach($returns as $b)<tr><td class="nw"><a href="{{ route('admin.equipment.shop.sales.show', $b->sale_id) }}">{{ $b->sale?->number }}</a><small>{{ $b->created_at->format('H:i') }}</small></td><td>{{ $b->quantity }} × {{ $b->line?->name }}@if($b->newLine)<small>{{ __('for :a', ['a' => $b->newLine->name]) }}</small>@endif @if($b->line?->supply_item_id && !$b->restocked)<span class="eq-pill warn">{{ __('Cannot be sold again') }}</span>@endif</td><td class="eq-num">{{ $b->amount > 0 ? number_format($b->amount) : __('Exchanged') }}</td><td>{{ $b->reason }}</td></tr>@endforeach</tbody>
    </table></div></div></div>
    @endif
    <div class="eq-section" style="{{ $returns->isEmpty() ? 'margin-top:0' : '' }}"><h5>{{ __('Sales') }}</h5><div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
        <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Buyer') }}</th><th>{{ __('Items') }}</th><th class="eq-num">{{ __('Total') }}</th><th>{{ __('Paid by') }}</th></tr></thead>
        <tbody>@forelse($sales as $s)<tr><td class="nw"><a href="{{ route('admin.equipment.shop.sales.show', $s->id) }}"><b>{{ $s->number }}</b></a><small>{{ $s->created_at->format('H:i') }}</small></td><td>{{ $s->buyer() }}</td><td>{{ $s->lines->map(fn ($l) => $l->quantity . ' × ' . $l->name)->implode('; ') }}</td><td class="eq-num">{{ number_format($s->total) }}</td><td>{{ $s->methodLabel() }}<small>{{ $s->reference }}</small></td></tr>
        @empty<tr><td colspan="5"><div class="eq-empty">{{ __('Nothing was sold.') }}</div></td></tr>@endforelse</tbody>
    </table></div></div></div>
    @if($blind)<p class="eq-hint">{{ __('The total appears after you have counted and closed the till.') }} <a href="{{ route('admin.equipment.shop.tills.close') }}">{{ __('Close the till') }}</a></p>@endif
</div></div>
@endsection
