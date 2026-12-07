@extends('admin.layouts.master')
@section('title', $title)
@section('content')
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-activate-preview">
                    <div class="card-header">
                        <h5>{{ __('Switch logins on') }}: {{ __('Upload #:id', ['id' => $batch->id]) }} &middot; {{ $group }}</h5>
                    </div>
                    <div class="card-block">
                        @if($students->isEmpty())
                            <div class="alert alert-secondary">{{ __('Nobody in this group is waiting for a login.') }}</div>
                        @else
                            @php $noEmail = $students->filter(fn ($s) => empty($s->email))->count(); @endphp
                            <p class="mb-2">{{ trans_choice(':count student will be able to sign in. Nothing has changed yet.|:count students will be able to sign in. Nothing has changed yet.', $students->count(), ['count' => $students->count()]) }}</p>
                            <ul class="small mb-3">
                                <li>{{ __('Each gets a temporary password, printed on a slip on the next page.') }}</li>
                                <li>{{ __('They sign in with the matricule on the slip (or their email) and must choose their own password straight away.') }}</li>
                                <li>{{ trans_choice(':count of them has no email address: they can add one when they choose their password.|:count of them have no email address: they can add one when they choose their password.', $noEmail, ['count' => $noEmail]) }}</li>
                                <li>{{ __('After this, the upload can no longer be withdrawn.') }}</li>
                            </ul>

                            <div class="table-responsive mb-3">
                                <table class="table table-sm table-striped">
                                    <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Status') }}</th><th>{{ __('Email') }}</th></tr></thead>
                                    <tbody>
                                    @foreach($students as $s)
                                        <tr>
                                            <td>{{ $s->student_id }}</td>
                                            <td>{{ $s->last_name }} {{ $s->first_name }}</td>
                                            <td>{{ optional($s->program)->title }}</td>
                                            <td>{{ __(\App\Services\Migration\LoginActivation::STATUSES[(string) $s->status] ?? '') }}</td>
                                            <td>{{ $s->email ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <form method="post" action="{{ route('admin.data-migration.activate', $batch->id) }}" class="border rounded p-3 data-migration-activate">
                                @csrf
                                @foreach((array) ($filters['status'] ?? []) as $st)<input type="hidden" name="status[]" value="{{ $st }}">@endforeach
                                <input type="hidden" name="program_id" value="{{ $filters['program_id'] ?? '' }}">
                                <input type="hidden" name="intake_id" value="{{ $filters['intake_id'] ?? '' }}">
                                <input type="hidden" name="expected" value="{{ $students->count() }}">
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="email" value="1" id="act-email">
                                    <label class="form-check-label" for="act-email">{{ __('Also email the password to the students who have an email address') }}</label>
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="confirm" value="1" id="act-confirm" required>
                                    <label class="form-check-label" for="act-confirm">{{ trans_choice('Switch on the login of this student|Switch on the logins of these :count students', $students->count(), ['count' => $students->count()]) }}</label>
                                </div>
                                <button type="submit" class="btn btn-success">{{ __('Switch logins on') }}</button>
                                <a href="{{ route('admin.data-migration.batch', $batch->id) }}" class="btn btn-light">{{ __('Cancel') }}</a>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
