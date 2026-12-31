@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        @php
            $num = fn ($n) => \App\Models\Supply\Supply::number($n);
            $writing = $count->state === 'counting' && auth('web')->user()->can('supply-store');
            $prices = \App\Http\Controllers\Admin\SupplyController::seesPrices();
            $wrong = $lines->filter(fn ($l) => $l->difference() != 0.0);
        @endphp
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Counted by :name, started :date', ['name' => $count->counter?->name, 'date' => $count->created_at->format('d/m/Y')]) }}{{ $count->note ? ' · ' . $count->note : '' }}</p></div>
            <div class="eq-head-side"><span class="eq-pill {{ $count->stateColour() }}">{{ $count->stateLabel() }}</span>@if($count->state === 'counting')<a class="eq-btn eq-btn-ghost eq-btn-sm" target="_blank" href="{{ route('admin.equipment.supplies.counts.sheet', $count->id) }}"><i class="fas fa-print"></i> {{ __('Print the list') }}</a>@endif<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.counts.index') }}">{{ __('All counts') }}</a></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-count'])
        @error('note')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        @if($count->state === 'counting')
            @if($writing)
            <form method="post" action="{{ route('admin.equipment.supplies.counts.update', $count->id) }}" class="eq-form" style="max-width:none">@csrf @method('PUT')
                <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                    <thead><tr><th>{{ __('Supply') }}</th><th>{{ __('Expiry date') }}</th><th>{{ __('How many you see') }}</th><th>{{ __('Remark') }}</th></tr></thead>
                    <tbody>@forelse($lines as $l)<tr><td><b>{{ $l->supply->name }}</b><small>{{ __('unit: :u', ['u' => $l->supply->unit]) }}</small></td><td>{{ \App\Models\Supply\Stock::lotDate($l->lot) }}</td>
                        <td><input class="eq-input" style="width:120px" name="lines[{{ $l->id }}][counted]" inputmode="decimal" autocomplete="off" value="{{ old('lines.' . $l->id . '.counted', $l->counted) }}" aria-label="{{ __('How many') }}: {{ $l->supply->name }}"></td>
                        <td><input class="eq-input" style="min-width:160px" name="lines[{{ $l->id }}][reason]" maxlength="250" value="{{ old('lines.' . $l->id . '.reason', $l->reason) }}" placeholder="{{ __('Broken, spilt, not written down') }}" aria-label="{{ __('Remark') }}: {{ $l->supply->name }}"></td></tr>
                    @empty<tr><td colspan="4"><div class="eq-empty">{{ __('The system has nothing in this room. Write below what you find.') }}</div></td></tr>@endforelse</tbody>
                </table></div></div>
                <div class="eq-card"><h5 class="eq-h">{{ __('On the shelf, but not in the list above') }}</h5>@include('admin.equipment.supplies._lines', ['mode' => 'found'])</div>
                <div style="max-width:620px"><label class="t" for="note">{{ __('Note') }}</label><input class="eq-input" id="note" name="note" maxlength="250" value="{{ old('note', $count->note) }}"></div>
                <div class="eq-inline"><button class="eq-btn eq-btn-ghost" type="submit" name="do" value="save">{{ __('Save, go on later') }}</button><button class="eq-btn eq-btn-primary" type="submit" name="do" value="send">{{ __('Finished: hand it in') }}</button></div>
            </form>
            <form method="post" action="{{ route('admin.equipment.supplies.counts.destroy', $count->id) }}" style="margin-top:14px">@csrf @method('DELETE')<button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Drop this count') }}</button></form>
            @else<div class="eq-card"><div class="eq-empty">{{ __('It is still being counted. You can answer when it is handed in.') }}</div></div>@endif
        @else
            @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
            <div class="eq-tiles">
                <div class="eq-tile"><b>{{ $lines->count() - $wrong->count() }}</b>{{ __('lines agree') }}</div>
                <div class="eq-tile {{ $wrong->isNotEmpty() ? 'bad' : '' }}"><b>{{ $wrong->count() }}</b>{{ __('lines differ') }}</div>
                @if($prices)<div class="eq-tile"><b>{{ number_format($wrong->filter(fn ($l) => $l->difference() < 0)->sum(fn ($l) => -$l->difference() * (float) $l->supply->last_cost)) }}</b>{{ __('FCFA missing, at the last prices') }}</div>@endif
            </div>
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('Supply') }}</th><th class="eq-num">{{ __('In the system') }}</th><th class="eq-num">{{ __('Counted') }}</th><th class="eq-num">{{ __('Difference') }}</th><th>{{ __('Remark') }}</th></tr></thead>
                <tbody>@foreach($lines->sortBy(fn ($l) => $l->difference() == 0.0) as $l)<tr><td><b>{{ $l->supply->name }}</b><small>{{ $l->lot !== 'none' ? __('expires :date', ['date' => \App\Models\Supply\Stock::lotDate($l->lot)]) : $l->supply->unit }}</small></td><td class="eq-num">{{ $num($l->expected) }}</td><td class="eq-num">{{ $num($l->counted) }}</td>
                    <td class="eq-num">@if($l->difference() != 0.0)<b style="color:var({{ $l->difference() < 0 ? '--eq-bad' : '--eq-warn' }})">{{ $l->difference() > 0 ? '+' : '' }}{{ $num($l->difference()) }}</b>@else<span class="eq-pill good">{{ __('Agrees') }}</span>@endif</td><td>{{ $l->reason }}</td></tr>@endforeach</tbody>
            </table></div></div>
            @if($mayDecide)
            <div class="eq-card" style="margin-top:16px"><form method="post" action="{{ route('admin.equipment.supplies.counts.decide', $count->id) }}" class="eq-form">@csrf
                <p style="margin:0">{{ $wrong->isEmpty() ? __('Everything agrees. Approving changes nothing in the stock.') : trans_choice('If you approve, :count line of the stock is corrected to what was counted.|If you approve, :count lines of the stock are corrected to what was counted.', $wrong->count(), ['count' => $wrong->count()]) }}</p>
                <div><label class="t" for="note">{{ __('Note') }}</label><input class="eq-input" id="note" name="note" maxlength="250" value="{{ old('note') }}" placeholder="{{ __('Needed only when you refuse') }}"></div>
                <div class="eq-inline"><button class="eq-btn eq-btn-good" type="submit" name="answer" value="yes">{{ __('Approve') }}</button><button class="eq-btn eq-btn-bad" type="submit" name="answer" value="no">{{ __('Refuse: count again') }}</button></div>
            </form></div>
            @elseif($count->state === 'waiting')<p class="eq-hint">{{ __('Somebody else, who may approve, now looks at it. The stock has not changed yet.') }}</p>
            @elseif($count->decider)<p class="eq-hint">{{ $count->stateLabel() }}: {{ $count->decider->name }}, {{ $count->decided_at?->format('d/m/Y H:i') }}. {{ $count->decision_note }}</p>@endif
        @endif
    </div>
</div>
@endsection
