@php
    use App\Services\Academic\Performance;
    $result = $of->stage === 'result';
    $why = $list === 'help';
@endphp
<nav class="pf-chips" aria-label="{{ __('Which students') }}">
    @foreach($lists as $k => [$label, $own])
    @if($own->isNotEmpty() || $k === $list)<a href="{{ $here(['list' => $k] + ($sex ? ['sex' => $sex] : [])) }}" @if($list === $k) aria-current="page" @endif>{{ $label }}<b>{{ $own->count() }}</b></a>@endif
    @endforeach
</nav>
<nav class="pf-chips" aria-label="{{ __('Sex') }}">
    @foreach(['' => __('Male and female'), 'm' => __('gender_male'), 'f' => __('gender_female')] as $k => $label)
    <a href="{{ $here(['list' => $list] + ($k ? ['sex' => $k] : [])) }}" @if((string) $sex === $k) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
<p class="eq-hint" style="margin:0 0 10px">
    @if($of->isResit()){{ __('Students are not ranked in a resit.') }}
    @elseif($list === 'best'){{ __('Ranked: students with marks in at least :n courses and in three quarters of their courses.', ['n' => Performance::RANK_COURSES]) }} {{ $result ? __('By GPA, then by average.') : __('By average.') }}
    @elseif($list === 'help'){{ __('Most urgent first, with the reasons.') }}
    @elseif(in_array($list, ['up', 'down'], true)){{ __('Average compared with the semester before, by 5 points or more.') }}
    @endif
</p>
@if($shown->isEmpty())
<div class="eq-card eq-empty">{{ __('Nobody is on this list.') }}</div>
@else
<form data-pick="student">
<div class="eq-card pf-wrap">
<table class="pf-table" data-sortable>
    <thead><tr>
        @if($may)<th scope="col"><input type="checkbox" data-all aria-label="{{ __('Tick everybody') }}"></th>@endif
        @if(!$why)<th scope="col" class="r"><button type="button" class="sort">{{ __('Place') }}</button></th>@endif
        <th scope="col"><button type="button" class="sort">{{ __('Student') }}</button></th>
        @if($why)<th scope="col">{{ __('Why') }}</th>@endif
        <th scope="col"><button type="button" class="sort">{{ __('Sex') }}</button></th>
        <th scope="col"><button type="button" class="sort">{{ __('Class') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Average') }}</button></th>
        @if($result)<th scope="col" class="r"><button type="button" class="sort">{{ __('GPA') }}</button></th>@endif
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Change') }}</button></th>
        <th scope="col"><button type="button" class="sort">{{ __('Courses failed') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Attended') }}</button></th>
    </tr></thead>
    <tbody>
    @foreach($shown as $s)
    <tr>
        @if($may)<td><input type="checkbox" name="ids[]" value="{{ $s->key }}" data-name="{{ $s->name }}" aria-label="{{ $s->name }}"></td>@endif
        @if(!$why)<td class="r" data-v="{{ $s->rank ?? 99999 }}">{{ $s->rank ?? '–' }}@if($s->class_rank)<small>{{ __(':n in class', ['n' => $s->class_rank]) }}</small>@endif</td>@endif
        <th scope="row" data-v="{{ $s->name }}"><a href="{{ route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $of->link()) }}">{{ $s->name }}</a><small>{{ $s->code }}@if(!$s->active), {{ __('no longer active') }}@endif</small>
            @if($own = $open['student:' . $s->key] ?? null)<span class="eq-pill acc">{{ $own->map->actionLabel()->implode(', ') }}</span>@endif</th>
        @if($why)<td style="min-width:190px"><span class="eq-pill {{ $s->risk === 'high' ? 'bad' : 'warn' }}">{{ $s->risk === 'high' ? __('Needs help now') : __('Keep an eye') }}</span><small>{{ ucfirst(implode(', ', $s->reasons)) }}</small></td>@endif
        <td>{{ Performance::sexName($s->sex) }}</td>
        <td>{{ $s->programme_name }}<small>{{ __('Year :n', ['n' => $s->level]) }}</small></td>
        <td class="r" data-v="{{ $s->avg ?? -1 }}">{{ $p($s->avg) }}</td>
        @if($result)<td class="r" data-v="{{ $s->gpa ?? -1 }}">{{ $s->gpa === null ? '–' : number_format($s->gpa, 2) }}</td>@endif
        <td class="r {{ $s->change > 0 ? 'pf-up' : ($s->change < 0 ? 'pf-down' : '') }}" data-v="{{ $s->change ?? -999 }}">{{ $s->change === null ? '–' : ($s->change > 0 ? '+' : '') . $s->change }}</td>
        <td data-v="{{ $s->failed }}">{{ $s->failed ? __(':n of :all', ['n' => $s->failed, 'all' => $s->in]) : ($s->in ? __('None') : '–') }}@if($s->failed_codes)<small>{{ implode(', ', $s->failed_codes) }}</small>@endif</td>
        <td class="r" data-v="{{ $s->attended ?? -1 }}">{{ $p($s->attended) }}</td>
    </tr>
    @endforeach
    </tbody>
</table>
</div>
@if($may)<div class="pf-bar"><span data-count>{{ __('Tick the students, then choose what to do.') }}</span><button type="button" class="eq-btn eq-btn-primary eq-btn-sm" data-act disabled>{{ __('Take action') }}</button></div>@endif
</form>
@endif
