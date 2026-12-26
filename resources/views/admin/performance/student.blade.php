@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.performance._style')
@php
    use App\Services\Academic\Performance;
    $p = fn ($v) => $v === null ? '–' : $v . '%';
    $result = $of->stage === 'result';
    $blank = $rows->contains(fn ($r) => $r->need !== null);
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <a class="eq-back" href="{{ route('admin.performance.index', ['tab' => 'students'] + $of->link()) }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('All students') }}</a>
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $s->name }}</h4>
                <p class="eq-sub">{{ $s->code }}, {{ $s->programme_name }}, {{ __('Year :n', ['n' => $s->level]) }}. {{ __(Performance::PERIODS[$of->period]) }} {{ $of->session?->title }}, {{ __(Performance::STAGES[$of->stage]) }}@if(!$s->active). <b>{{ __('No longer active') }}</b>@endif</p>
            </div>
            <div class="eq-head-side">
                @can('student-view')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.student.show', $s->id) }}"><i class="fas fa-user" aria-hidden="true"></i> {{ __('Student file') }}</a>@endcan
                @if($may)<button type="button" class="eq-btn eq-btn-primary eq-btn-sm" data-act-one="student" data-id="{{ $s->key }}" data-name="{{ $s->name }}">{{ __('Take action') }}</button>@endif
            </div>
        </div>
        <nav class="pf-stages" aria-label="{{ __('Which marks') }}">
            @foreach(Performance::STAGES as $k => $label)<a href="{{ route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $of->link(['stage' => $k])) }}" @if($of->stage === $k) aria-current="page" @endif>{{ __($label) }}</a>@endforeach
        </nav>
        @if($risk)
        <div class="{{ $risk->risk === 'high' ? 'eq-warn' : 'eq-info' }}" style="margin-bottom:16px"><b>{{ $risk->risk === 'high' ? __('Needs help now') : __('Keep an eye') }}</b>: {{ implode(', ', $risk->reasons) }}.</div>
        @endif
        <div class="pf-figs">
            <section class="eq-card pf-fig"><h5>{{ __('Average') }}</h5><span class="n">{{ $p($s->avg) }}</span>
                @if($s->change !== null)<p class="{{ $s->change > 0 ? 'up' : ($s->change < 0 ? 'down' : '') }}">{{ $s->change >= 0 ? __(':n points more than the semester before', ['n' => $s->change]) : __(':n points less than the semester before', ['n' => abs($s->change)]) }}</p>@endif</section>
            @if($result)<section class="eq-card pf-fig"><h5>{{ __('GPA of the period') }}</h5><span class="n">{{ $s->gpa === null ? '–' : number_format($s->gpa, 2) }}</span></section>@endif
            <section class="eq-card pf-fig"><h5>{{ __('Place') }}</h5><span class="n">{{ $s->rank ?? '–' }}</span><p>@if($s->rank){{ __('of :n here, :c of :m in the class', ['n' => $s->of, 'c' => $s->class_rank, 'm' => $s->class_of]) }}@elseif($of->isResit()){{ __('Students are not ranked in a resit.') }}@else{{ __('Not enough marks for a place') }}@endif</p></section>
            <section class="eq-card pf-fig"><h5>{{ __('Courses passed') }}</h5><span class="n">{{ $s->passed }}/{{ $s->in }}</span>@if($s->courses > $s->in)<p>{{ __(':n marks not in or not shown yet', ['n' => $s->courses - $s->in]) }}</p>@endif</section>
            <section class="eq-card pf-fig"><h5>{{ __('Classes attended') }}</h5><span class="n">{{ $p($s->attended) }}</span></section>
        </div>
        <div class="pf-cols">
            <div class="eq-card pf-wrap">
            <table class="pf-table" data-sortable>
                <thead><tr>
                    <th scope="col"><button type="button" class="sort">{{ __('Course') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('CA') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Final') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Result') }}</button></th>
                    @if($blank)<th scope="col" class="r"><button type="button" class="sort">{{ __('Needs on the final') }}</button></th>@endif
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Course average') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Attended') }}</button></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                <tr>
                    <th scope="row" data-v="{{ $r->course_code }}"><a href="{{ route('admin.performance.course', ['course' => $r->course] + $of->link()) }}">{{ $r->course_code }}</a><small>{{ $r->course_title }}</small></th>
                    @include('admin.performance._marks')
                    <td class="r" data-v="{{ $averages[$r->course]->avg ?? -1 }}">{{ $p($averages[$r->course]->avg ?? null) }}</td>
                    <td class="r" data-v="{{ $r->attended ?? -1 }}">{{ $p($r->attended) }}</td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            <div class="pf-stack">
                @if($semesters->count() > 1)
                <section class="eq-card st-card" aria-label="{{ __('Each semester') }}">
                    <h6>{{ __('Each semester') }}</h6>
                    <div class="pf-wrap"><table class="st-table">
                        <thead><tr><th scope="col">{{ __('Semester') }}</th><th scope="col">{{ __('Average') }}</th>@if($result)<th scope="col">{{ __('GPA') }}</th>@endif<th scope="col">{{ __('Passed') }}</th><th scope="col">{{ __('Place') }}</th></tr></thead>
                        <tbody>
                        @foreach($semesters as $t)<tr><th scope="row">{{ $t['label'] }}</th><td>{{ $p($t['s']->avg) }}</td>@if($result)<td>{{ $t['s']->gpa === null ? '–' : number_format($t['s']->gpa, 2) }}</td>@endif<td>{{ $t['s']->passed }}/{{ $t['s']->in }}</td><td>{{ $t['s']->rank ? $t['s']->rank . '/' . $t['s']->of : '–' }}</td></tr>@endforeach
                        </tbody>
                    </table></div>
                </section>
                @endif
                @if($may)
                <section class="eq-card pf-find" aria-label="{{ __('What was done') }}">
                    <header><h6>{{ __('What was done') }}</h6></header>
                    <ul>
                    @forelse($before as $f)
                    <li><b>{{ $f->actionLabel() }}</b> <span class="eq-pill {{ $f->status === 'open' ? ($f->isLate() ? 'bad' : 'acc') : 'good' }}">{{ $f->status === 'open' ? ($f->isLate() ? __('Late') : __('Open')) : ($f->status === 'done' ? __('Done') : __('Dropped')) }}</span>
                        <small>{{ implode('. ', array_filter([$f->created_at->format('d M Y') . ', ' . $f->assignee?->name, $f->reason, $f->note])) }}</small>
                        @if($f->outcome)<small>{{ __('Outcome') }}: {{ $f->outcome }}</small>@endif</li>
                    @empty
                    <li>{{ __('Nothing yet.') }}</li>
                    @endforelse
                    </ul>
                </section>
                @endif
            </div>
        </div>
    </div>
    @if($may)@include('admin.performance._act')@endif
</div>
@include('admin.performance._script')
@endsection
