{{-- What is being looked at. $of, $action (route), $keep (more fields to carry). --}}
@php
    use App\Services\Academic\Performance;
    $picked = $of->faculty ? 'f' . $of->faculty : ($of->programme ? 'p' . $of->programme : '');
    $choices = $of->mine ? collect() : $of->choices();
@endphp
<form class="eq-card st-form" method="get" action="{{ $action }}">
    @foreach(($keep ?? []) + ['stage' => $of->stage] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <div>
        <label for="pfYear">{{ __('School year') }}</label>
        <select class="eq-select" id="pfYear" name="year">
            @foreach($of->available()->unique('session_id')->sortByDesc(fn ($a) => $a->session->start_date) as $a)
            <option value="{{ $a->session_id }}" @selected($of->session?->id === $a->session_id)>{{ $a->session->title }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="pfPeriod">{{ __('Semester') }}</label>
        <select class="eq-select" id="pfPeriod" name="period">
            @foreach(Performance::PERIODS as $k => $label)
            @if($of->hasPeriod($k))<option value="{{ $k }}" @selected($of->period === (string) $k)>{{ __($label) }}</option>@endif
            @endforeach
        </select>
    </div>
    @if(!$of->mine)
    <div>
        <label for="pfIn">{{ __('Faculty or programme') }}</label>
        <select class="eq-select" id="pfIn" name="in">
            <option value="">{{ __('All') }}</option>
            @foreach($choices as $faculty => $programmes)
            @php $name = $programmes->first()->faculty->title ?? __('No faculty'); @endphp
            <optgroup label="{{ $name }}">
                @if($faculty)<option value="f{{ $faculty }}" @selected($picked === 'f' . $faculty)>{{ __('All of :faculty', ['faculty' => $name]) }}</option>@endif
                @foreach($programmes as $p)<option value="p{{ $p->id }}" @selected($picked === 'p' . $p->id)>{{ $p->title }}</option>@endforeach
            </optgroup>
            @endforeach
        </select>
    </div>
    <div>
        <label for="pfLevel">{{ __('Year of study') }}</label>
        <select class="eq-select" id="pfLevel" name="level">
            <option value="">{{ __('All') }}</option>
            @foreach($of->everyRow()->pluck('level')->merge([$of->level])->filter()->unique()->sort() as $n)<option value="{{ $n }}" @selected($of->level === (int) $n)>{{ __('Year :n', ['n' => $n]) }}</option>@endforeach
        </select>
    </div>
    @endif
    <div class="eq-inline"><button class="eq-btn eq-btn-primary">{{ __('Show') }}</button></div>
</form>
<nav class="pf-stages" aria-label="{{ __('Which marks') }}">
    @foreach(Performance::STAGES as $k => $label)
    <a href="{{ $action . '?' . http_build_query(($keep ?? []) + $of->link(['stage' => $k])) }}" @if($of->stage === $k) aria-current="page" @endif>{{ __($label) }}</a>
    @endforeach
</nav>
@if($of->held())
<div class="eq-info" style="margin-bottom:16px">{{ __(':n marks are in but not published yet. They are shown to whoever checks the results.', ['n' => $of->held()]) }}</div>
@elseif(!$of->everyRow()->where('has', true)->isEmpty() && $of->everyRow()->where('has', true)->min('step') < 4)
<div class="eq-info" style="margin-bottom:16px">{{ __('Some of these results are not published yet. Students cannot see them, so please do not share them.') }}</div>
@endif
