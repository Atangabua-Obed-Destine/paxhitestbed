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
                            <li>{{ __("Before go-live, reconcile: set the system's counts and GPAs beside the school's own, compare sample transcripts, and sign off.") }} <a href="{{ route('admin.data-migration.reconciliation') }}">{{ __('Open the reconciliation') }}</a></li>
                            <li>{{ __("At go-live, switch the students' logins on a group at a time (from a Students upload) and hand out the printed password slips.") }}</li>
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

            <div class="col-lg-6">
                <div class="card data-migration-marks">
                    <div class="card-header">
                        <h5>{{ __('3. Mark sheets (results)') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('One sheet per programme, past year and semester (resit semesters too). The template lists the students of that intake and one column per course. Results stay hidden from students until somebody other than the uploader verifies the sheet.') }}</p>
                        <form method="get" action="{{ route('admin.data-migration.marks.template') }}" class="row g-2 mb-2" id="marks-template-form">
                            <div class="col-md-4">
                                <label class="form-label small" for="marks_program">{{ __('Programme') }}</label>
                                <select class="form-control" id="marks_program" name="program" required>
                                    @foreach($programmes as $p)<option value="{{ $p->id }}">{{ $p->title }}</option>@endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small" for="marks_session">{{ __('Past year') }}</label>
                                <select class="form-control" id="marks_session" name="session" required>
                                    @foreach($years as $y)<option value="{{ $y->id }}">{{ $y->title }}</option>@endforeach
                                </select>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small" for="marks_semester">{{ __('Semester') }}</label>
                                <select class="form-control" id="marks_semester" name="semester" required>
                                    @foreach($semesters as $sem)<option value="{{ $sem->id }}">{{ $sem->title }}{{ $sem->is_resit ? ' (' . __('resit') . ')' : '' }}</option>@endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-outline-primary" @if($years->isEmpty()) disabled @endif><i class="fas fa-file-excel"></i> {{ __('Download this mark sheet') }}</button>
                            </div>
                        </form>
                        @can('data-migration-import')
                        <form method="post" action="{{ route('admin.data-migration.marks.upload') }}" enctype="multipart/form-data" id="marks-upload-form">
                            @csrf
                            <input type="hidden" name="program"><input type="hidden" name="session"><input type="hidden" name="semester">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label small" for="marks_out_of">{{ __('Marks out of') }}</label>
                                    <select class="form-control" id="marks_out_of" name="out_of"><option value="100">100</option><option value="20">20</option></select>
                                </div>
                                <div class="col-md-9">
                                    <label class="form-label small" for="marks_file">{{ __('Filled-in sheet, for the programme, year and semester above') }}</label>
                                    <div class="input-group">
                                        <input type="file" class="form-control" id="marks_file" name="file" accept=".xlsx,.xls,.csv" required>
                                        <button type="submit" class="btn btn-primary">{{ __('Check the sheet') }}</button>
                                    </div>
                                </div>
                            </div>
                        </form>
                        @endcan
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card data-migration-graduations">
                    <div class="card-header">
                        <h5>{{ __('4. Graduations') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="small text-muted">{{ __('One row per graduation: year, CGPA as printed, class of degree, certificate number. Import the mark sheets first, so the system can compare the printed CGPA with the one it computes.') }}</p>
                        <a href="{{ route('admin.data-migration.graduations.template') }}" class="btn btn-outline-primary mb-3"><i class="fas fa-file-excel"></i> {{ __('Download the Graduations template') }}</a>
                        @can('data-migration-import')
                        <form method="post" action="{{ route('admin.data-migration.graduations.upload') }}" enctype="multipart/form-data">
                            @csrf
                            <div class="input-group">
                                <input type="file" class="form-control" id="graduations_file" name="file" accept=".xlsx,.xls,.csv" required>
                                <button type="submit" class="btn btn-primary">{{ __('Check the file') }}</button>
                            </div>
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
                                        <td>{{ $batch->typeLabel() }}@if($batch->sheetLabel())<div class="small text-muted">{{ $batch->sheetLabel() }}</div>@endif</td>
                                        <td>{{ $batch->file_name }}</td>
                                        <td>{{ optional($batch->creator)->first_name }} {{ optional($batch->creator)->last_name }}</td>
                                        <td>{{ $batch->created_at->format('d/m/Y H:i') }}</td>
                                        <td>
                                            @if($batch->type === 'marks'){{ __(':r results, :n students', ['r' => $s['results'] ?? 0, 'n' => $s['students'] ?? 0]) }}
                                            @elseif($batch->type === 'graduations'){{ __(':n graduations', ['n' => $s['graduations'] ?? 0]) }}
                                            @else{{ __(':n students', ['n' => ($s['active'] ?? 0) + ($s['graduated'] ?? 0) + ($s['left'] ?? 0)]) }}@endif
                                        </td>
                                        <td>
                                            @if($batch->isWithdrawn())
                                                <span class="badge badge-secondary">{{ __('Withdrawn') }}</span>
                                            @elseif($batch->isVerified())
                                                <span class="badge badge-success">{{ __('Verified') }}</span>
                                            @elseif($batch->type === 'marks')
                                                <span class="badge badge-warning">{{ __('Awaiting verification') }}</span>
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

            @if($activations->isNotEmpty())
            <div class="col-sm-12">
                <div class="card data-migration-activations">
                    <div class="card-header">
                        <h5>{{ __('Logins switched on') }}</h5>
                    </div>
                    <div class="card-block">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover">
                                <thead><tr><th>#</th><th>{{ __('Group') }}</th><th>{{ __('Upload') }}</th><th>{{ __('By') }}</th><th>{{ __('When') }}</th><th>{{ __('Students') }}</th><th>{{ __('Signed in') }}</th></tr></thead>
                                <tbody>
                                @foreach($activations as $a)
                                    <tr>
                                        <td>@can('data-migration-activate')<a href="{{ route('admin.data-migration.activation', $a->id) }}">#{{ $a->id }}</a>@else #{{ $a->id }} @endcan</td>
                                        <td>{{ $a->groupLabel() }}</td>
                                        <td><a href="{{ route('admin.data-migration.batch', $a->migration_batch_id) }}">#{{ $a->migration_batch_id }}</a></td>
                                        <td>{{ optional($a->creator)->first_name }} {{ optional($a->creator)->last_name }}</td>
                                        <td>{{ $a->created_at->format('d/m/Y H:i') }}</td>
                                        <td>{{ $a->students }}</td>
                                        <td>{{ $a->signed_in }} / {{ $a->students }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    // The upload uses the programme, year and semester chosen for the template.
    (function () {
        var form = document.getElementById('marks-upload-form');
        if (!form) return;
        form.addEventListener('submit', function () {
            ['program', 'session', 'semester'].forEach(function (name) {
                form.querySelector('input[name="' + name + '"]').value = document.getElementById('marks_' + name).value;
            });
        });
    })();
</script>
@endpush
