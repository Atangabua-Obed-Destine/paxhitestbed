@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.audit-log._style')
@php
    use App\Services\Audit\Catalogue;
    use App\Services\Audit\Search;
    $to = fn (array $change = []) => route('admin.audit-log.index', $search->link($change));
    $filtered = $search->who || $search->area || $search->kind || $search->flag || $search->text || $search->night || $search->everything;
    $day = null;
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('Audit trail') }}</h4>
                <p class="eq-sub">{{ __('What everybody did in the system, and what it changed.') }}
                    @if($seal['until'] && $seal['wrong']->isEmpty())
                        {{ __('Lines up to :day are sealed and unchanged.', ['day' => \Carbon\Carbon::parse($seal['until'])->format('d M Y')]) }}
                    @endif
                </p>
            </div>
            <div class="eq-head-side">
                @if($seal['until'])
                <form method="post" action="{{ route('admin.audit-log.check') }}" style="margin:0">@csrf<button class="eq-btn eq-btn-ghost eq-btn-sm" title="{{ __('Reads every sealed line again and compares it with its seal') }}"><i class="fas fa-shield-alt" aria-hidden="true"></i> {{ __('Check it was not altered') }}</button></form>
                @endif
                @can('audit-log-export')
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.audit-log.print', $search->link()) }}" target="_blank" rel="noopener"><i class="fas fa-print" aria-hidden="true"></i> {{ __('Print') }}</a>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.audit-log.export', $search->link()) }}"><i class="fas fa-file-csv" aria-hidden="true"></i> {{ __('Excel') }}</a>
                @endcan
            </div>
        </div>

        @if($seal['wrong']->isNotEmpty())
        <div class="eq-stop" role="alert" style="margin:0 0 16px">
            <b>{{ __('Somebody touched the audit trail itself.') }}</b>
            {{ __('On these days it no longer says what it said when it was sealed:') }}
            @foreach($seal['wrong'] as $w)
                <a href="{{ route('admin.audit-log.index', ['from' => $w->day, 'to' => $w->day, 'all' => 1]) }}">{{ \Carbon\Carbon::parse($w->day)->format('d M Y') }}</a>@if($w->found_count != $w->line_count) ({{ __(':a lines then, :b now', ['a' => number_format($w->line_count), 'b' => number_format($w->found_count)]) }})@endif{{ $loop->last ? '.' : ',' }}
            @endforeach
            {{ __('This can only be done from outside the pages. Compare with a backup.') }}
        </div>
        @endif

        <button type="button" class="eq-btn eq-btn-ghost au-fold" aria-expanded="false" aria-controls="auForm"><i class="fas fa-sliders-h" aria-hidden="true"></i> {{ __('Search and filter') }}</button>
        <form class="eq-card au-form" method="get" action="{{ route('admin.audit-log.index') }}" id="auForm">
            @if($search->record)<input type="hidden" name="record" value="{{ implode(':', $search->record) }}">@endif
            @if($search->about)<input type="hidden" name="about" value="{{ implode(':', $search->about) }}">@endif
            @if($search->flag)<input type="hidden" name="flag" value="{{ $search->flag }}">@endif
            <div>
                <label class="t" for="auPeriod">{{ __('When') }}</label>
                <select class="eq-select" id="auPeriod" name="period">
                    @foreach(Search::PERIODS as $k => $v)<option value="{{ $k }}" @selected($search->period === (string) $k)>{{ __($v) }}</option>@endforeach
                </select>
            </div>
            <div id="auDates" @if($search->period !== 'dates') hidden @endif>
                <span class="t" style="display:block;margin:0 0 4px;font-size:12.5px;font-weight:600;color:var(--eq-muted)">{{ __('From and to') }}</span>
                <div class="au-two">
                    <input class="eq-input" type="date" name="from" aria-label="{{ __('From') }}" max="{{ now()->toDateString() }}" value="{{ $search->period === 'dates' ? $search->from?->toDateString() : '' }}">
                    <input class="eq-input" type="date" name="to" aria-label="{{ __('To') }}" max="{{ now()->toDateString() }}" value="{{ $search->period === 'dates' ? $search->to?->copy()->subDay()->toDateString() : '' }}">
                </div>
            </div>
            <div>
                <label class="t" for="auWho">{{ __('Done by') }}</label>
                <select class="eq-select select2" id="auWho" name="who">
                    <option value="">{{ __('Anybody') }}</option>
                    @if($whoName)<option value="{{ $search->who }}" selected>{{ $whoName }}</option>@endif
                    @foreach(Search::WHO as $k => $v)<option value="{{ $k }}" @selected($search->who === $k)>{{ __($v) }}</option>@endforeach
                    <optgroup label="{{ __('Staff') }}">
                        @foreach($staff as $u)<option value="staff:{{ $u->id }}" @selected($search->who === 'staff:' . $u->id)>{{ trim($u->first_name . ' ' . $u->last_name) }}{{ $u->staff_id ? ' (' . $u->staff_id . ')' : '' }}{{ (string) $u->status === '1' ? '' : ', ' . __('not active') }}</option>@endforeach
                    </optgroup>
                </select>
            </div>
            <div>
                <label class="t" for="auPerson">{{ __('About a student or member of staff') }}</label>
                <input class="eq-input" id="auPerson" name="person" value="{{ $asked }}" placeholder="{{ __('Name or matricule') }}" autocomplete="off">
            </div>
            <div>
                <label class="t" for="auArea">{{ __('Part of the school') }}</label>
                <select class="eq-select" id="auArea" name="area">
                    <option value="">{{ __('Everywhere') }}</option>
                    @foreach(Catalogue::AREAS as $k => $v)<option value="{{ $k }}" @selected($search->area === $k)>{{ __($v) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="t" for="auKind">{{ __('What was done') }}</label>
                <select class="eq-select" id="auKind" name="kind">
                    <option value="">{{ __('Anything') }}</option>
                    @foreach(Catalogue::KINDS as $k => $v)<option value="{{ $k }}" @selected($search->kind === $k)>{{ __($v) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="t" for="auText">{{ __('Containing') }}</label>
                <input class="eq-input" type="search" id="auText" name="q" value="{{ $search->text }}" placeholder="{{ __('Name, amount, receipt number…') }}">
            </div>
            <div class="au-foot">
                <label class="eq-check"><input type="checkbox" name="night" value="1" @checked($search->night)> {{ __('Only between 22:00 and 05:00') }}</label>
                <label class="eq-check"><input type="checkbox" name="all" value="1" @checked($search->everything)> {{ __('Also what changes nothing or happens all the time') }}</label>
                <div class="push">
                    @if($filtered || $search->about || $search->record || $search->period !== '30')<a class="eq-btn eq-btn-ghost" href="{{ route('admin.audit-log.index') }}">{{ __('Start again') }}</a>@endif
                    <button class="eq-btn eq-btn-primary">{{ __('Show') }}</button>
                </div>
            </div>
        </form>

        @if($asked !== '')
        <div class="au-about" role="status" style="display:block">
            @if($people->isEmpty())
                {{ __('Nobody is called “:name”. Try the family name alone, or the matricule.', ['name' => $asked]) }}
            @else
                {{ __('Several people answer to “:name”. Whose history do you want?', ['name' => $asked]) }}
                <ul class="au-choose">
                    @foreach($people as $p)
                    <li><a href="{{ $to(['about' => $p['key'], 'period' => 'all']) }}">{{ $p['name'] }}<br><small>{{ ['student' => __('Student'), 'staff' => __('Staff'), 'application' => __('Applicant')][$p['kind']] }}{{ $p['number'] ? ', ' . $p['number'] : '' }}</small></a></li>
                    @endforeach
                </ul>
            @endif
        </div>
        @endif

        @if($search->about || $search->record)
        @php
            $open = $search->record ? Catalogue::link(...$search->record) : Catalogue::link(['student' => 'students', 'staff' => 'users', 'application' => 'applications'][$search->about[0]], $search->about[1]);
        @endphp
        <div class="au-about">
            <span>{!! $search->record ? __('The history of :what', ['what' => '<b>' . e($recordName) . '</b>']) : __('Everything about :who', ['who' => '<b>' . e($aboutName) . '</b>']) !!}</span>
            @if($open)<a href="{{ $open }}">{{ __('Open the record') }}</a>@endif
            <a href="{{ $to(['about' => null, 'record' => null, 'period' => '30']) }}">{{ __('Back to everybody') }}</a>
        </div>
        @endif

        @if($warnings['any'] || $search->flag)
        <section class="au-look" aria-labelledby="auLook">
            <h5 id="auLook">{{ __('Worth a look') }}</h5>
            <div class="au-chips">
                <a class="plain" href="{{ $to(['flag' => null]) }}" @if(!$search->flag) aria-current="true" @endif>{{ __('Show all') }}</a>
                <a href="{{ $to(['flag' => 'any']) }}" @if($search->flag === 'any') aria-current="true" @endif><b>{{ number_format($warnings['any']) }}</b> {{ __('worth a look') }}</a>
                @foreach(Catalogue::FLAGS as $k => $v)
                    @if($warnings[$k] || $search->flag === $k)<a href="{{ $to(['flag' => $k]) }}" @if($search->flag === $k) aria-current="true" @endif><b>{{ number_format($warnings[$k]) }}</b> {{ __($v) }}</a>@endif
                @endforeach
            </div>
        </section>
        @endif

        @forelse($rows as $row)
            @php $who = $say->who($row); @endphp
            @if($day !== $row->created_at->toDateString())
                @if($day !== null)</ol>@endif
                @php $day = $row->created_at->toDateString(); @endphp
                <h5 class="au-day">{{ $row->created_at->isToday() ? __('Today') : ($row->created_at->isYesterday() ? __('Yesterday') : $row->created_at->translatedFormat('l d F Y')) }}</h5>
                <ol class="au-list">
            @endif
            <li class="au-item">
                <time class="au-time" datetime="{{ $row->created_at->toIso8601String() }}">{{ $row->created_at->format('H:i') }}</time>
                <div class="au-who">{{ $who['name'] }}@if($who['as'])<small>{{ $who['as'] }}</small>@elseif($who['kind'])<small>{{ $who['kind'] }}</small>@endif</div>
                <div class="au-what">
                    <a href="{{ route('admin.audit-log.show', $row->id) }}">{{ $say->headline($row) }}</a>
                    @include('admin.audit-log._said')
                </div>
                <div class="au-side">@include('admin.audit-log._pills')</div>
            </li>
            @if($loop->last)</ol>@endif
        @empty
            <div class="eq-card eq-empty" style="margin-top:18px">
                {{ __('Nothing fits.') }}
                @if($search->period !== 'all')<a href="{{ $to(['period' => 'all', 'from' => null, 'to' => null]) }}">{{ __('Look in all the years') }}</a>@endif
            </div>
        @endforelse

        @if($rows->total())
        <div style="display:flex;flex-wrap:wrap;gap:10px 24px;align-items:center;justify-content:space-between;margin-top:16px">
            <span class="eq-meta" style="margin:0">{{ __(':a to :b of :n actions', ['a' => number_format($rows->firstItem() ?? 0), 'b' => number_format($rows->lastItem() ?? 0), 'n' => number_format($rows->total())]) }}</span>
            {{ $rows->onEachSide(1)->links() }}
        </div>
        @endif
    </div>
</div>
@endsection
@section('page_js')
<script>
(function () {
    var period = document.getElementById('auPeriod'), dates = document.getElementById('auDates');
    period.addEventListener('change', function () {
        dates.hidden = period.value !== 'dates';
        if (!dates.hidden) { dates.querySelector('input').focus(); }
    });
    var fold = document.querySelector('.au-fold'), form = document.getElementById('auForm');
    fold.addEventListener('click', function () {
        fold.setAttribute('aria-expanded', form.classList.toggle('open') ? 'true' : 'false');
    });
    // empty boxes stay out of the address, so that it can be kept or sent to somebody
    document.getElementById('auForm').addEventListener('submit', function () {
        this.querySelectorAll('input,select').forEach(function (f) { if (f.value === '' || (dates.hidden && dates.contains(f))) { f.disabled = true; } });
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('#auForm [disabled]').forEach(function (f) { f.disabled = false; });
    });
})();
</script>
@endsection
