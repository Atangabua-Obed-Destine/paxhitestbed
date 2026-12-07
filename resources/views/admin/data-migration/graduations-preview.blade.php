@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php
    $c = $report['counts'];
    $outcomeLabel = ['create' => __('Will be imported'), 'skip' => __('Already recorded: skipped'), 'error' => __('Must be corrected')];
    $outcomeClass = ['create' => 'badge-success', 'skip' => 'badge-secondary', 'error' => 'badge-danger'];
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-preview">
                    <div class="card-header"><h5>{{ __('Check before importing') }}: {{ $fileName }}</h5></div>
                    <div class="card-block">
                        @foreach($report['problems'] as $problem)<div class="alert alert-danger">{{ $problem }}</div>@endforeach
                        @if(!empty($c))
                        <div class="row text-center mb-3 preview-counts">
                            <div class="col"><div class="h3 mb-0">{{ $c['create'] }}</div><div class="small text-muted">{{ __('graduations') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['skip'] }}</div><div class="small text-muted">{{ __('already recorded') }}</div></div>
                            <div class="col"><div class="h3 mb-0">{{ $c['warnings'] }}</div><div class="small text-muted">{{ __('to look at') }}</div></div>
                            <div class="col"><div class="h3 mb-0 {{ $c['error'] ? 'text-danger' : '' }}">{{ $c['error'] }}</div><div class="small text-muted">{{ __('rows to correct') }}</div></div>
                        </div>
                        @endif
                        <div class="d-flex gap-2 mb-3">
                            <a href="{{ route('admin.data-migration.index') }}" class="btn btn-light">{{ __('Back') }}</a>
                            @if($report['can_import'])
                            <form method="post" action="{{ route('admin.data-migration.graduations.import') }}" class="d-flex align-items-center gap-2">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <label class="mb-0 small"><input type="checkbox" name="confirm" value="1" required> {{ __('I have checked the preview') }}</label>
                                <button type="submit" class="btn btn-primary">{{ __('Import :n graduations', ['n' => $c['create']]) }}</button>
                            </form>
                            @endif
                        </div>
                        @if(!empty($report['rows']))
                        <div class="table-responsive">
                            <table class="table table-sm table-hover">
                                <thead><tr><th>{{ __('Row') }}</th><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Year') }}</th><th>{{ __('CGPA printed') }}</th><th>{{ __('CGPA computed') }}</th><th>{{ __('Certificate') }}</th><th>{{ __('Outcome') }}</th><th>{{ __('Notes') }}</th></tr></thead>
                                <tbody>
                                @foreach($report['rows'] as $row)
                                    <tr class="{{ $row['outcome'] === 'error' ? 'table-danger' : '' }}">
                                        <td>{{ $row['line'] }}</td><td>{{ $row['matricule'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['program'] }}</td><td>{{ $row['year'] }}</td>
                                        <td>{{ $row['cgpa'] !== null ? number_format($row['cgpa'], 2) : '' }}</td>
                                        <td>{{ $row['computed'] !== null ? number_format($row['computed'], 2) : '' }}</td>
                                        <td>{{ $row['certificate'] }}</td>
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
