@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        @php $num = fn ($n) => \App\Models\Supply\Supply::number($n); $today = today()->toDateString(); @endphp
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $supply->name }}</h4><p class="eq-sub">{{ collect([$supply->kind, $supply->notes])->filter()->implode(' · ') }}</p></div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.index') }}">{{ __('All supplies') }}</a>
                @can('supply-store')
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.edit', $supply->id) }}">{{ __('Edit') }}</a>
                @if($supply->usable > 0)<a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.supplies.give') }}">{{ __('Give out') }}</a>@endif
                @endcan
            </div>
        </div>
        @error('refused')<div class="eq-stop" role="alert" style="margin-bottom:12px">{{ $message }}</div>@enderror
        <div class="eq-tiles">
            <div class="eq-tile {{ $supply->isLow() ? 'bad' : '' }}"><b>{{ $num($supply->usable) }}</b>{{ __(':unit left to use', ['unit' => $supply->unit]) }}</div>
            <div class="eq-tile"><b>{{ $supply->least ? $num($supply->least) : __('None') }}</b>{{ __('warning level') }}</div>
            @if($costs)<div class="eq-tile"><b>{{ $supply->last_cost !== null ? number_format($supply->last_cost) : __('None') }}</b>{{ __('FCFA, last price of one') }}</div>@endif
        </div>
        <div class="eq-card" style="padding:0;margin-bottom:16px"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Store or room') }}</th><th class="eq-num">{{ __('Quantity') }}</th><th>{{ __('Expiry date') }}</th><th></th></tr></thead>
            <tbody>
            @forelse($stocks as $k)
                <tr>
                    <td><b>{{ $k->place?->name }}</b></td><td class="eq-num">{{ $supply->amount($k->quantity) }}</td>
                    <td>{{ \App\Models\Supply\Stock::lotDate($k->lot) }} @if($k->lot !== 'none' && $k->lot < $today)<span class="eq-pill bad">{{ __('Expired') }}</span>@endif</td>
                    <td>@can('supply-approve')<details class="eq-act"><summary>{{ __('Throw away') }}</summary>
                        <form method="post" action="{{ route('admin.equipment.supplies.throw-away', $k->id) }}" class="eq-inline">@csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                            <input class="eq-input" style="flex:0 1 90px" name="quantity" value="{{ $k->quantity }}" inputmode="decimal" required aria-label="{{ __('How many') }}"><input class="eq-input" name="reason" maxlength="250" required placeholder="{{ __('Why? Expired, broken, spoilt') }}" aria-label="{{ __('Why?') }}"><button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Take it out of the stock') }}</button></form></details>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="4"><div class="eq-empty">{{ __('There is none in any room.') }} @can('supply-store')<a href="{{ route('admin.equipment.supplies.deliveries.create') }}">{{ __('Receive a delivery') }}</a>@endcan</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        <h5 class="eq-h">{{ __('History') }}</h5>
        @include('admin.equipment.supplies._book', ['one' => true])
        @can('supply-store')
        @if($moves->total() === 0)<form method="post" action="{{ route('admin.equipment.supplies.destroy', $supply->id) }}" style="margin-top:12px">@csrf @method('DELETE')<button class="eq-btn eq-btn-bad eq-btn-sm" type="submit">{{ __('Remove from the list') }}</button></form>@endif
        @endcan
    </div>
</div>
@endsection
