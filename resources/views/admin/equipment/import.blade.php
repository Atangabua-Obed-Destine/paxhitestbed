@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Your whole list at once. You see everything before it is saved.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.index') }}">{{ __('Property list') }}</a></div>
        </div>
        @include('admin.equipment._guide', ['topic' => 'import'])

        @if($read && $read['problems'])
        <div class="eq-card" style="margin-bottom:16px;border-color:#e8b4ae">
            <h5 class="eq-h">{{ trans_choice(':count thing to correct. Nothing was added.|:count things to correct. Nothing was added.', count($read['problems']), ['count' => count($read['problems'])]) }}</h5>
            <div class="eq-table-wrap" style="max-height:380px;overflow-y:auto"><table class="eq-table"><thead><tr><th>{{ __('Row in the file') }}</th><th>{{ __('What to correct') }}</th></tr></thead>
                <tbody>@foreach(array_slice($read['problems'], 0, 200) as $p)<tr><td class="nw">{{ $p['row'] }}</td><td>{{ $p['text'] }}</td></tr>@endforeach</tbody></table></div>
            <p class="eq-hint">{{ __('Correct the file, save it, then choose it again below.') }}</p>
        </div>
        @endif

        @if($read && $token)
        <div class="eq-card" style="margin-bottom:16px">
            <h5 class="eq-h">{{ trans_choice(':count item will be added|:count items will be added', $read['items'], ['count' => number_format($read['items'])]) }}</h5>
            <p class="eq-sub">{{ __('Nothing is saved yet. Check the list, then press the button below it.') }}@if($read['value'] > 0) {{ __('Total cost written in the file: :amount FCFA.', ['amount' => number_format($read['value'])]) }}@endif</p>
            @if($read['newPlaces'])<div class="eq-info" style="margin:10px 0"><b>{{ __('New rooms that will be added:') }}</b> {{ implode(', ', $read['newPlaces']) }}. {{ __('If one of them is only a different spelling of a room you have, correct the file first.') }}</div>@endif
            <div class="eq-table-wrap" style="max-height:460px;overflow-y:auto;margin-top:10px"><table class="eq-table">
                <thead><tr><th>{{ __('Codes') }}</th><th>{{ __('Item') }}</th><th>{{ __('How many') }}</th><th>{{ __('Room') }}</th><th>{{ __('Person') }}</th><th>{{ __('Can be lent') }}</th><th>{{ __('Cost of each') }}</th></tr></thead>
                <tbody>@foreach($read['lines'] as $l)
                    <tr><td class="nw"><b>{{ $l['codes'][0] }}</b>@if($l['many'] > 1)<small>{{ __('to :code', ['code' => end($l['codes'])]) }}</small>@endif</td>
                    <td>{{ $l['data']['name'] }}<small>{{ collect([$l['data']['category'], $l['data']['brand'], $l['data']['serial_number']])->filter()->implode(' · ') }}</small></td>
                    <td>{{ $l['many'] }}</td><td>{{ $l['place'] ?? __('No room') }}@if($l['place_new'])<small>{{ __('new') }}</small>@endif</td><td>{{ $l['keeper'] }}</td>
                    <td>{{ $l['data']['lendable'] ? ($l['data']['students_may_borrow'] ? __('Staff and students') : __('Staff only')) : __('No') }}</td>
                    <td class="nw">{{ $l['data']['cost'] !== null ? number_format($l['data']['cost']) : '' }}</td></tr>
                @endforeach</tbody></table></div>
            <form method="post" action="{{ route('admin.equipment.import.save') }}" class="eq-inline" style="margin-top:14px">
                @csrf <input type="hidden" name="token" value="{{ $token }}">
                <button class="eq-btn eq-btn-good" type="submit">{{ trans_choice('Add this item|Add these :count items', $read['items'], ['count' => number_format($read['items'])]) }}</button>
                <a class="eq-btn eq-btn-ghost" href="{{ route('admin.equipment.import') }}">{{ __('Do not add them') }}</a>
            </form>
        </div>
        @else
        <div class="eq-grid2" style="align-items:start">
            <div class="eq-card">
                <h5 class="eq-h">{{ __('1. Get the empty file') }}</h5>
                <p>{{ __('It has the right columns, one example line, and a second page that explains each column.') }}</p>
                <a class="eq-btn eq-btn-ghost" href="{{ route('admin.equipment.import.template') }}" download><i class="fas fa-download"></i> {{ __('Download the empty file') }}</a>
            </div>
            <div class="eq-card">
                <h5 class="eq-h">{{ __('2. Choose your filled file') }}</h5>
                <form method="post" action="{{ route('admin.equipment.import.check') }}" enctype="multipart/form-data" class="eq-form">
                    @csrf
                    <div><input class="eq-input" type="file" name="file" accept=".xlsx,.xls,.csv" required aria-label="{{ __('Your filled file') }}">@error('file')<span class="err">{{ $message }}</span>@enderror</div>
                    <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Check the file') }}</button></div>
                </form>
            </div>
        </div>
        <div class="eq-section"><h5>{{ __('The columns') }}</h5>
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table"><thead><tr><th>{{ __('Column') }}</th><th>{{ __('Example') }}</th><th>{{ __('How to fill it') }}</th></tr></thead>
                <tbody>@foreach($columns as [$h, $ex, $about])<tr><td class="nw"><b>{{ $h }}</b></td><td>{{ $ex }}</td><td>{{ $about }}</td></tr>@endforeach</tbody></table></div></div>
        </div>
        @endif
    </div>
</div>
@endsection
