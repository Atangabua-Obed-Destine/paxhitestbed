@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        @php
            $num = fn ($n) => \App\Models\Supply\Supply::number($n);
            $giving = $ask->state === 'approved' && auth('web')->user()->can('supply-store');
            $sum = fn ($l) => array_sum($stock[$l->supply_item_id] ?? []);
        @endphp
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ $ask->purpose }}</p></div>
            <div class="eq-head-side"><span class="eq-pill {{ $ask->stateColour() }}">{{ $ask->stateLabel() }}</span><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.index') }}">{{ __('All requests') }}</a></div>
        </div>
        @if($mayDecide)@include('admin.equipment._guide', ['topic' => 'supply-approve'])@elseif($giving)@include('admin.equipment._guide', ['topic' => 'supply-give'])@endif
        @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        @error('note')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        <div class="eq-card">
            <dl class="eq-facts" style="margin:0 0 14px">
                <div><dt>{{ __('Asked by') }}</dt><dd>{{ $ask->asker?->name }}, {{ $ask->created_at->format('d/m/Y H:i') }}</dd></div>
                <div><dt>{{ __('For') }}</dt><dd>{{ $ask->department?->title ?? __('The person who asked') }}</dd></div>
                @if($ask->needed_on)<div><dt>{{ __('Needed on') }}</dt><dd>{{ $ask->needed_on->format('d/m/Y') }}</dd></div>@endif
                @if($ask->decided_by)<div><dt>{{ $ask->state === 'refused' ? __('Refused by') : __('Approved by') }}</dt><dd>{{ $ask->decider?->name }}, {{ $ask->decided_at?->format('d/m/Y H:i') }}@if($ask->decision_note)<br>{{ $ask->decision_note }}@endif</dd></div>@endif
            </dl>
            <form method="post" action="{{ $mayDecide ? route('admin.equipment.supplies.requests.approve', $ask->id) : ($giving ? route('admin.equipment.supplies.requests.give', $ask->id) : '#') }}" class="eq-form" style="max-width:none" id="eq-ask">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                @if($giving)<div style="max-width:420px">@include('admin.equipment.supplies._place', ['label' => __('Taken from')])</div>@endif
                <div class="eq-table-wrap"><table class="eq-table">
                    <thead><tr><th>{{ __('Supply') }}</th><th class="eq-num">{{ __('Asked') }}</th>@if($ask->state !== 'waiting')<th class="eq-num">{{ __('Approved') }}</th><th class="eq-num">{{ __('Given') }}</th>@endif @if($mayDecide)<th class="eq-num">{{ __('In the store') }}</th><th>{{ __('Approve') }}</th>@endif @if($giving)<th>{{ __('Give now') }}</th>@endif</tr></thead>
                    <tbody>
                    @foreach($ask->lines as $l)
                        <tr>
                            <td><b>{{ $l->supply?->name }}</b><small>{{ __('unit: :u', ['u' => $l->supply?->unit]) }}</small></td>
                            <td class="eq-num">{{ $num($l->asked) }}</td>
                            @if($ask->state !== 'waiting')<td class="eq-num">{{ $l->approved === null ? '' : $num($l->approved) }}</td><td class="eq-num">{{ $num($l->given) }}</td>@endif
                            @if($mayDecide)<td class="eq-num" @if($sum($l) < $l->asked) style="color:var(--eq-bad)" @endif>{{ $num($sum($l)) }}</td><td><input class="eq-input" style="width:110px" name="approved[{{ $l->id }}]" inputmode="decimal" value="{{ old('approved.' . $l->id, $l->asked) }}" aria-label="{{ __('Approve') }} {{ $l->supply?->name }}"></td>@endif
                            @if($giving)<td>@if($l->toGive() > 0)<input class="eq-input" style="width:110px" name="give[{{ $l->id }}]" inputmode="decimal" data-supply="{{ $l->supply_item_id }}" data-left="{{ $l->toGive() }}" value="{{ old('give.' . $l->id) }}" aria-label="{{ __('Give now') }} {{ $l->supply?->name }}"><small data-here></small>@else<span class="eq-pill good">{{ $l->approved > 0 ? __('All given') : __('Not approved') }}</span>@endif</td>@endif
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @if($mayDecide)
                <div style="max-width:620px"><label class="t" for="note">{{ __('Note') }}</label><input class="eq-input" id="note" name="note" value="{{ old('note') }}" maxlength="250" placeholder="{{ __('Needed only when you refuse, or approve less') }}"></div>
                <div class="eq-inline"><button class="eq-btn eq-btn-good" type="submit">{{ __('Approve') }}</button><button class="eq-btn eq-btn-bad" type="submit" formaction="{{ route('admin.equipment.supplies.requests.refuse', $ask->id) }}">{{ __('Refuse') }}</button></div>
                @elseif($giving)
                <div style="max-width:420px"><label class="t" for="collected_by">{{ __('Collected by') }}</label><input class="eq-input" id="collected_by" name="collected_by" value="{{ old('collected_by', $ask->asker?->name) }}" maxlength="150"></div>
                <div class="eq-inline"><button class="eq-btn eq-btn-primary" type="submit">{{ __('Give out') }}</button>
                    <button class="eq-btn eq-btn-ghost" type="submit" formnovalidate formaction="{{ route('admin.equipment.supplies.requests.close', $ask->id) }}">{{ __('Close: the rest will not be given') }}</button></div>
                @endif
            </form>
            @if($ask->state === 'waiting' && $own && !$mayDecide && auth('web')->user()->can('supply-approve'))<p class="eq-hint">{{ __('It is your own request, so somebody else answers it.') }}</p>@endif
            @if($own && in_array($ask->state, ['waiting', 'approved']) && $ask->lines->sum('given') == 0)
            <form method="post" action="{{ route('admin.equipment.supplies.requests.cancel', $ask->id) }}" style="margin-top:12px">@csrf<button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Cancel my request') }}</button></form>
            @endif
        </div>
        @if($given->isNotEmpty())
        <div class="eq-section"><h5>{{ __('What was given') }}</h5>
            <div class="eq-card">@foreach($given as $slip => $g)<div style="padding:8px 0;border-bottom:1px solid var(--eq-rule)"><b>{{ $g->first()->created_at->format('d/m/Y H:i') }}</b> · {{ $g->groupBy('supply_item_id')->map(fn ($x) => $x->first()->supply?->name . ' (' . $num(-$x->sum('change')) . ')')->implode(', ') }}
                <small style="display:block;color:var(--eq-muted)">{{ $g->first()->place?->name }} · {{ __('by :name', ['name' => $g->first()->doer?->name]) }}{{ $g->first()->collected_by ? ' · ' . __('collected by :name', ['name' => $g->first()->collected_by]) : '' }}</small>
                @canany(['supply-view', 'supply-store', 'supply-approve'])<a href="{{ route('admin.equipment.supplies.slip', $slip) }}">{{ __('Paper to sign') }}</a>@endcanany</div>@endforeach</div></div>
        @endif
        @if($giving)
        <script>
        document.addEventListener('DOMContentLoaded', () => {
            const stock = @json((object) $stock), place = document.getElementById('place_id'), $ = window.jQuery, T = @json(__(':n in this room'));
            const typed = @json(old('give') !== null);
            const fill = first => document.querySelectorAll('[data-supply]').forEach(i => {
                const here = (stock[i.dataset.supply] || {})[place.value] || 0;
                i.parentNode.querySelector('[data-here]').textContent = place.value ? T.replace(':n', here) : '';
                if (!(first && typed) && place.value) i.value = Math.min(here, parseFloat(i.dataset.left)) || 0;
            });
            fill(true);
            $ && $.fn.select2 ? $(place).on('change', () => fill(false)) : place.addEventListener('change', () => fill(false));
        });
        </script>
        @endif
    </div>
</div>
@endsection
