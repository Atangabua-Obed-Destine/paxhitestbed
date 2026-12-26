@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.performance._style')
@php
    use App\Services\Academic\Performance;
    $p = fn ($v) => $v === null ? '–' : $v . '%';
    $here = fn (array $change = []) => route('admin.performance.index', $change + ['tab' => $tab] + $of->link());
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('Performance') }}</h4>
                <p class="eq-sub">{{ $of->scopeLine() }}</p>
            </div>
            @if(!$of->mine)
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.follow-ups') }}"><i class="fas fa-tasks" aria-hidden="true"></i> {{ __('Follow-ups') }}@if($open->flatten()->count()) ({{ $open->flatten()->count() }})@endif</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.print', $of->link()) }}" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> {{ __('Print') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.excel', $of->link()) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> {{ __('Excel') }}</a>
            </div>
            @endif
        </div>

        @include('admin.performance._filters', ['action' => route('admin.performance.index'), 'keep' => ['tab' => $tab]])

        <nav class="pf-tabs" aria-label="{{ __('Performance') }}">
            @foreach($tabs as $k => $label)<a href="{{ $here(['tab' => $k]) }}" @if($tab === $k) aria-current="page" @endif>{{ __($label) }}</a>@endforeach
        </nav>

        @if($of->rows()->isEmpty())
        <div class="eq-card eq-empty">{{ $of->mine ? __('You have no courses with students for these choices.') : __('Nobody is registered for a course for these choices.') }}</div>
        @else
        @include('admin.performance._' . $tab)
        @endif
    </div>
    @if($may)@include('admin.performance._act')@endif
</div>
@include('admin.performance._script')
@endsection
