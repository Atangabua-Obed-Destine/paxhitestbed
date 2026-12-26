@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.performance._style')
@php
    use App\Models\AcademicStanding;
    use App\Services\Academic\CourseStates;
    use App\Services\Academic\Performance;
    $p = fn ($v) => $v === null ? '–' : $v . '%';
    $n = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
    $result = $of->stage === 'result';
    $blank = $rows->contains(fn ($r) => $r->need !== null);
    $user = Auth::guard('web')->user();
    $here = fn (array $change = []) => route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $of->link($change));
    $paper = ['student' => $s->id, 'programme' => $s->programme] + $of->link();
    $now = $whole['courses'];
    $last = $rows->last();
    $class = ['session' => $of->session->id, 'semester' => $last->semester, 'faculty' => $s->faculty];
    $places = array_filter([
        $user->can('student-view') ? [__('Student file'), route('admin.student.show', ['student' => $s->id, 'enrollment_id' => $s->enrol])] : null,
        $user->can('marksheet-view') ? [__('Transcript'), route('admin.marksheet.show', ['marksheet' => $s->id, 'enrollment_id' => $s->enrol])] : null,
        $user->can('results-summary-view') ? [__('Results of the class'), route('admin.results-summary.student-results-summary', $class + ['program' => $s->programme])] : null,
        $user->can('senate-deliberation-view') ? [__('Senate results preview'), route('admin.senate-deliberation.results-preview', $class)] : null,
        $user->can('student-enroll-resit') && $whole['owed'] ? [__('Put into a resit'), route('admin.resit-enrolment.index', ['search' => $s->code])] : null,
        $user->can('resit-request-view') && $whole['waiting'] ? [__('Resit requests'), route('admin.resit-requests.index')] : null,
    ]);
    $groups = ['' => [__('All'), $now], 'owed' => [__('Carried over'), $now->where('state', 'owed')], 'wait' => [__('Waiting for a resit'), $now->whereIn('state', CourseStates::WAITING)],
        'cleared' => [__('Passed later'), $now->whereIn('state', CourseStates::CLEARED)], 'passed' => [__('Passed'), $now->whereIn('state', ['passed', 'credited'])], 'now' => [__('No result yet'), $now->where('state', 'now')]];
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <a class="eq-back" href="{{ route('admin.performance.index', ['tab' => 'students'] + $of->link()) }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('All students') }}</a>
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $s->name }}</h4>
                <p class="eq-sub">{{ $s->code }}, {{ $s->programme_name }}, {{ __('Year :n', ['n' => $s->level]) }}. {{ $of->scopePeriod() }}, {{ __(Performance::STAGES[$of->stage]) }}@if(!$s->active). <b>{{ __('No longer active') }}</b>@endif</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.print', $paper) }}" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> {{ __('Print') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.excel', $paper) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> {{ __('Excel') }}</a>
                @if($may)<button type="button" class="eq-btn eq-btn-primary eq-btn-sm" data-act-one="student" data-id="{{ $s->key }}" data-name="{{ $s->name }}">{{ __('Take action') }}</button>@endif
            </div>
        </div>
        @if($places)
        <nav class="pf-places" aria-label="{{ __('This student elsewhere') }}">
            @foreach($places as [$label, $url])<a href="{{ $url }}">{{ $label }}</a>@endforeach
        </nav>
        @endif
        <nav class="pf-stages" aria-label="{{ __('Which marks') }}">
            @foreach(Performance::STAGES as $k => $label)<a href="{{ $here(['stage' => $k]) }}" @if($of->stage === $k) aria-current="page" @endif>{{ __($label) }}</a>@endforeach
        </nav>
        @if($risk)
        <div class="{{ $risk->risk === 'high' ? 'eq-warn' : 'eq-info' }}" style="margin-bottom:16px"><b>{{ $risk->risk === 'high' ? __('Needs help now') : __('Keep an eye') }}</b>: {{ implode(', ', $risk->reasons) }}.</div>
        @endif
        <div class="pf-figs">
            <section class="eq-card pf-fig"><h5>{{ __('Average') }}</h5><span class="n">{{ $p($s->avg) }}</span>
                @if($s->change !== null)<p class="{{ $s->change > 0 ? 'up' : ($s->change < 0 ? 'down' : '') }}">{{ $s->change >= 0 ? __(':n points more than the semester before', ['n' => $s->change]) : __(':n points less than the semester before', ['n' => abs($s->change)]) }}</p>@endif</section>
            @if($result)<section class="eq-card pf-fig"><h5>{{ __('GPA of the period') }}</h5><span class="n">{{ $s->gpa === null ? '–' : number_format($s->gpa, 2) }}</span>@if($whole['cgpa'] !== null)<p>{{ __(':gpa for the whole programme', ['gpa' => number_format($whole['cgpa'], 2)]) }}</p>@endif</section>@endif
            <section class="eq-card pf-fig"><h5>{{ __('Place') }}</h5><span class="n">{{ $s->rank ?? '–' }}</span><p>@if($s->rank){{ __('of :n here, :c of :m in the class', ['n' => $s->of, 'c' => $s->class_rank, 'm' => $s->class_of]) }}@elseif($of->isResit()){{ __('Students are not ranked in a resit.') }}@else{{ __('Not enough marks for a place') }}@endif</p></section>
            <section class="eq-card pf-fig"><h5>{{ __('Courses passed') }}</h5><span class="n">{{ $s->passed }}/{{ $s->in }}</span>@if($s->courses > $s->in)<p>{{ __(':n marks not in or not shown yet', ['n' => $s->courses - $s->in]) }}</p>@endif</section>
            <section class="eq-card pf-fig"><h5>{{ __('Carried over today') }}</h5><span class="n">{{ $whole['owed'] }}</span><p>{{ implode(', ', array_filter([$whole['owed'] ? __(':n credits', ['n' => $n($whole['credits_owed'])]) : __('Nothing to take again'), $whole['waiting'] ? trans_choice('{1} 1 waiting for a resit|[2,*] :count waiting for a resit', $whole['waiting'], ['count' => $whole['waiting']]) : null])) }}</p></section>
            <section class="eq-card pf-fig"><h5>{{ __('Classes attended') }}</h5><span class="n">{{ $p($s->attended) }}</span></section>
        </div>
        <div class="pf-cols">
            <div class="pf-stack">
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
                    <th scope="col" class="pf-wide"><button type="button" class="sort">{{ __('Today') }}</button></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                <tr>
                    <th scope="row" data-v="{{ $r->course_code }}"><a href="{{ route('admin.performance.course', ['course' => $r->course] + $of->link()) }}">{{ $r->course_code }}</a><small>{{ $r->course_title }}</small>@if($c = $now[$r->subject] ?? null)<span class="pf-phone">@include('admin.performance._state')</span>@endif</th>
                    @include('admin.performance._marks')
                    <td class="r" data-v="{{ $averages[$r->course]->avg ?? -1 }}">{{ $p($averages[$r->course]->avg ?? null) }}</td>
                    <td class="r" data-v="{{ $r->attended ?? -1 }}">{{ $p($r->attended) }}</td>
                    <td class="pf-wide" data-v="{{ $now[$r->subject]->state ?? '' }}">@if($c = $now[$r->subject] ?? null)@include('admin.performance._state')@endif</td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>

            <section class="eq-card pf-find" id="courses" aria-label="{{ __('Every course so far') }}">
                <header><h6>{{ __('Every course so far') }}</h6><p>{{ __('Each time it was taken, and where it stands today. Published results only.') }}</p></header>
                <div class="pf-chips" style="margin:0;padding:0 16px 12px" data-show-group>
                    @foreach($groups as $k => [$label, $own])@if($own->isNotEmpty())<button type="button" data-group="{{ $k }}" aria-pressed="{{ $k === '' ? 'true' : 'false' }}">{{ $label }}<b>{{ $own->count() }}</b></button>@endif @endforeach
                </div>
                <div class="pf-wrap">
                <table class="pf-table" data-sortable>
                    <thead><tr>
                        <th scope="col"><button type="button" class="sort">{{ __('Course') }}</button></th>
                        <th scope="col" class="r pf-wide"><button type="button" class="sort">{{ __('Credits') }}</button></th>
                        <th scope="col">{{ __('Each time it was taken') }}</th>
                        <th scope="col" class="pf-wide"><button type="button" class="sort">{{ __('Today') }}</button></th>
                    </tr></thead>
                    <tbody>
                    @foreach($now as $c)
                    @php $group = match (true) { $c->state === 'owed' => 'owed', in_array($c->state, CourseStates::WAITING, true) => 'wait', in_array($c->state, CourseStates::CLEARED, true) => 'cleared', $c->state === 'now' => 'now', default => 'passed' }; @endphp
                    <tr data-in="{{ $group }}">
                        <th scope="row" data-v="{{ $c->code }}">{{ $c->code }}<small>{{ $c->title }}</small><span class="pf-phone">@include('admin.performance._state')</span></th>
                        <td class="r pf-wide" data-v="{{ $c->credit }}">{{ $n($c->credit) }}</td>
                        <td>@forelse($c->attempts as $a)<div class="pf-try"><span class="{{ $a->passed === false ? 'pf-down' : '' }}">{{ $a->out ? round($a->mark) . '%' : '–' }}</span> {{ $a->label }}@if(!$a->out), {{ __('no result yet') }}@endif</div>@empty{{ $c->best !== null ? round($c->best) . '%, ' : '' }}{{ __('previous school') }}@endforelse</td>
                        <td class="pf-wide" data-v="{{ $loop->index }}">@include('admin.performance._state')</td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
            </section>
            </div>
            <div class="pf-stack">
                @if($semesters->isNotEmpty())
                @php $senate = $semesters->contains(fn ($t) => $t['standing']); @endphp
                <section class="eq-card st-card" aria-label="{{ __('Each semester') }}">
                    <h6>{{ __('Each semester') }}</h6>
                    <div class="pf-wrap"><table class="st-table">
                        <thead><tr><th scope="col">{{ __('Semester') }}</th><th scope="col">{{ __('Average') }}</th>@if($result)<th scope="col">{{ __('GPA') }}</th>@endif<th scope="col">{{ __('Passed') }}</th><th scope="col">{{ __('Place') }}</th></tr></thead>
                        <tbody>
                        @foreach($semesters as $t)<tr><th scope="row"><a href="{{ route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $t['link']) }}">{{ $t['label'] }}</a>@if($t['standing'])<small style="display:block;font-weight:400">{{ __('Senate') }}: {{ __(AcademicStanding::standingLabels()[$t['standing']->standing] ?? $t['standing']->standing) }}@if($t['decision']). {{ $t['decision']->label() }}@endif</small>@endif</th><td>{{ $p($t['s']->avg) }}</td>@if($result)<td>{{ $t['s']->gpa === null ? '–' : number_format($t['s']->gpa, 2) }}</td>@endif<td>{{ $t['s']->passed }}/{{ $t['s']->in }}</td><td>{{ $t['s']->rank ? $t['s']->rank . '/' . $t['s']->of : '–' }}</td></tr>@endforeach
                        </tbody>
                    </table></div>
                </section>
                @endif
                <section class="eq-card pf-find" aria-label="{{ __('The whole programme') }}">
                    <header><h6>{{ __('The whole programme') }}</h6></header>
                    <ul>
                        <li>{{ __('GPA') }}: <b>{{ $whole['cgpa'] === null ? '–' : number_format($whole['cgpa'], 2) }}</b><small>{{ __('As at the bottom of the transcript') }}</small></li>
                        <li>{{ __('Credits passed') }}: <b>{{ $n($whole['credits_passed']) }}</b>, {{ trans_choice('{1} 1 course|[0,*] :count courses', $whole['passed'], ['count' => $whole['passed']]) }}</li>
                        @if($whole['cleared'])<li>{{ __('Failed first, passed later') }}: <b>{{ $whole['cleared'] }}</b></li>@endif
                        @if($whole['now'])<li>{{ __('No result yet') }}: <b>{{ $whole['now'] }}</b></li>@endif
                    </ul>
                </section>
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
