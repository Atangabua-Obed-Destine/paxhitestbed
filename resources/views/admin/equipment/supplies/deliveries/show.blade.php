@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        @php $num = fn ($n) => \App\Models\Supply\Supply::number($n); @endphp
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ collect([$d->received_on->format('d/m/Y'), $d->supplier?->title, $d->reference, $d->notes])->filter()->implode(' · ') }}</p></div>
            <div class="eq-head-side">@if($d->undone_at)<span class="eq-pill bad">{{ __('Cancelled') }}</span>@endif<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.deliveries.index') }}">{{ __('All deliveries') }}</a></div></div>
        @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        @error('reason')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Supply') }}</th><th class="eq-num">{{ __('Quantity') }}</th><th>{{ __('Expiry date') }}</th><th class="eq-num">{{ __('Price of one') }}</th><th class="eq-num">{{ __('Total') }}</th></tr></thead>
            <tbody>@foreach($d->lines as $l)<tr><td><a href="{{ route('admin.equipment.supplies.show', $l->supply_item_id) }}"><b>{{ $l->supply?->name }}</b></a></td><td class="eq-num">{{ $l->supply?->amount($l->quantity) }}</td><td>{{ \App\Models\Supply\Stock::lotDate($l->lot) }}</td><td class="eq-num">{{ $l->unit_cost !== null ? $num($l->unit_cost) : __('not written') }}</td><td class="eq-num">{{ $num($l->cost()) }}</td></tr>@endforeach
            <tr><td colspan="4" class="eq-num"><b>{{ __('Total') }}</b></td><td class="eq-num"><b>{{ $num($d->total()) }}</b></td></tr></tbody>
        </table></div></div>
        <p class="eq-hint">{{ __('Received by :name into :place.', ['name' => $d->receiver?->name, 'place' => $d->place?->name]) }}</p>

        @unless($d->undone_at)
        <div class="eq-section"><h5>{{ __('The money') }}</h5><div class="eq-card">
            @if($bill)
                <p style="margin:0">{!! __('It is on bill :number, which is :state.', ['number' => auth('web')->user()->can('supplier-bill-view') ? '<a href="' . e(route('admin.supplier-bill.show', $bill->id)) . '"><b>' . e($bill->number) . '</b></a>' : '<b>' . e($bill->number) . '</b>', 'state' => $bill->status === 'approved' ? __('approved') : __('a draft: nothing is in the accounts yet')]) !!}</p>
            @elseif(!$d->supplier_id)
                <p style="margin:0">{{ __('It was bought without a supplier account. Enter the payment under Expenses, as usual. This page does not record any payment.') }}</p>
            @elseif($d->lines->contains(fn ($l) => $l->unit_cost === null) || $d->total() <= 0)
                <p style="margin:0">{{ __('Some prices are not written, so the bill cannot be prepared from here. The accountant enters it under Supplier bills when the invoice comes.') }}</p>
            @elseif(auth('web')->user()->can('supplier-bill-create'))
                <p>{{ __('If the school pays later, or by the supplier\'s invoice, prepare the bill from this delivery. It is only a draft: you check it on the next page, and nothing goes in the accounts until it is approved there. If it was already paid and entered under Expenses, do not prepare a bill, or it would count twice.') }}</p>
                <form method="post" action="{{ route('admin.equipment.supplies.deliveries.bill', $d->id) }}" class="eq-form">@csrf
                    @foreach($d->lines->unique('supply_item_id') as $l)<div><label class="t" for="cat{{ $l->supply_item_id }}">{{ __('Expense category for :item', ['item' => $l->supply?->name]) }}</label><select class="eq-select select2" id="cat{{ $l->supply_item_id }}" name="categories[{{ $l->supply_item_id }}]"><option value="">{{ __('Choose') }}</option>@foreach($categories as $h => $items)<optgroup label="{{ $h }}">@foreach($items as $c)<option value="{{ $c['id'] }}" @selected(old('categories.' . $l->supply_item_id, $l->supply?->expense_category_id) == $c['id'])>{{ $c['title'] }}</option>@endforeach</optgroup>@endforeach</select></div>@endforeach
                    <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Prepare the bill') }}</button></div>
                </form>
            @else
                <p style="margin:0">{{ __('Not on a bill yet. The accountant can prepare the bill from this page.') }}</p>
            @endif
        </div></div>
        @can('supply-store')@unless($bill)
        <details class="eq-act" style="margin-top:16px"><summary>{{ __('Entered by mistake?') }}</summary>
            <form method="post" action="{{ route('admin.equipment.supplies.deliveries.undo', $d->id) }}" class="eq-inline" style="max-width:640px">@csrf<input class="eq-input" name="reason" maxlength="250" required placeholder="{{ __('Why? For example: entered twice') }}" aria-label="{{ __('Why?') }}"><button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Take it out of the stock again') }}</button></form></details>
        @endunless @endcan
        @endunless
    </div>
</div>
@endsection
