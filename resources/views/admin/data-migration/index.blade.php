@extends('admin.layouts.master')
@section('title', $title)
@section('content')
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ __('Data migration') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="mb-2">{{ __('Brings a school\'s existing students into the system: current students, graduates and students who left, with their past years and results.') }}</p>
                        <ol class="mb-0 small text-muted">
                            <li>{{ __('Set up the past academic years the school\'s records cover.') }}</li>
                            <li>{{ __('Download the Students template, fill it in, and upload it. You see a preview first; nothing is saved until you confirm.') }}</li>
                            <li>{{ __('Mark sheets for each programme, year and semester come next (results), then graduations.') }}</li>
                        </ol>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card data-migration-years">
                    <div class="card-header">
                        <h5>{{ __('1. Past academic years') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('A recorded year holds the enrolments and results copied in from the school\'s records. It never becomes the current year, opens no applications or registration, and no fees are raised on it. Set up as many as you need, as far back as you want.') }}</p>
                        @if($years->isEmpty())
                            <p class="text-muted">{{ __('No recorded years yet.') }}</p>
                        @else
                            <table class="table table-sm">
                                <thead><tr><th>{{ __('Year') }}</th><th>{{ __('From') }}</th><th>{{ __('To') }}</th><th class="text-end">{{ __('Enrolments') }}</th></tr></thead>
                                <tbody>
                                @foreach($years as $year)
                                    <tr>
                                        <td>{{ $year->title }} <span class="badge badge-secondary">{{ __('Recorded') }}</span></td>
                                        <td>{{ \Illuminate\Support\Carbon::parse($year->start_date)->format('d/m/Y') }}</td>
                                        <td>{{ \Illuminate\Support\Carbon::parse($year->end_date)->format('d/m/Y') }}</td>
                                        <td class="text-end">{{ $year->enrolments_count }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        @endif

                        @can('data-migration-import')
                        <form method="post" action="{{ route('admin.data-migration.years.store') }}" class="row g-2 align-items-end">
                            @csrf
                            <div class="col-md-4">
                                <label class="form-label small" for="year_title">{{ __('Year') }}</label>
                                <input type="text" class="form-control" id="year_title" name="title" value="{{ old('title') }}" placeholder="2023/2024" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small" for="year_start">{{ __('Starts') }}</label>
                                <input type="date" class="form-control" id="year_start" name="start_date" value="{{ old('start_date') }}" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small" for="year_end">{{ __('Ends') }}</label>
                                <input type="date" class="form-control" id="year_end" name="end_date" value="{{ old('end_date') }}" required>
                            </div>
                            <div class="col-md-2">
                                <button type="submit" class="btn btn-primary w-100">{{ __('Add') }}</button>
                            </div>
                        </form>
                        @endcan
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card data-migration-students">
                    <div class="card-header">
                        <h5>{{ __('2. Students') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('One row per student. The template is made from this school\'s own programmes and semesters, with a Read me sheet that explains every column.') }}</p>
                        <a href="{{ route('admin.data-migration.template') }}" class="btn btn-outline-primary mb-3"><i class="fas fa-file-excel"></i> {{ __('Download the Students template') }}</a>

                        @can('data-migration-import')
                        <form method="post" action="{{ route('admin.data-migration.upload') }}" enctype="multipart/form-data">
                            @csrf
                            <label class="form-label small" for="migration_file">{{ __('Filled-in file (Excel or CSV)') }}</label>
                            <div class="input-group">
                                <input type="file" class="form-control" id="migration_file" name="file" accept=".xlsx,.xls,.csv" required>
                                <button type="submit" class="btn btn-primary">{{ __('Check the file') }}</button>
                            </div>
                            @error('file')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            <div class="form-text">{{ __('Nothing is saved at this step: you get a preview of every row.') }}</div>
                        </form>
                        @endcan
                    </div>
                </div>
            </div>

            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ __('Uploads') }}</h5>
                    </div>
                    <div class="card-block">
                        @if($batches->isEmpty())
                            <p class="text-muted mb-0">{{ __('Nothing has been imported yet.') }}</p>
                        @else
                        <div class="table-responsive">
                            <table class="table table-striped table-hover">
                                <thead>
                                    <tr><th>#</th><th>{{ __('What') }}</th><th>{{ __('File') }}</th><th>{{ __('By') }}</th><th>{{ __('When') }}</th><th>{{ __('Created') }}</th><th>{{ __('Status') }}</th></tr>
                                </thead>
                                <tbody>
                                @foreach($batches as $batch)
                                    @php $s = $batch->summary ?? []; @endphp
                                    <tr>
                                        <td><a href="{{ route('admin.data-migration.batch', $batch->id) }}">#{{ $batch->id }}</a></td>
                                        <td>{{ $batch->typeLabel() }}</td>
                                        <td>{{ $batch->file_name }}</td>
                                        <td>{{ optional($batch->creator)->first_name }} {{ optional($batch->creator)->last_name }}</td>
                                        <td>{{ $batch->created_at->format('d/m/Y H:i') }}</td>
                                        <td>{{ __(':n students', ['n' => ($s['active'] ?? 0) + ($s['graduated'] ?? 0) + ($s['left'] ?? 0)]) }}</td>
                                        <td>
                                            @if($batch->isWithdrawn())
                                                <span class="badge badge-secondary">{{ __('Withdrawn') }}</span>
                                            @else
                                                <span class="badge badge-success">{{ __('Imported') }}</span>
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
            </div>
        </div>
    </div>
</div>
@endsection
