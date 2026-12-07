@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php $s = $batch->summary ?? []; @endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-batch">
                    <div class="card-header">
                        <h5>{{ __('Upload #:id', ['id' => $batch->id]) }}: {{ $batch->typeLabel() }} &middot; {{ $batch->file_name }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="mb-2">
                            {{ __('Imported by :name on :date.', ['name' => trim(optional($batch->creator)->first_name . ' ' . optional($batch->creator)->last_name), 'date' => $batch->created_at->format('d/m/Y H:i')]) }}
                            @if($batch->isWithdrawn())
                                <span class="badge badge-secondary">{{ __('Withdrawn') }}</span>
                                {{ __('on :date by :name: ":reason"', ['date' => optional($batch->withdrawn_at)->format('d/m/Y H:i'), 'name' => trim(optional($batch->withdrawer)->first_name . ' ' . optional($batch->withdrawer)->last_name), 'reason' => $batch->withdraw_reason]) }}
                            @endif
                        </p>
                        <ul class="mb-3">
                            <li>{{ __(':n current students, enrolled in their semester of the current year', ['n' => $s['active'] ?? 0]) }}</li>
                            <li>{{ __(':n graduates', ['n' => $s['graduated'] ?? 0]) }}</li>
                            <li>{{ __(':n students who left', ['n' => $s['left'] ?? 0]) }}</li>
                            <li>{{ __(':n fees raised for this year, :total FCFA in all', ['n' => $s['fees'] ?? 0, 'total' => number_format((float) ($s['fee_total'] ?? 0), 0, '.', ',')]) }}</li>
                            <li>{{ __(':n already here, skipped', ['n' => $s['skipped'] ?? 0]) }}</li>
                            @if(!empty($s['batches_created']))
                                <li>{{ __('Batches created: :list', ['list' => implode(', ', $s['batches_created'])]) }}</li>
                            @endif
                        </ul>

                        @if(!$batch->isWithdrawn())
                            @can('data-migration-import')
                                @if($blockers === [])
                                <form method="post" action="{{ route('admin.data-migration.withdraw', $batch->id) }}" class="border rounded p-3 mb-3 data-migration-withdraw">
                                    @csrf
                                    <div class="fw-bold mb-1">{{ __('Withdraw this upload') }}</div>
                                    <p class="small text-muted mb-2">{{ __('Removes every student, enrolment and fee this upload created. Possible only while none of them has a login, a payment or a result.') }}</p>
                                    <div class="input-group">
                                        <input type="text" name="reason" class="form-control" maxlength="500" placeholder="{{ __('Why, e.g. wrong intake year in the file') }}" required>
                                        <button type="submit" class="btn btn-outline-danger">{{ __('Withdraw') }}</button>
                                    </div>
                                </form>
                                @else
                                <div class="alert alert-secondary small">
                                    <div class="fw-bold">{{ __('This upload can no longer be withdrawn:') }}</div>
                                    @foreach($blockers as $b)<div>{{ $b }}</div>@endforeach
                                </div>
                                @endif
                            @endcan
                        @endif

                        @if($students->isNotEmpty())
                        <div class="table-responsive">
                            <table class="table table-sm table-striped">
                                <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Status') }}</th><th>{{ __('Now in') }}</th></tr></thead>
                                <tbody>
                                @foreach($students as $student)
                                    <tr>
                                        <td><a href="{{ route('admin.student.show', $student->id) }}">{{ $student->student_id }}</a></td>
                                        <td>{{ $student->last_name }} {{ $student->first_name }}</td>
                                        <td>{{ optional($student->program)->title }}</td>
                                        <td>{{ ['0' => __('Left'), '1' => __('Current'), '2' => __('Graduated'), '3' => __('Transferred out')][(string) $student->status] ?? $student->status }}</td>
                                        <td>{{ optional(optional($student->currentEnroll)->semester)->title }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        @endif

                        <a href="{{ route('admin.data-migration.index') }}" class="btn btn-light">{{ __('Back to Data migration') }}</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
