@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.statistics._style')
@php
    use App\Services\SchoolStatistics;
    $to = fn (array $change = []) => route('admin.report.statistics.people', array_filter($stats->link() + $change, fn ($v) => $v !== null && $v !== ''));
    $share = fn ($n, $all) => $all ? round($n / $all * 100) . '%' : '0%';
    $picked = $stats->faculty ? 'f' . $stats->faculty : ($stats->programme ? 'p' . $stats->programme : '');
    $notes = [
        'age' => $stats->on->isToday() ? __('Age today.') : __('Age on :day, the end of that school year.', ['day' => $stats->on->format('d M Y')]),
        'region' => __('Different spellings are counted together, and a known town counts in its region.'),
        'religion' => __('Different spellings are counted together.'),
    ];
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('School statistics') }}</h4>
                <p class="eq-sub">{{ __('Click any number to see the names behind it.') }}</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.report.statistics.pdf', $stats->link()) }}" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> {{ __('Print') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.report.statistics.excel', $stats->link()) }}"><i class="fas fa-file-excel" aria-hidden="true"></i> {{ __('Excel') }}</a>
            </div>
        </div>

        @if($students)
        <form class="eq-card st-form" method="get" action="{{ route('admin.report.statistics') }}">
            <div>
                <label for="stYear">{{ __('School year') }}</label>
                <select class="eq-select" id="stYear" name="year">
                    @foreach($stats->years as $y)
                    <option value="{{ $y->id }}" @selected($stats->year?->id === $y->id)>{{ $y->title }}{{ (int) $y->current === 1 ? ' (' . __('this year') . ')' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="stIn">{{ __('Faculty or programme') }}</label>
                <select class="eq-select" id="stIn" name="in">
                    <option value="">{{ __('The whole school') }}</option>
                    @foreach($stats->choices() as $faculty => $programmes)
                    <optgroup label="{{ $stats->facultyName($faculty) }}">
                        @if($faculty)<option value="f{{ $faculty }}" @selected($picked === 'f' . $faculty)>{{ __('All of :faculty', ['faculty' => $stats->facultyName($faculty)]) }}</option>@endif
                        @foreach($programmes as $p)<option value="p{{ $p->id }}" @selected($picked === 'p' . $p->id)>{{ $p->title }}</option>@endforeach
                    </optgroup>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="stLevel">{{ __('Year of study') }}</label>
                <select class="eq-select" id="stLevel" name="level">
                    <option value="">{{ __('All') }}</option>
                    @foreach($stats->levels() as $n)<option value="{{ $n }}" @selected($stats->level === (int) $n)>{{ __('Year :n', ['n' => $n]) }}</option>@endforeach
                </select>
            </div>
            <div class="eq-inline">
                <button class="eq-btn eq-btn-primary">{{ __('Show') }}</button>
                @if($picked || $stats->level || !$stats->isCurrent())<a class="eq-btn eq-btn-ghost" href="{{ route('admin.report.statistics') }}">{{ __('Clear') }}</a>@endif
            </div>
        </form>
        @endif

        <div class="st-tops">
            @foreach(['students' => [__('Students'), $students, $stats->scope()], 'staff' => [__('Staff'), $staff, __('Active today')]] as $of => [$name, $n, $said])
            @if($n)
            <section class="eq-card st-top" aria-label="{{ $name }}">
                <h5>{{ $name }}. {{ $said }}</h5>
                <a class="st-big" href="{{ $to(['of' => $of]) }}">{{ number_format($n['total']) }}</a>
                <div class="st-bar" aria-hidden="true">
                    @foreach(['m', 'f', 'u'] as $s)@if($n[$s])<i class="{{ $s }}" style="flex:{{ $n[$s] }} 1 0"></i>@endif @endforeach
                </div>
                <ul class="st-key">
                    @foreach(['m' => 1, 'f' => 2, 'u' => 0] as $s => $code)
                    @if($n[$s] || $s !== 'u')
                    <li><i class="{{ $s }}" aria-hidden="true"></i>{{ SchoolStatistics::sexName($code) }} <a href="{{ $to(['of' => $of, 'sex' => $code]) }}"><b>{{ number_format($n[$s]) }}</b></a> ({{ $share($n[$s], $n['total']) }})</li>
                    @endif
                    @endforeach
                </ul>
            </section>
            @endif
            @endforeach
        </div>

        @if($students)
        <div class="eq-section">
            <h5>{{ __('Students') }}</h5>
            @if($students['total'] === 0)
            <div class="eq-card eq-empty" style="margin-bottom:16px">{{ __('No students are enrolled for these choices.') }}</div>
            @endif
            <div class="st-grid">
                @foreach($studentTables as $by => $table)
                    @include('admin.statistics._table', ['total' => $students, 'of' => 'students', 'note' => $notes[$by] ?? null])
                @endforeach
                @if($years->count() > 1)
                <section class="eq-card st-card" aria-label="{{ __('Each school year') }}">
                    <h6>{{ __('Each school year') }}</h6>
                    <table class="st-table">
                        <thead><tr><th scope="col"><span class="sr-only">{{ __('School year') }}</span></th><th scope="col">{{ __('gender_male') }}</th><th scope="col">{{ __('gender_female') }}</th>@if($years->sum('u'))<th scope="col">{{ __('Not filled in') }}</th>@endif<th scope="col">{{ __('Total') }}</th></tr></thead>
                        <tbody>
                        @foreach($years as $y)
                        <tr>
                            <th scope="row"><a href="{{ route('admin.report.statistics', $stats->link(['year' => $y['key']])) }}">{{ $y['label'] }}</a></th>
                            <td>{{ number_format($y['m']) }}</td><td>{{ number_format($y['f']) }}</td>@if($years->sum('u'))<td>{{ number_format($y['u']) }}</td>@endif<td>{{ number_format($y['total']) }}</td>
                        </tr>
                        @endforeach
                        </tbody>
                    </table>
                </section>
                @endif
                @if($checks->isNotEmpty())
                <section class="eq-card st-card" aria-label="{{ __('Records to put right') }}">
                    <h6>{{ __('Records to put right') }}</h6>
                    <p>{{ __('Open a list, then a name, to fill in what is missing. The figures follow at once.') }}</p>
                    <ul class="st-checks">
                        @foreach($checks as $k => $c)
                        <li><a href="{{ $to(['of' => 'students', 'by' => 'check', 'is' => $k]) }}">{{ $c['label'] }}</a><b>{{ number_format($c['count']) }}</b></li>
                        @endforeach
                    </ul>
                </section>
                @endif
            </div>
        </div>
        @endif

        @if($staff && $staff['total'])
        <div class="eq-section">
            <h5>{{ __('Staff') }}</h5>
            @if($picked || $stats->level || !$stats->isCurrent())<p class="eq-sub" style="margin:-4px 0 10px">{{ __('Staff as they are today, whatever is chosen above.') }}</p>@endif
            <div class="st-grid">
                @foreach($staffTables as $by => $table)
                    @include('admin.statistics._table', ['total' => $staff, 'of' => 'staff', 'note' => null])
                @endforeach
            </div>
        </div>
        @endif
    </div>
</div>
@endsection
