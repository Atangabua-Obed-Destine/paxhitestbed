@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.statistics._style')
@php
    $here = array_filter(['of' => $of, 'by' => $by, 'is' => $is, 'sex' => $sex], fn ($v) => $v !== null) + $stats->link();
    $mayEdit = auth()->user()->can($of === 'staff' ? 'user-edit' : 'student-edit');
    $toFix = $by === 'check' || in_array($is, ['none', 'unclear'], true);
    $open = fn ($r) => route('admin.' . ($of === 'staff' ? 'user' : 'student') . ($toFix && $mayEdit ? '.edit' : '.show'), $r->id);
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">{{ trans_choice(':count person|:count people', $rows->count(), ['count' => number_format($rows->count())]) }}. {{ $of === 'staff' ? __('Active today') : $stats->scope() }}.
                    @if($toFix && $mayEdit && $rows->isNotEmpty()) {{ __('Click a name to put the record right.') }}@endif
                </p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.report.statistics', $stats->link()) }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('Back to the figures') }}</a>
                @if($rows->isNotEmpty())<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.report.statistics.people', $here + ['excel' => 1]) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> {{ __('Excel') }}</a>@endif
            </div>
        </div>
        <div class="eq-card" style="padding:0;overflow:hidden">
            @if($rows->isEmpty())
            <div class="eq-empty">{{ __('Nobody.') }}</div>
            @else
            <div class="eq-table-wrap">
                <table class="eq-table">
                    <thead><tr><th scope="col">#</th>@foreach($columns as $heading => $value)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
                    <tbody>
                    @foreach($rows as $r)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        @foreach($columns as $heading => $value)
                        <td>@if($heading === __('Name'))<a href="{{ $open($r) }}">{{ $value($r) }}</a>@else{{ $value($r) }}@endif</td>
                        @endforeach
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
