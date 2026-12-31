@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('What is away for repair, and how the last ones ended.') }}</p></div>
            <div class="eq-head-side">@can('equipment-manage')<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.repairs.create') }}"><i class="fas fa-tools"></i> {{ __('Send for repair') }}</a>@endcan</div>
        </div>
        @can('equipment-manage')@include('admin.equipment._guide', ['topic' => 'repair'])@endcan

        @if($unwritten->isNotEmpty())
        <div class="eq-info" style="margin-bottom:14px">{{ __('Marked "Being repaired" with no repair written down:') }}
            @foreach($unwritten as $i)<a href="{{ auth('web')->user()->can('equipment-manage') ? route('admin.equipment.repairs.create', ['item' => $i->id]) : route('admin.equipment.history.item', $i->id) }}"><b>{{ $i->code }}</b></a>{{ $loop->last ? '.' : ',' }} @endforeach
            {{ __('Open one to say what is wrong and who has it.') }}</div>
        @endif

        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Problem') }}</th><th>{{ __('With') }}</th><th>{{ __('Since') }}</th><th>{{ __('Expected') }}</th>@can('equipment-manage')<th></th>@endcan</tr></thead>
            <tbody>
            @forelse($open as $r)
                @php $bag = $errors->getBag('repair' . $r->id); @endphp
                <tr class="{{ $r->isLate() ? 'late' : '' }}">
                    <td><a href="{{ route('admin.equipment.history.item', $r->equipment_item_id) }}"><b>{{ $r->item->code }}</b></a><small>{{ $r->item->name }}</small></td>
                    <td>{{ $r->problem }}</td>
                    <td>{{ $r->sent_to }}</td>
                    <td class="nw">{{ $r->sent_on->format('d/m/Y') }}<small>{{ trans_choice(':count day|:count days', $r->sent_on->diffInDays(today()), ['count' => $r->sent_on->diffInDays(today())]) }}</small></td>
                    <td class="nw">{{ optional($r->expected_on)->format('d/m/Y') }}@if($r->isLate())<small style="color:var(--eq-bad)">{{ __('late') }}</small>@endif</td>
                    @can('equipment-manage')
                    <td style="min-width:230px">
                        <details class="eq-act" @if($bag->any()) open @endif>
                            <summary>{{ __('It is back') }}</summary>
                            <form method="post" action="{{ route('admin.equipment.repairs.finish', $r->id) }}" class="eq-form">
                                @csrf
                                <div><label class="t" for="o{{ $r->id }}">{{ __('How did it end?') }}</label><select class="eq-select" id="o{{ $r->id }}" name="outcome"><option value="fixed">{{ __('Fixed, back in use') }}</option><option value="beyond_repair" @selected($bag->any() && old('outcome') === 'beyond_repair')>{{ __('Cannot be repaired') }}</option></select></div>
                                <div><label class="t" for="d{{ $r->id }}">{{ __('Day it came back') }}</label><input class="eq-input" id="d{{ $r->id }}" type="date" name="finished_on" max="{{ today()->toDateString() }}" value="{{ $bag->any() ? old('finished_on') : today()->toDateString() }}" required></div>
                                <div><label class="t" for="c{{ $r->id }}">{{ __('What the repair cost') }}</label><input class="eq-input" id="c{{ $r->id }}" type="number" min="0" step="1" name="cost" value="{{ $bag->any() ? old('cost') : '' }}"><span class="help">{{ __('Only a note. Enter the payment under Expenses.') }}</span></div>
                                <div><label class="t" for="n{{ $r->id }}">{{ __('What was done') }}</label><input class="eq-input" id="n{{ $r->id }}" name="result_note" maxlength="500" value="{{ $bag->any() ? old('result_note') : '' }}"></div>
                                @foreach($bag->all() as $e)<span class="err">{{ $e }}</span>@endforeach
                                <div><button class="eq-btn eq-btn-good eq-btn-sm" type="submit">{{ __('Close the repair') }}</button></div>
                            </form>
                        </details>
                    </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="6"><div class="eq-empty">{{ __('Nothing is away for repair.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>

        @if($closed->isNotEmpty())
        <div class="eq-section">
            <h5>{{ __('Finished') }}</h5>
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Problem') }}</th><th>{{ __('With') }}</th><th>{{ __('Away') }}</th><th>{{ __('Result') }}</th><th>{{ __('Cost') }}</th></tr></thead>
                <tbody>@foreach($closed as $r)
                    <tr><td>@if($r->item && !$r->item->trashed())<a href="{{ route('admin.equipment.history.item', $r->equipment_item_id) }}"><b>{{ $r->item->code }}</b></a>@else<b>{{ optional($r->item)->code }}</b>@endif<small>{{ optional($r->item)->name }}</small></td><td>{{ $r->problem }}</td><td>{{ $r->sent_to }}</td>
                    <td class="nw">{{ $r->sent_on->format('d/m/Y') }} - {{ $r->finished_on->format('d/m/Y') }}</td>
                    <td><span class="eq-pill {{ $r->outcome === 'fixed' ? 'good' : 'bad' }}">{{ $r->outcome === 'fixed' ? __('Fixed') : __('Could not be repaired') }}</span>@if($r->result_note)<small>{{ $r->result_note }}</small>@endif</td>
                    <td class="nw">{{ $r->cost !== null ? number_format($r->cost) : '' }}</td></tr>
                @endforeach</tbody>
            </table></div></div>
        </div>
        @endif
    </div>
</div>
@endsection
