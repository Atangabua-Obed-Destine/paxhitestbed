@php
    use App\Services\Academic\Performance;
    $t = $of->totals();
    $before = $of->before();
    $was = $before ? Performance::measure($before->marked()) : null;
    $gone = fn ($now, $then) => $now === null || $then === null ? null : round($now - $then, 1);
    $steps = $of->pipeline();
    $found = $findings->all();
    $ranked = $of->students()->whereNotNull('rank')->sortBy('rank');
    $said = fn ($d) => $d == 0 ? __('the same as the semester before') : ($d > 0 ? __(':n points more than the semester before', ['n' => abs($d)]) : __(':n points less than the semester before', ['n' => abs($d)]));
@endphp
@if($t['n'] === 0)
<div class="eq-card eq-empty" style="margin-bottom:18px">{{ __('No marks to show yet. Below is where each course stands.') }}</div>
@else
<div class="pf-figs">
    @foreach([['avg', __('Average mark')], ['rate', __('Marks that are passes')]] as [$k, $label])
    <section class="eq-card pf-fig">
        <h5>{{ $label }}</h5>
        <span class="n">{{ $p($t[$k]) }}</span>
        <p>{{ __('gender_male') }} <b>{{ $p($t['m'][$k]) }}</b>, {{ __('gender_female') }} <b>{{ $p($t['f'][$k]) }}</b></p>
        @if($was && $was['n'] && !$of->faculty && !$of->programme && !$of->level && ($d = $gone($t[$k], $was[$k])) !== null)<p class="{{ $d > 0 ? 'up' : ($d < 0 ? 'down' : '') }}">{{ $said($d) }}</p>@endif
    </section>
    @endforeach
    <section class="eq-card pf-fig">
        <h5>{{ __('Students with marks') }}</h5>
        <span class="n">{{ $t['students'] }}</span>
        @if(!$of->mine)
        @php $clear = $of->students()->filter(fn ($s) => $s->in && !$s->failed)->count(); $risk = $findings->atRisk(); @endphp
        <p>{{ trans_choice('{0} None passed everything|{1} 1 passed everything|[2,*] :count passed everything', $clear, ['count' => $clear]) }}</p>
        <p><a href="{{ $here(['tab' => 'students', 'list' => 'help']) }}">{{ trans_choice('{0} Nobody needs help|{1} 1 needs help|[2,*] :count need help', $risk->count(), ['count' => $risk->count()]) }}</a></p>
        @else
        <p>{{ __(':n marks', ['n' => $t['n']]) }}</p>
        @endif
    </section>
    <section class="eq-card pf-fig">
        <h5>{{ __('Marks in') }}</h5>
        <span class="n">{{ $t['expected'] ? min(100, (int) floor($t['n'] / $t['expected'] * 100)) : 100 }}%</span>
        <p>{{ __(':in of :all marks, in :courses courses', ['in' => $t['n'], 'all' => $t['expected'], 'courses' => $t['courses']]) }}</p>
    </section>
</div>
@endif

@if($steps['published'] !== array_sum($steps))
<h6 class="eq-lbl" style="font-size:14px;margin-top:0">{{ __('Where the courses stand') }}</h6>
<ol class="pf-steps">
    @foreach(Performance::STATUS as $k => $label)
    <li class="{{ $steps[$k] ? '' : 'zero' }}"><a href="{{ $here(['tab' => 'courses', 'at' => $k]) }}" style="color:inherit;text-decoration:none"><b>{{ $steps[$k] }}</b>{{ __($label) }}</a></li>
    @endforeach
</ol>
@endif

@if($t['n'])
<div class="pf-cols">
    <div class="pf-stack">
        <div class="eq-section" style="margin-top:0"><h5 style="margin:0">{{ __('What needs attention') }}</h5></div>
        @forelse($found as $f)
        <section class="eq-card pf-find" aria-label="{{ $f['title'] }}">
            <header>
                <h6>{{ $f['title'] }} <span class="eq-pill {{ $f['tone'] }}">{{ $f['lines']->count() }}</span></h6>
                <p>{{ $f['about'] }}</p>
            </header>
            @php
                $line = function ($l) use ($of) {
                    $who = collect($l['who'])->pluck('name')->implode(', ');
                    return ($l['course'] ? '<a href="' . e(route('admin.performance.course', ['course' => $l['course']] + $of->link())) . '"><b>' . e($l['code']) . '</b></a> ' . e($l['title']) . ': ' : '')
                        . e($l['text']) . ($who !== '' && !$of->mine ? '<small>' . e($who) . '</small>' : '');
                };
            @endphp
            <ul>@foreach($f['lines']->take(4) as $l)<li>{!! $line($l) !!}</li>@endforeach</ul>
            @if($f['lines']->count() > 4)
            <details><summary>{{ __('Show the other :n', ['n' => $f['lines']->count() - 4]) }}</summary><ul>@foreach($f['lines']->slice(4) as $l)<li>{!! $line($l) !!}</li>@endforeach</ul></details>
            @endif
            @if($f['list'])<footer><a href="{{ $here(['tab' => 'students', 'list' => $f['list']]) }}">{{ $may ? __('Open the list and act on it') : __('Open the list') }}</a></footer>@endif
        </section>
        @empty
        <div class="eq-card eq-empty">{{ __('Nothing stands out.') }}</div>
        @endforelse
    </div>
    <div class="pf-stack">
        @if($ranked->isNotEmpty())
        <section class="eq-card st-card" aria-label="{{ __('Best students') }}">
            <h6>{{ __('Best students') }}</h6>
            <table class="st-table">
                <thead><tr><th scope="col">{{ __('Name') }}</th><th scope="col">{{ __('Sex') }}</th><th scope="col">{{ __('Average') }}</th>@if($of->stage === 'result')<th scope="col">{{ __('GPA') }}</th>@endif</tr></thead>
                <tbody>
                @foreach($ranked->take(5) as $s)
                <tr><th scope="row">{{ $s->rank }}. <a href="{{ route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $of->link()) }}">{{ $s->name }}</a><small style="display:block;color:var(--eq-muted)">{{ $s->programme_name }}, {{ __('Year :n', ['n' => $s->level]) }}</small></th>
                    <td>{{ Performance::sexName($s->sex) }}</td><td>{{ $p($s->avg) }}</td>@if($of->stage === 'result')<td>{{ number_format($s->gpa, 2) }}</td>@endif</tr>
                @endforeach
                </tbody>
            </table>
            <p style="padding-top:10px"><a href="{{ $here(['tab' => 'students', 'list' => 'best']) }}">{{ __('All :n in order', ['n' => $ranked->count()]) }}</a></p>
        </section>
        @endif
        @include('admin.performance._spread', ['spread' => $of->spread(), 'heading' => $of->stage === 'result' ? __('Grades') : __('How the marks are spread')])
        @php $time = $of->mine ? collect() : $of->overTime(); @endphp
        @if($time->count() > 1)
        @include('admin.performance._groups', ['heading' => __('Each semester'), 'first' => __('Semester'), 'groups' => $time])
        @endif
    </div>
</div>
@endif
