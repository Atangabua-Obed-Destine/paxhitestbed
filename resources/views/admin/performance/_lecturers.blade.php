@php $lecturers = $of->lecturers(); @endphp
<p class="eq-hint" style="margin:0 0 10px">{{ __('A low pass rate alone does not say a lecturer teaches badly: look first at "Other courses", how the same students do elsewhere.') }}</p>
@if($lecturers->isEmpty())
<div class="eq-card eq-empty">{{ __('No lecturer is on the timetable for these courses.') }}</div>
@else
<form data-pick="lecturer">
<div class="eq-card pf-wrap">
<table class="pf-table" data-sortable>
    <thead><tr>
        @if($may)<th scope="col"><input type="checkbox" data-all aria-label="{{ __('Tick everybody') }}"></th>@endif
        <th scope="col"><button type="button" class="sort">{{ __('Lecturer') }}</button></th>
        <th scope="col"><button type="button" class="sort">{{ __('Courses') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Marks') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Average') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Passed') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Other courses') }}</button></th>
        <th scope="col" class="r"><button type="button" class="sort">{{ __('Students came') }}</button></th>
        <th scope="col"><button type="button" class="sort">{{ __('Marks missing in') }}</button></th>
    </tr></thead>
    <tbody>
    @foreach($lecturers as $l)
    <tr>
        @if($may)<td><input type="checkbox" name="ids[]" value="{{ $l->id }}" data-name="{{ $l->name }}" aria-label="{{ $l->name }}"></td>@endif
        <th scope="row" data-v="{{ $l->name }}">{{ $l->name }}@if($own = $open['lecturer:' . $l->id] ?? null) <span class="eq-pill acc">{{ $own->map->actionLabel()->implode(', ') }}</span>@endif</th>
        <td data-v="{{ $l->courses->count() }}">
            @foreach($l->courses as $c)<a href="{{ route('admin.performance.course', ['course' => $c->key] + $of->link()) }}">{{ $c->code }}</a> <span style="color:var(--eq-muted)">{{ $c->n ? $p($c->avg) : __('no marks') }}</span>@if(!$loop->last), @endif @endforeach
        </td>
        <td class="r" data-v="{{ $l->n }}">{{ $l->n }}</td>
        <td class="r" data-v="{{ $l->avg ?? -1 }}">{{ $p($l->avg) }}</td>
        <td class="r" data-v="{{ $l->rate ?? -1 }}">{{ $p($l->rate) }}</td>
        <td class="r {{ $l->against !== null && $l->against <= -12 ? 'pf-down' : '' }}" data-v="{{ $l->against ?? -999 }}">{{ $l->against === null ? '–' : ($l->against > 0 ? '+' : '') . $l->against }}</td>
        <td class="r" data-v="{{ $l->attended ?? -1 }}">{{ $p($l->attended) }}</td>
        <td data-v="{{ $l->waiting->count() }}">@if($l->waiting->isEmpty()){{ __('None') }}@else<span class="pf-down">{{ $l->waiting->map(fn ($c) => $c->code . ' (' . $c->missing . ')')->implode(', ') }}</span>@endif</td>
    </tr>
    @endforeach
    </tbody>
</table>
</div>
@if($may)<div class="pf-bar"><span data-count>{{ __('Tick the lecturers, then choose what to do.') }}</span><button type="button" class="eq-btn eq-btn-primary eq-btn-sm" data-act disabled>{{ __('Take action') }}</button></div>@endif
</form>
@endif
