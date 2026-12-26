@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.performance._style')
@php
    use App\Services\Academic\CourseStates;
    use App\Services\Academic\Performance;
    $p = fn ($v) => $v === null ? '–' : $v . '%';
    $n = fn ($v) => $v === null ? '–' : rtrim(rtrim(number_format($v, 2), '0'), '.');
    $tones = ['none' => 'muted', 'part' => 'warn', 'published' => 'good'];
    $follow = $open['course:' . $c->key] ?? collect();
    $blank = $rows->contains(fn ($r) => $r->need !== null);
    $states = $of->mine ? [] : $of->states();
    $canSheet = Auth::guard('web')->user()->can('exam-marking') && $of->period !== 'y' && !$rows->first()->old;
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <a class="eq-back" href="{{ route('admin.performance.index', ['tab' => 'courses'] + $of->link()) }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('All courses') }}</a>
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $c->code }} {{ $c->title }}</h4>
                <p class="eq-sub">{{ $of->scopeLine() }}. {{ collect($c->teachers)->pluck('name')->implode(', ') ?: __('No lecturer on the timetable') }}. <span class="eq-pill {{ $tones[$c->status] ?? 'acc' }}">{{ __(Performance::STATUS[$c->status]) }}</span></p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.print', ['course' => $c->key] + $of->link()) }}" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> {{ __('Print') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.performance.excel', ['course' => $c->key] + $of->link()) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> {{ __('Excel') }}</a>
                @if($canSheet)<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ \App\Services\Academic\MarksReturn::sheet($of, $rows->first(), $of->stage === 'ca' ? 'ca' : 'final') }}"><i class="fas fa-pen" aria-hidden="true"></i> {{ __('Marks sheet') }}</a>@endif
                @if($returns->isNotEmpty())<button type="button" class="eq-btn eq-btn-bad eq-btn-sm" id="pfBackOpen"><i class="fas fa-undo" aria-hidden="true"></i> {{ __('Send marks back') }}</button>@endif
                @if($may)<button type="button" class="eq-btn eq-btn-primary eq-btn-sm" data-act-one="course" data-id="{{ $c->key }}" data-name="{{ $c->code }} {{ $c->title }}">{{ __('Take action') }}</button>@endif
            </div>
        </div>
        @include('admin.performance._filters', ['action' => route('admin.performance.course', ['course' => $c->key])])
        @if($errors->any())<div class="eq-warn" role="alert" style="margin-bottom:16px">{{ $errors->first() }}</div>@endif
        @foreach($of->mine ? [] : $follow as $f)
        <div class="eq-info" style="margin-bottom:12px"><b>{{ $f->actionLabel() }}</b>: {{ $f->assignee?->name }}{{ $f->due_on ? ', ' . __('by :day', ['day' => $f->due_on->format('d M Y')]) : '' }}. {{ $f->action === 'returned' ? $f->reason : $f->note }}</div>
        @endforeach

        <div class="pf-figs">
            <section class="eq-card pf-fig"><h5>{{ __('Average mark') }}</h5><span class="n">{{ $p($c->avg) }}</span>
                @if($c->n)<p>{{ __('From :low to :high', ['low' => $p($c->low), 'high' => $p($c->high)]) }}</p>@endif
                @if($c->against !== null)<p>{{ $c->against == 0 ? __('The same as in their other courses') : ($c->against > 0 ? __(':n points above their other courses', ['n' => $c->against]) : __(':n points below their other courses', ['n' => abs($c->against)])) }}</p>@endif</section>
            <section class="eq-card pf-fig"><h5>{{ __('Passed') }}</h5><span class="n">{{ $p($c->rate) }}</span><p>{{ __(':n of :all marks', ['n' => $c->passed, 'all' => $c->n]) }}</p></section>
            <section class="eq-card pf-fig"><h5>{{ __('Male and female') }}</h5><span class="n" style="font-size:26px;margin:8px 0">{{ $p($c->m['avg']) }} / {{ $p($c->f['avg']) }}</span><p>{{ __('gender_male') }} {{ $c->m['n'] }}, {{ __('gender_female') }} {{ $c->f['n'] }}</p></section>
            @if($c->ca_avg !== null)<section class="eq-card pf-fig"><h5>{{ __('CA and final paper') }}</h5><span class="n" style="font-size:26px;margin:8px 0">{{ $p($c->ca_avg) }} / {{ $p($c->final_avg) }}</span><p>{{ __('Average of the students who have both') }}</p></section>@endif
            <section class="eq-card pf-fig"><h5>{{ __('Marks in') }}</h5><span class="n">{{ $c->n }}/{{ max($c->expected, $c->n) }}</span>@if($c->absent)<p>{{ __(':n absent from the final exam', ['n' => $c->absent]) }}</p>@endif</section>
        </div>

        <div class="pf-cols">
            <div class="eq-card pf-wrap">
            <table class="pf-table" data-sortable>
                <thead><tr>
                    <th scope="col"><button type="button" class="sort">{{ __('Student') }}</button></th>
                    <th scope="col"><button type="button" class="sort">{{ __('Sex') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('CA') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Final') }}</button></th>
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Result') }}</button></th>
                    @if($blank)<th scope="col" class="r" title="{{ __('What the student needs on the final paper to pass the course') }}"><button type="button" class="sort">{{ __('Needs on the final') }}</button></th>@endif
                    <th scope="col" class="r"><button type="button" class="sort">{{ __('Attended') }}</button></th>
                </tr></thead>
                <tbody>
                @foreach($rows as $r)
                <tr>
                    <th scope="row" data-v="{{ $r->name }}">@if($of->mine){{ $r->name }}@else<a href="{{ route('admin.performance.student', ['student' => $r->student, 'programme' => $r->programme] + $of->link()) }}">{{ $r->name }}</a>@endif<small>{{ $r->code }}, {{ $r->programme_name }}, {{ __('Year :n', ['n' => $r->level]) }}</small>@php $x = $r->passed === false ? $states[$r->student . ':' . $r->programme][$r->subject] ?? null : null; @endphp @if($x && $x->state !== 'now')<span class="eq-pill {{ CourseStates::STATES[$x->state][3] }}" title="{{ $x->said }}">{{ __(CourseStates::STATES[$x->state][0]) }}</span>@endif</th>
                    <td>{{ Performance::sexName($r->sex) }}</td>
                    @include('admin.performance._marks')
                    <td class="r" data-v="{{ $r->attended ?? -1 }}">{{ $p($r->attended) }}</td>
                </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            <div class="pf-stack">
                @if($lines->isNotEmpty())
                <section class="eq-card pf-find" aria-label="{{ __('What needs attention') }}">
                    <header><h6>{{ __('What needs attention') }}</h6></header>
                    <ul>@foreach($lines as $l)<li><b>{{ $l['kind'] }}</b>: {{ $l['text'] }}<small>{{ $l['about'] }}</small></li>@endforeach</ul>
                </section>
                @endif
                @if($c->n)@include('admin.performance._spread', ['spread' => $of->spread($rows->where('has', true)), 'heading' => $of->stage === 'result' ? __('Grades') : __('How the marks are spread')])@endif
                @if(count($c->programmes) > 1 && $c->n)
                @include('admin.performance._groups', ['heading' => __('By programme'), 'first' => __('Programme'), 'groups' => $rows->where('has', true)->groupBy('programme_name')->map(fn ($own, $k) => ['label' => $k] + Performance::bySex($own))])
                @endif
            </div>
        </div>
    </div>

    @if($returns->isNotEmpty())
    @php $part = $returns->has(old('part')) ? old('part') : ($returns->has($of->stage) ? $of->stage : $returns->keys()->last()); @endphp
    <dialog class="pf-dialog" id="pfBack" aria-labelledby="pfBackTitle">
        <form method="post" action="{{ route('admin.performance.send-back', ['course' => $c->key]) }}" class="eq-form">
            @csrf
            @foreach($of->link() as $k => $v)<input type="hidden" name="of[{{ $k }}]" value="{{ $v }}">@endforeach
            <div><h5 id="pfBackTitle">{{ __('Send marks back') }}</h5><p class="eq-hint" style="margin:0">{{ __('The marks stay as they are, but can be typed again. They then have to be submitted, checked and approved again.') }}</p></div>
            <div>
                <label class="t" for="pbPart">{{ __('Which marks') }}</label>
                <select class="eq-select" id="pbPart" name="part">@foreach($returns as $k => $o)<option value="{{ $k }}" @selected($part === $k)>{{ $o['label'] }} ({{ trans_choice('{1} 1 mark|[2,*] :count marks', $o['rows']->count(), ['count' => $o['rows']->count()]) }})</option>@endforeach</select>
            </div>
            @foreach($returns as $k => $o)
            <fieldset data-part="{{ $k }}" style="display:grid;gap:14px;margin:0;padding:0;border:0;min-width:0">
                <div>
                    <span class="eq-lbl" style="margin-top:0">{{ __('Sent to') }}</span>
                    @forelse($o['people'] as $i => $u)
                    <label style="display:flex;gap:9px;align-items:center;margin:0 0 6px"><input type="checkbox" name="to[]" value="{{ $u->id }}" style="width:18px;height:18px" @checked(old('to') ? in_array($u->id, (array) old('to')) : $i === 0)> {{ $u->name }}</label>
                    @empty
                    <p class="eq-warn" style="margin:0">{{ __('Nobody is named for this course. Put a lecturer on the timetable first.') }}</p>
                    @endforelse
                </div>
                <div>
                    <label style="display:flex;gap:9px;align-items:center;margin:0 0 6px"><input type="radio" name="which" value="all" @checked(old('which', 'all') === 'all')> {{ __('The whole class') }}</label>
                    <label style="display:flex;gap:9px;align-items:center;margin:0"><input type="radio" name="which" value="some" @checked(old('which') === 'some')> {{ __('Only some students') }}</label>
                    <div data-some @if(old('which') !== 'some') hidden @endif style="max-height:200px;margin-top:8px;padding:8px 10px;border:1px solid var(--eq-line);border-radius:8px;overflow-y:auto">
                        @foreach($o['rows']->sortBy('name') as $r)<label style="display:flex;gap:9px;align-items:center;margin:0 0 5px"><input type="checkbox" name="enrols[]" value="{{ $r->enrol }}" @checked(in_array($r->enrol, (array) old('enrols', [])))> {{ $r->name }}: {{ $n($r->{$k . '_mark'}) }}/{{ $n($r->{$k . '_out_of'}) }}</label>@endforeach
                    </div>
                </div>
                @if($o['closed'])
                <div><label class="t" for="pbUntil{{ $k }}">{{ __('The marks deadline has passed. New date and time for these marks') }}</label>
                    <input class="eq-input" type="datetime-local" id="pbUntil{{ $k }}" name="until" required value="{{ old('until', now()->addDays(3)->setTime(17, 0)->format('Y-m-d\TH:i')) }}"></div>
                @endif
            </fieldset>
            @endforeach
            <div>
                <label class="t" for="pbReason">{{ __('What has to be put right') }}</label>
                <textarea class="eq-textarea" id="pbReason" name="reason" rows="3" maxlength="1000" required>{{ old('reason') }}</textarea>
                <span class="help">{{ __('They get this in the school mailbox, with a link to the marks sheet.') }}</span>
            </div>
            <div class="eq-inline" style="gap:10px"><button class="eq-btn eq-btn-primary">{{ __('Send back') }}</button><button type="button" class="eq-btn eq-btn-ghost" data-close>{{ __('Cancel') }}</button></div>
        </form>
    </dialog>
    <script>
    (function () {
        var d = document.getElementById('pfBack'), part = document.getElementById('pbPart');
        function show() {
            d.querySelectorAll('[data-part]').forEach(function (f) { f.disabled = f.dataset.part !== part.value; f.style.display = f.disabled ? 'none' : 'grid'; });
        }
        document.getElementById('pfBackOpen').addEventListener('click', function () { d.showModal(); });
        d.querySelector('[data-close]').addEventListener('click', function () { d.close(); });
        part.addEventListener('change', show);
        show();
        d.querySelectorAll('[name=which]').forEach(function (r) {
            r.addEventListener('change', function () { r.closest('fieldset').querySelector('[data-some]').hidden = r.value !== 'some'; });
        });
        if ({{ old('part') ? 'true' : 'false' }}) { d.showModal(); }
    })();
    </script>
    @endif
    @if($may)@include('admin.performance._act')@endif
</div>
@include('admin.performance._script')
@endsection
