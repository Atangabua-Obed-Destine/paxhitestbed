@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php
    $c = $report['counts'];
    $outcomeLabel = ['create' => __('Will be imported'), 'skip' => __('No marks: skipped'), 'error' => __('Must be corrected')];
    $outcomeClass = ['create' => 'badge-success', 'skip' => 'badge-secondary', 'error' => 'badge-danger'];
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-preview">
                    <div class="card-header">
                        <h5>{{ __('Check before importing') }}: {{ $program->title }} &middot; {{ $session->title }} &middot; {{ $semester->title }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('File :file, marks out of :out. Nothing is saved yet.', ['file' => $fileName, 'out' => $outOf]) }}</p>
                        @foreach($report['problems'] as $problem)<div class="alert alert-danger">{{ $problem }}</div>@endforeach
                        @foreach($report['warnings'] as $warning)<div class="alert alert-warning py-2 small">{{ $warning }}</div>@endforeach

                        <div class="row text-center mb-3 preview-counts">
                            <div class="col"><div class="h3 mb-0">{{ $c['create'] }}</div><div class="small text-muted">{{ __('students with results') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['results'] }}</div><div class="small text-muted">{{ __('course results') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['failed'] }}</div><div class="small text-muted">{{ __('below 50 (fails)') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['absent'] }}</div><div class="small text-muted">{{ __('absent') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['skip'] }}</div><div class="small text-muted">{{ __('no marks') }}</div></div>
                            <div class="col"><div class="h3 mb-0 {{ $c['error'] ? 'text-danger' : '' }}">{{ $c['error'] }}</div><div class="small text-muted">{{ __('rows to correct') }}</div></div>
                        </div>

                        @if($report['can_import'])
                            <div class="alert alert-success">{{ __('The sheet is clean. Once imported, the results wait for verification by somebody other than you; students see nothing until then.') }}</div>
                        @elseif($c['error'] > 0)
                            <div class="alert alert-danger">{{ trans_choice(':count row must be corrected before anything can be imported.|:count rows must be corrected before anything can be imported.', $c['error'], ['count' => $c['error']]) }}</div>
                        @endif

                        <div class="d-flex gap-2 mb-3">
                            <a href="{{ route('admin.data-migration.index') }}" class="btn btn-light">{{ __('Back') }}</a>
                            @if($report['can_import'])
                            <form method="post" action="{{ route('admin.data-migration.marks.import') }}" class="d-flex align-items-center gap-2">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <label class="mb-0 small"><input type="checkbox" name="confirm" value="1" required> {{ __('I have checked the preview') }}</label>
                                <button type="submit" class="btn btn-primary">{{ __('Import :n results', ['n' => $c['results']]) }}</button>
                            </form>
                            @endif
                        </div>

                        @if(!empty($report['rows']))
                        <div class="table-responsive">
                            <table class="table table-sm table-hover">
                                <thead>
                                    <tr>
                                        <th>{{ __('Row') }}</th><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th>
                                        @foreach($report['courses'] as $course)<th class="text-center" title="{{ $course['title'] }}">{{ $course['code'] }}</th>@endforeach
                                        <th>{{ __('Outcome') }}</th><th>{{ __('Notes') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                @foreach($report['rows'] as $row)
                                    <tr class="{{ $row['outcome'] === 'error' ? 'table-danger' : '' }}">
                                        <td>{{ $row['line'] }}</td>
                                        <td>{{ $row['matricule'] }}</td>
                                        <td>{{ $row['name'] }}</td>
                                        @foreach($report['courses'] as $course)
                                            @php $m = $row['marks'][$course['id']] ?? null; @endphp
                                            <td class="text-center {{ $m && $m['mark'] < 50 ? 'text-danger' : '' }}">{{ $m ? ($m['absent'] ? 'ABS' : rtrim(rtrim(number_format($m['mark'], 2, '.', ''), '0'), '.')) : '' }}</td>
                                        @endforeach
                                        <td><span class="badge {{ $outcomeClass[$row['outcome']] }}">{{ $outcomeLabel[$row['outcome']] }}</span></td>
                                        <td class="small">
                                            @foreach($row['errors'] as $e)<div class="text-danger">{{ $e }}</div>@endforeach
                                            @foreach($row['notes'] as $n)<div class="text-muted">{{ $n }}</div>@endforeach
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-muted">{{ __('Marks are shown out of 100.') }}</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
