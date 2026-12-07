@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php
    $c = $report['counts'];
    $outcomeLabel = ['create' => __('Will be created'), 'skip' => __('Already here: skipped'), 'error' => __('Must be corrected')];
    $outcomeClass = ['create' => 'badge-success', 'skip' => 'badge-secondary', 'error' => 'badge-danger'];
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-preview">
                    <div class="card-header">
                        <h5>{{ __('Check before importing') }}: {{ $fileName }}</h5>
                    </div>
                    <div class="card-block">
                        @foreach($report['problems'] as $problem)
                            <div class="alert alert-danger">{{ $problem }}</div>
                        @endforeach

                        @if(!empty($c))
                        <div class="row text-center mb-3 preview-counts">
                            <div class="col"><div class="h3 mb-0">{{ $c['create'] }}</div><div class="small text-muted">{{ __('new students') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['active'] }}</div><div class="small text-muted">{{ __('of them current') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['graduated'] }}</div><div class="small text-muted">{{ __('graduated') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['left'] }}</div><div class="small text-muted">{{ __('left') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['skip'] }}</div><div class="small text-muted">{{ __('already here') }}</div></div>
                            <div class="col"><div class="h3 mb-0 {{ $c['error'] ? 'text-danger' : '' }}">{{ $c['error'] }}</div><div class="small text-muted">{{ __('rows to correct') }}</div></div>
                        </div>

                        @if($c['error'] > 0)
                            <div class="alert alert-danger">{{ trans_choice(':count row must be corrected before anything can be imported. Correct the file and upload it again.|:count rows must be corrected before anything can be imported. Correct the file and upload it again.', $c['error'], ['count' => $c['error']]) }}</div>
                        @elseif($report['can_import'])
                            <div class="alert alert-success">{{ __('The file is clean. Current students are enrolled in their semester of the current year, and this year\'s fees are raised for them by the normal rules. Nobody gets a login yet.') }}</div>
                        @endif
                        @endif

                        <div class="d-flex gap-2 mb-3">
                            <a href="{{ route('admin.data-migration.index') }}" class="btn btn-light">{{ __('Back') }}</a>
                            @if($report['can_import'])
                            <form method="post" action="{{ route('admin.data-migration.import') }}" class="d-flex align-items-center gap-2">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <label class="mb-0 small"><input type="checkbox" name="confirm" value="1" required> {{ __('I have checked the preview') }}</label>
                                <button type="submit" class="btn btn-primary">{{ __('Import :n students', ['n' => $c['create']]) }}</button>
                            </form>
                            @endif
                        </div>

                        @if(!empty($report['rows']))
                        <div class="table-responsive">
                            <table class="table table-sm table-hover">
                                <thead>
                                    <tr><th>{{ __('Row') }}</th><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Status') }}</th><th>{{ __('Outcome') }}</th><th>{{ __('Notes') }}</th></tr>
                                </thead>
                                <tbody>
                                @foreach($report['rows'] as $row)
                                    @php $d = $row['data']; @endphp
                                    <tr class="{{ $row['outcome'] === 'error' ? 'table-danger' : '' }}">
                                        <td>{{ $row['line'] }}</td>
                                        <td>{{ $d['matricule'] }}</td>
                                        <td>{{ $d['surname'] }} {{ $d['first_names'] }}</td>
                                        <td>{{ $d['program'] }}</td>
                                        <td>{{ $d['status'] }}@if($d['semester']) &middot; {{ $d['semester'] }}@endif</td>
                                        <td><span class="badge {{ $outcomeClass[$row['outcome']] }}">{{ $outcomeLabel[$row['outcome']] }}</span></td>
                                        <td class="small">
                                            @foreach($row['errors'] as $e)<div class="text-danger">{{ $e }}</div>@endforeach
                                            @foreach($row['warnings'] as $w)<div class="text-warning">{{ $w }}</div>@endforeach
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
