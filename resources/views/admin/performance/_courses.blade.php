@php
    use App\Services\Academic\Performance;
    $at = is_string(request('at')) && isset(Performance::STATUS[request('at')]) ? request('at') : null;
    $courses = $of->courses()->when($at, fn ($c) => $c->where('status', $at));
    $tones = ['none' => 'muted', 'part' => 'warn', 'in' => 'acc', 'submitted' => 'acc', 'checked' => 'acc', 'approved' => 'acc', 'published' => 'good'];
@endphp
@if($at)<nav class="pf-chips"><a href="{{ $here() }}">{{ __('All courses') }}</a><a aria-current="page" href="{{ $here(['at' => $at]) }}">{{ __(Performance::STATUS[$at]) }}<b>{{ $courses->count() }}</b></a></nav>@endif
@if(!$of->mine)<p class="eq-hint" style="margin:0 0 10px">{{ __('"Other courses" is how many points the same students score more or less here than in their other courses. It is the fair way to compare courses and lecturers: a weak class scores low everywhere.') }}</p>@endif
<div class="eq-card pf-wrap">
<table class="pf-table" data-sortable>
    <thead><tr>
        <th scope="col"><button type="button" class="sort">{{ __('Course') }}</button></th>
        <th scope="col"><button type="button" class="sort">{{ __('Lecturer') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Marks in') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Average') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Passed') }}</button></th>
        @if(!$of->mine)<th scope="col" class="r"><button type="button" class="sort">{{ __('Other courses') }}</button></th>@endif
        <th scope="col" class="r"><button type="button" class="sort">{{ __('gender_male') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('gender_female') }}</button></th>
        <th scope="col" class="r">{{ __('Lowest, highest') }}</th>
        <th scope="col"><button type="button" class="sort">{{ __('Step') }}</button></th>
    </tr></thead>
    <tbody>
    @foreach($courses as $c)
    <tr>
        <th scope="row" data-v="{{ $c->code }}"><a href="{{ route('admin.performance.course', ['course' => $c->key] + $of->link()) }}">{{ $c->code }}</a><small>{{ $c->title }}</small>@if($own = $open['course:' . $c->key] ?? null)<span class="eq-pill acc">{{ $own->map->actionLabel()->unique()->implode(', ') }}</span>@endif</th>
        <td>{{ collect($c->teachers)->pluck('name')->implode(', ') ?: __('Nobody named') }}</td>
        <td class="r" data-v="{{ $c->expected ? $c->n / $c->expected : 1 }}">{{ $c->n }}/{{ max($c->expected, $c->n) }}</td>
        <td class="r" data-v="{{ $c->avg ?? -1 }}">{{ $p($c->avg) }}</td>
        <td class="r" data-v="{{ $c->rate ?? -1 }}"><span class="{{ $c->rate !== null && $c->rate < 50 ? 'pf-down' : '' }}">{{ $p($c->rate) }}</span></td>
        @if(!$of->mine)<td class="r {{ $c->against !== null && $c->against <= -12 ? 'pf-down' : '' }}" data-v="{{ $c->against ?? -999 }}">{{ $c->against === null ? '–' : ($c->against > 0 ? '+' : '') . $c->against }}</td>@endif
        <td class="r" data-v="{{ $c->m['avg'] ?? -1 }}">{{ $p($c->m['avg']) }}</td>
        <td class="r" data-v="{{ $c->f['avg'] ?? -1 }}">{{ $p($c->f['avg']) }}</td>
        <td class="r">{{ $c->n ? $p($c->low) . ', ' . $p($c->high) : '–' }}</td>
        <td data-v="{{ array_search($c->status, array_keys(Performance::STATUS)) }}"><span class="eq-pill {{ $tones[$c->status] }}">{{ __(Performance::STATUS[$c->status]) }}</span></td>
    </tr>
    @endforeach
    </tbody>
</table>
</div>
