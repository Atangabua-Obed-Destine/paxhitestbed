@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php
    $canAct = auth()->user()->can('data-migration-reconcile');
    $badge = [
        'match' => ['success', __('Matches')], 'differs' => ['danger', __('Differs')], 'explained' => ['info', __('Explained')],
        'missing' => ['warning', __('No figure yet')], 'open' => ['warning', __('Not on the course list')],
    ];
    $gpaDiffs = $r['gpa']->where('state', '!=', 'match');
    $cgpaDiffs = $r['cgpa']->where('state', '!=', 'match');
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">

                {{-- ============ Where things stand ============ --}}
                <div class="card data-migration-reconciliation" id="signoff">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                        <h5 class="mb-0">{{ __('Reconciliation') }}</h5>
                        <div>
                            <a href="{{ route('admin.data-migration.reconciliation.export') }}" class="btn btn-sm btn-outline-primary">{{ __('Download as Excel') }}</a>
                            <a href="{{ route('admin.data-migration.index') }}" class="btn btn-sm btn-light">{{ __('Back to Data migration') }}</a>
                        </div>
                    </div>
                    <div class="card-block">
                        <p class="mb-3">{{ __("The check before go-live: what the system now holds, beside the school's own figures. Results waiting for verification are included, so problems can be found before a sheet is locked.") }}</p>

                        <div class="row mb-3 text-center reconciliation-figures">
                            @foreach([
                                'students' => __('Students'), 'current' => __('Current'), 'graduates' => __('Graduates'), 'left' => __('Left'),
                                'sheets' => __('Mark sheets'), 'results' => __('Results'),
                            ] as $k => $label)
                                <div class="col-4 col-md-2 mb-2">
                                    <div class="border rounded py-2">
                                        <div class="h5 mb-0">{{ number_format($r['figures'][$k]) }}</div>
                                        <div class="small text-muted">{{ $label }}</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        @if($r['signoff'])
                            <div class="alert {{ $r['signed_off'] ? 'alert-success' : 'alert-warning' }} reconciliation-signed">
                                {{ __('Signed off by :name on :date.', ['name' => trim(optional($r['signoff']->signer)->first_name . ' ' . optional($r['signoff']->signer)->last_name), 'date' => $r['signoff']->created_at->format('d/m/Y H:i')]) }}
                                @if($r['signoff']->note) <em>"{{ $r['signoff']->note }}"</em> @endif
                                <strong>{{ $r['signed_off'] ? __('Nothing has changed since.') : __('Something has changed since: check again and sign off again.') }}</strong>
                            </div>
                        @endif

                        @if($r['blockers'])
                            <div class="alert alert-warning reconciliation-blockers mb-0">
                                <strong>{{ __('Not ready to sign off yet:') }}</strong>
                                <ul class="mb-0 mt-1">
                                    @foreach($r['blockers'] as $b)<li>{{ $b }}</li>@endforeach
                                </ul>
                            </div>
                        @elseif(!$r['signed_off'])
                            <div class="alert alert-success reconciliation-ready">{{ __('Everything is accounted for. It can be signed off.') }}</div>
                            @if($canAct)
                                <form method="post" action="{{ route('admin.data-migration.reconciliation.signoff') }}" class="border rounded p-3">
                                    @csrf
                                    <div class="mb-2">
                                        <label class="form-label small" for="so-note">{{ __('Note (optional)') }}</label>
                                        <input type="text" name="note" id="so-note" class="form-control form-control-sm" maxlength="2000">
                                    </div>
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" name="confirm" value="1" id="so-confirm" required>
                                        <label class="form-check-label" for="so-confirm">{{ __('I have checked these figures against the school\'s records and approve them.') }}</label>
                                    </div>
                                    <button type="submit" class="btn btn-success">{{ __('Sign off') }}</button>
                                </form>
                            @endif
                        @endif
                    </div>
                </div>

                {{-- ============ Counts ============ --}}
                <div class="card" id="count">
                    <div class="card-header"><h5 class="mb-0">{{ __("1. Counts against the school's lists") }}</h5></div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __("Type in the school's own figure for each line. A line that differs is either corrected (send the Students or Graduations file again) or explained.") }}</p>
                        @if($r['counts']->isEmpty())
                            <p class="text-muted">{{ __('No students imported yet.') }}</p>
                        @else
                            @if($canAct)<form method="post" action="{{ route('admin.data-migration.reconciliation.counts') }}" id="counts-form">@csrf</form>@endif
                            <div class="table-responsive">
                                <table class="table table-sm reconciliation-counts">
                                    <thead><tr><th>{{ __('Programme') }}</th><th>{{ __('What') }}</th><th class="text-end">{{ __('In the system') }}</th><th style="width:9rem">{{ __("School's figure") }}</th><th>{{ __('Result') }}</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($r['counts'] as $c)
                                        <tr>
                                            <td>{{ $c['programme'] }}</td>
                                            <td>{{ $c['group'] }}: {{ $c['what'] }}</td>
                                            <td class="text-end">{{ number_format($c['system']) }}</td>
                                            <td>
                                                @if($canAct)
                                                    <input type="text" inputmode="numeric" name="expected[{{ $c['key'] }}]" value="{{ $c['expected'] }}" form="counts-form" class="form-control form-control-sm text-end" aria-label="{{ __("School's figure") }}">
                                                @else
                                                    {{ $c['expected'] ?? '—' }}
                                                @endif
                                            </td>
                                            <td><span class="badge badge-{{ $badge[$c['state']][0] }}">{{ $badge[$c['state']][1] }}</span>@if($c['note'])<div class="small text-muted">{{ $c['note'] }}</div>@endif</td>
                                            <td>@if($canAct && in_array($c['state'], ['differs', 'explained']))@include('admin.data-migration.partials.explain', ['kind' => 'count', 'key' => $c['key'], 'note' => $c['note']])@endif</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if($canAct)<button type="submit" form="counts-form" class="btn btn-primary btn-sm">{{ __('Save the figures') }}</button>@endif
                        @endif

                        <h6 class="mt-4">{{ __('Mark sheets') }}</h6>
                        @if($r['sheets']->isEmpty())
                            <p class="text-muted small mb-0">{{ __('No mark sheets yet.') }}</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm small mb-0">
                                    <thead><tr><th>{{ __('Year') }}</th><th>{{ __('Semester') }}</th><th>{{ __('Programme') }}</th><th class="text-end">{{ __('Students') }}</th><th class="text-end">{{ __('Results') }}</th><th>{{ __('Status') }}</th></tr></thead>
                                    <tbody>
                                    @foreach($r['sheets'] as $b)
                                        <tr>
                                            <td>{{ optional($b->session)->title }}</td>
                                            <td>{{ optional($b->semester)->title }}</td>
                                            <td>{{ optional($b->program)->title }}</td>
                                            <td class="text-end">{{ $b->summary['students'] ?? 0 }}</td>
                                            <td class="text-end">{{ $b->summary['results'] ?? 0 }}</td>
                                            <td><a href="{{ route('admin.data-migration.batch', $b->id) }}">#{{ $b->id }}</a>
                                                <span class="badge badge-{{ $b->status === 'verified' ? 'success' : 'warning' }}">{{ $b->status === 'verified' ? __('Verified') : __('Waiting for verification') }}</span></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- ============ GPA and CGPA ============ --}}
                <div class="card" id="gpa">
                    <div class="card-header"><h5 class="mb-0">{{ __('2. Computed GPA beside the printed one') }}</h5></div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('Semester GPAs come from the mark sheets\' "GPA as printed" column; CGPAs from the Graduations file. A difference above :t is corrected (fix the sheet and send it again, or reopen and correct it) or explained.', ['t' => $tolerance]) }}</p>
                        <p class="mb-2">
                            {{ trans_choice(':count semester GPA compared|:count semester GPAs compared', $r['gpa']->count(), ['count' => $r['gpa']->count()]) }},
                            {{ trans_choice(':count differs|:count differ', $gpaDiffs->count(), ['count' => $gpaDiffs->count()]) }}.
                            {{ trans_choice(':count CGPA compared|:count CGPAs compared', $r['cgpa']->count(), ['count' => $r['cgpa']->count()]) }},
                            {{ trans_choice(':count differs|:count differ', $cgpaDiffs->count(), ['count' => $cgpaDiffs->count()]) }}.
                        </p>

                        @if($r['years']->isNotEmpty())
                            <h6 id="years">{{ __('Semester GPA differences by year') }}</h6>
                            <table class="table table-sm small reconciliation-years" style="max-width:44rem">
                                <thead><tr><th>{{ __('Year') }}</th><th class="text-end">{{ __('Compared') }}</th><th class="text-end">{{ __('Differ') }}</th><th class="text-end">{{ __('Average difference') }}</th><th></th></tr></thead>
                                <tbody>
                                @foreach($r['years'] as $y)
                                    <tr>
                                        <td>{{ $y['year'] }}</td>
                                        <td class="text-end">{{ $y['compared'] }}</td>
                                        <td class="text-end">{{ $y['differ'] }} ({{ $y['share'] }}%)</td>
                                        <td class="text-end">{{ $y['average'] !== null ? sprintf('%+.2f', $y['average']) : '—' }}</td>
                                        <td>@if($y['cluster'])<span class="badge badge-danger">{{ __('Most differ: the grading scale may have changed this year') }}</span>@endif</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                            @if($r['years']->contains('cluster', true))
                                <div class="alert alert-info small reconciliation-scale">{{ __("When most GPAs of a year differ in the same direction, the school graded that year on a different scale. Ask the Registrar for that year's mark bands: those years then get their own scale before go-live. Differences scattered across years are typing errors on the sheets.") }}</div>
                            @endif
                        @endif

                        @foreach(['gpa' => [$gpaDiffs, __('Semester GPAs that differ')], 'cgpa' => [$cgpaDiffs, __('CGPAs that differ')]] as $kind => [$rows, $heading])
                            @if($rows->isNotEmpty())
                                <h6 class="mt-3" @if($kind === 'cgpa') id="cgpa" @endif>{{ $heading }}</h6>
                                <div class="table-responsive">
                                    <table class="table table-sm reconciliation-{{ $kind }}">
                                        <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ $kind === 'gpa' ? __('Year and semester') : __('Graduated') }}</th><th class="text-end">{{ __('Printed') }}</th><th class="text-end">{{ __('Computed') }}</th><th class="text-end">{{ __('Difference') }}</th><th>{{ __('Result') }}</th><th></th></tr></thead>
                                        <tbody>
                                        @foreach($rows as $g)
                                            <tr>
                                                <td><a href="{{ route('admin.student.show', $g['student_id']) }}">{{ $g['matricule'] }}</a></td>
                                                <td>{{ $g['name'] }}</td>
                                                <td>{{ $g['programme'] }}</td>
                                                <td>{{ $g['year'] }}@if($kind === 'gpa') · {{ $g['semester'] }} · <a href="{{ route('admin.data-migration.batch', $g['batch_id']) }}">#{{ $g['batch_id'] }}</a>@endif</td>
                                                <td class="text-end">{{ number_format($g['printed'], 2) }}</td>
                                                <td class="text-end">{{ $g['computed'] !== null ? number_format($g['computed'], 2) : '—' }}</td>
                                                <td class="text-end">{{ $g['difference'] !== null ? sprintf('%+.2f', $g['difference']) : '—' }}</td>
                                                <td><span class="badge badge-{{ $badge[$g['state']][0] }}">{{ $badge[$g['state']][1] }}</span>@if($g['note'])<div class="small text-muted">{{ $g['note'] }}</div>@endif</td>
                                                <td>@if($canAct)@include('admin.data-migration.partials.explain', ['kind' => $kind, 'key' => $g['key'], 'note' => $g['note']])@endif</td>
                                            </tr>
                                        @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- ============ Courses to map ============ --}}
                <div class="card" id="course">
                    <div class="card-header"><h5 class="mb-0">{{ __("3. Failed courses not on the programme's course list") }}</h5></div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __("Current students owe these, but course registration only offers courses on the programme's list, so they cannot be taken again. Add each course to the programme's semester list or match it to the course that replaced it; it then leaves this list by itself. If a course is to be left as it is, explain why.") }}
                            <a href="{{ route('admin.enroll-subject.index') }}">{{ __('Open Enroll Courses') }}</a></p>
                        @if($r['courses']->isEmpty())
                            <p class="text-success mb-0 reconciliation-courses-none">{{ __('None: every failed course can be registered as a carry-over.') }}</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm reconciliation-courses">
                                    <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Course') }}</th><th class="text-end">{{ __('Best mark') }}</th><th>{{ __('Failed in') }}</th><th>{{ __('Result') }}</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($r['courses'] as $c)
                                        <tr>
                                            <td><a href="{{ route('admin.student.show', $c['student_id']) }}">{{ $c['matricule'] }}</a></td>
                                            <td>{{ $c['name'] }}</td>
                                            <td>{{ $c['programme'] }}</td>
                                            <td>{{ $c['code'] }} {{ $c['title'] }} ({{ (float) $c['credits'] }} cr)</td>
                                            <td class="text-end">{{ $c['best'] }}</td>
                                            <td>{{ $c['from'] }}</td>
                                            <td><span class="badge badge-{{ $badge[$c['state']][0] }}">{{ $badge[$c['state']][1] }}</span>@if($c['note'])<div class="small text-muted">{{ $c['note'] }}</div>@endif</td>
                                            <td>@if($canAct)@include('admin.data-migration.partials.explain', ['kind' => 'course', 'key' => $c['key'], 'note' => $c['note']])@endif</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- ============ Sample ============ --}}
                <div class="card" id="sample">
                    <div class="card-header"><h5 class="mb-0">{{ __('4. Transcripts compared side by side') }}</h5></div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('Choose at least :n migrated students across programmes and years. Open each official transcript beside the old one and record whether every course, mark and GPA matches.', ['n' => $sampleSize]) }}</p>
                        <p class="mb-2">
                            {{ __(':done of :need compared and matching', ['done' => $r['sample']['matches'], 'need' => $sampleSize]) }}
                            · {{ __(':n of :all programmes covered', ['n' => $r['sample']['programmes'], 'all' => $r['sample']['all_programmes']]) }}
                        </p>
                        @if($canAct)
                            <form method="post" action="{{ route('admin.data-migration.reconciliation.sample') }}" class="d-flex gap-2 mb-3" style="max-width:28rem">
                                @csrf
                                <input type="text" name="matricule" class="form-control form-control-sm" placeholder="{{ __('Matricule') }}" required aria-label="{{ __('Matricule') }}">
                                <button type="submit" class="btn btn-sm btn-primary text-nowrap">{{ __('Add to the sample') }}</button>
                            </form>
                        @endif
                        @if($r['sample']['rows']->isNotEmpty())
                            <div class="table-responsive">
                                <table class="table table-sm reconciliation-sample">
                                    <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Status') }}</th><th>{{ __('Years') }}</th><th class="text-end">{{ __('CGPA') }}</th><th>{{ __('Outcome') }}</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($r['sample']['rows'] as $s)
                                        <tr>
                                            <td>{{ $s['matricule'] }}</td>
                                            <td>{{ $s['name'] }}</td>
                                            <td>{{ $s['programme'] }}</td>
                                            <td>{{ $s['status'] }}</td>
                                            <td>{{ $s['years'] }}</td>
                                            <td class="text-end">{{ $s['cgpa'] !== null ? number_format($s['cgpa'], 2) : '—' }}</td>
                                            <td>
                                                @if($s['outcome'] === 'matches')
                                                    <span class="badge badge-success">{{ __('Matches') }}</span>
                                                @elseif($s['outcome'] === 'differs')
                                                    <span class="badge badge-danger">{{ __('Differs') }}</span>
                                                @else
                                                    <span class="badge badge-secondary">{{ __('Not compared yet') }}</span>
                                                @endif
                                                @if($s['note'])<div class="small text-muted">{{ $s['note'] }}</div>@endif
                                                @if($s['checked_by'] && $s['outcome'])<div class="small text-muted">{{ $s['checked_by'] }}, {{ optional($s['checked_at'])->format('d/m/Y') }}</div>@endif
                                            </td>
                                            <td class="text-nowrap">
                                                <a href="{{ route('admin.student.show', $s['student_id']) }}" target="_blank" class="btn btn-sm btn-light">{{ __('Transcript') }}</a>
                                                @if($canAct)
                                                    <details class="d-inline-block align-top">
                                                        <summary class="btn btn-sm btn-link text-nowrap">{{ $s['outcome'] ? __('Change') : __('Record outcome') }}</summary>
                                                        <form method="post" action="{{ route('admin.data-migration.reconciliation.sample.check', $s['student_id']) }}" class="mt-1" style="min-width:16rem">
                                                            @csrf
                                                            <textarea name="note" rows="2" class="form-control form-control-sm mb-1" placeholder="{{ __('What differs (needed for Differs)') }}" aria-label="{{ __('What differs') }}">{{ $s['note'] }}</textarea>
                                                            <button type="submit" name="outcome" value="matches" class="btn btn-sm btn-outline-success">{{ __('Matches') }}</button>
                                                            <button type="submit" name="outcome" value="differs" class="btn btn-sm btn-outline-danger">{{ __('Differs') }}</button>
                                                        </form>
                                                        <form method="post" action="{{ route('admin.data-migration.reconciliation.sample.remove', $s['student_id']) }}" class="mt-1">
                                                            @csrf
                                                            <button type="submit" class="btn btn-sm btn-link text-muted p-0">{{ __('Remove from the sample') }}</button>
                                                        </form>
                                                    </details>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- ============ Worth a look ============ --}}
                @php $att = $r['attention']; @endphp
                @if($att['graduates_without_record']->isNotEmpty() || $att['without_results']->isNotEmpty())
                    <div class="card" id="attention">
                        <div class="card-header"><h5 class="mb-0">{{ __('Worth a look') }}</h5></div>
                        <div class="card-block small">
                            <p class="text-muted">{{ __('These do not stop the sign-off: each can be right. Check them against the school\'s records.') }}</p>
                            @if($att['graduates_without_record']->isNotEmpty())
                                <p class="mb-1"><strong>{{ trans_choice(':count graduate has no graduation record (year, certificate number):|:count graduates have no graduation record (year, certificate number):', $att['graduates_without_record']->count(), ['count' => $att['graduates_without_record']->count()]) }}</strong></p>
                                <p>{{ $att['graduates_without_record']->map(fn ($s) => $s->student_id . ' ' . $s->last_name)->implode(', ') }}</p>
                            @endif
                            @if($att['without_results']->isNotEmpty())
                                <p class="mb-1"><strong>{{ trans_choice(':count current student or graduate has no results at all:|:count current students and graduates have no results at all:', $att['without_results']->count(), ['count' => $att['without_results']->count()]) }}</strong></p>
                                <p class="mb-0">{{ $att['without_results']->map(fn ($s) => $s->student_id . ' ' . $s->last_name)->implode(', ') }}</p>
                            @endif
                        </div>
                    </div>
                @endif

            </div>
        </div>
    </div>
</div>
@endsection
