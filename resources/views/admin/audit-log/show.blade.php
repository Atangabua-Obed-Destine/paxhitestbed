@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.audit-log._style')
@php
    use App\Services\Audit\Catalogue;
    use App\Services\Audit\Narrator;
    use App\Services\Audit\Values;
    $who = $say->who($row);
    $typed = Values::decode($row->new_values)['typed'] ?? [];
    $told = ['done' => __('Done'), 'stopped' => __('Not done'), 'refused' => __('Refused'), 'failed' => __('Stopped by an error'), 'unfinished' => __('Never finished')][$row->outcome] ?? null;
    $person = $row->acting_admin_id ? 'staff:' . $row->acting_admin_id : ($row->user_id ? (['users' => 'staff', 'students' => 'student', 'applicants' => 'applicant'][Catalogue::tableOf($row->getRawOriginal('user_type'))] ?? 'staff') . ':' . $row->user_id : null);
    $told_changes = $changes->filter(fn ($c) => !$c->routine)->count();
    $signing = in_array($row->event, ['logged_in', 'logged_out', 'failed_login', 'login_blocked'], true);
    // a sign-in changes nothing; what it is said to have changed is only itself
    if ($signing) { $changes = $changes->reject(fn ($c) => $c->id === $row->id); }
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $say->headline($row) }}</h4>
                <p class="eq-sub">{{ $row->created_at->translatedFormat('l d F Y') }}, {{ $row->created_at->format('H:i:s') }}@if($row->subject && !in_array($row->event, ['logged_in', 'logged_out'], true)). {{ $row->subject }}@endif</p>
            </div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ $back }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('Audit trail') }}</a></div>
        </div>

        <div class="eq-card">
            <dl class="au-facts">
                <div><dt>{{ __('Done by') }}</dt><dd>{{ $who['name'] }}@if($who['as'])<small>{{ $who['as'] }}</small>@elseif($who['kind'])<small>{{ $who['kind'] }}</small>@endif
                    @if($person)<small><a href="{{ route('admin.audit-log.index', ['who' => $person, 'from' => $row->created_at->toDateString(), 'to' => $row->created_at->toDateString()]) }}">{{ __('What else they did that day') }}</a></small>@endif</dd></div>
                @if($told)<div><dt>{{ __('Result') }}</dt><dd>{{ $told }}@if($row->note)<small>{{ $row->event === 'downloaded' ? __('File: :name', ['name' => $row->note]) : __('The system answered: :what', ['what' => $row->note]) }}</small>@endif</dd></div>@endif
                @if($row->ip_address && $row->user_agent !== 'Symfony')<div><dt>{{ __('From') }}</dt><dd>{{ Narrator::device($row->user_agent) ?: __('Unknown device') }}<small>{{ __('Internet address :ip', ['ip' => $row->ip_address]) }}</small></dd></div>@endif
                @if($row->flags)<div><dt>{{ __('Worth a look') }}</dt><dd><div class="eq-pills" style="margin-top:3px">@include('admin.audit-log._pills')</div></dd></div>@endif
            </dl>
        </div>

        @if($typed)
        <section class="eq-section">
            <h5>{{ __('What was typed') }}</h5>
            <div class="eq-card" style="padding:0;overflow:hidden"><table class="au-table" style="border-top:0"><tbody>
                @foreach($typed as $field => $value)
                    @if($value !== null && $value !== '')<tr><th scope="row">{{ $say->label((string) $field) }}</th><td>{{ $say->show('', (string) $field, $value) }}</td></tr>@endif
                @endforeach
            </tbody></table></div>
        </section>
        @endif

        @if(!$signing || $changes->isNotEmpty())
        <section class="eq-section">
            <h5>{{ $told_changes ? trans_choice('{1} What it changed|[2,*] What it changed (:count records)', $told_changes, ['count' => number_format($told_changes)]) : __('What it changed') }}</h5>
            @forelse($changes as $c)
            @php
                $fields = collect($say->fields($c));
                $main = $fields->where('minor', false);
                $small = $fields->where('minor', true);
                $table = $c->table_name ?: Catalogue::tableOf($c->getRawOriginal('auditable_type'));
                $both = $c->event === 'updated';
                $link = $c->event === 'deleted' ? null : Catalogue::link($table, $c->auditable_id);
                $extra = $c->description && !preg_match('/^\w+ was \w+$/', $c->description) && (!$main->count() || in_array($c->event, ['deleted', 'impersonated', 'impersonation_ended', 'login_blocked'], true)) ? $c->description : null;
            @endphp
            <article class="eq-card au-change" id="line-{{ $c->id }}">
                <header>
                    <div>
                        <h6>{{ $say->what($c) }}@if($c->subject): {{ $c->subject }}@endif</h6>
                        @if($c->changes > 1 && $c->id !== $row->id)<p>{{ __(':n records at once. They were too many to keep one by one.', ['n' => number_format($c->changes)]) }}</p>@endif
                        @if($extra)<p>{{ $extra }}</p>@endif
                    </div>
                    <div class="au-links">
                        @if($link)<a href="{{ $link }}">{{ __('Open the record') }}</a>@endif
                        @if($c->auditable_id && $table)<a href="{{ route('admin.audit-log.index', ['record' => $table . ':' . $c->auditable_id]) }}">{{ __('Its whole history') }}</a>@endif
                    </div>
                </header>
                @foreach([[$main, false], [$small, true]] as [$some, $folded])
                    @continue($some->isEmpty())
                    @if($folded)<details @if($main->isEmpty()) open @endif><summary>{{ __('Smaller details') }}</summary>@endif
                    <table class="au-table">
                        <thead><tr><th scope="col">{{ __('What') }}</th>@if($both)<th scope="col">{{ __('Before') }}</th><th scope="col">{{ __('After') }}</th>@else<th scope="col">{{ $c->event === 'deleted' ? __('What it was') : __('Value') }}</th>@endif</tr></thead>
                        <tbody>
                            @foreach($some as $f)
                            <tr>
                                <th scope="row">{{ $f['label'] }}</th>
                                @if($both)
                                <td class="was" data-l="{{ __('Before') }}">@if($f['old'] === '' || $f['old'] === null)<span class="au-none">{{ __('nothing') }}</span>@else{{ $f['old'] }}@endif</td>
                                <td class="{{ $f['changed'] ? 'now' : 'was' }}" data-l="{{ __('After') }}">@if($f['new'] === '' || $f['new'] === null)<span class="au-none">{{ __('nothing') }}</span>@else{{ $f['new'] }}@endif</td>
                                @else
                                <td>{{ $c->event === 'deleted' ? $f['old'] : $f['new'] }}</td>
                                @endif
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if($folded)</details>@endif
                @endforeach
            </article>
            @empty
            <div class="eq-card eq-empty">
                @if($row->event === 'downloaded') {{ __('Nothing: a file was taken out of the system.') }}
                @elseif($row->event === 'refused') {{ __('Nothing: they do not have the right to do this.') }}
                @elseif($row->outcome === 'unfinished') {{ __('Nothing was saved. The page stopped before it was done.') }}
                @else {{ __('Nothing was changed.') }} @endif
            </div>
            @endforelse
            @if($more)<p class="eq-hint">{{ __('Only the first 300 are shown here. The Excel file has them all.') }}</p>@endif
        </section>
        @endif

        <details class="au-tech" style="margin-top:20px"><summary style="padding-left:0">{{ __('Technical details') }}</summary>
            <dl class="au-facts eq-card">
                <div><dt>{{ __('Line') }}</dt><dd>#{{ $row->id }}</dd></div>
                @if($row->url)<div><dt>{{ __('Page') }}</dt><dd>{{ $row->method }} {{ $row->url }}</dd></div>@endif
                @if($row->route)<div><dt>{{ __('Name inside the program') }}</dt><dd>{{ $row->route }}</dd></div>@endif
                @if($row->user_agent)<div><dt>{{ __('Browser, as it calls itself') }}</dt><dd>{{ $row->user_agent }}</dd></div>@endif
            </dl>
        </details>
    </div>
</div>
@endsection
