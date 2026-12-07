@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@php
    $waiting = $students->where('must_change_password', true);
    $printed = (int) request('printed');
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card data-migration-activation">
                    <div class="card-header">
                        <h5>{{ __('Logins switched on #:id', ['id' => $activation->id]) }}: {{ $activation->groupLabel() }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="mb-2">
                            {{ __('Switched on by :name on :date, from upload #:batch.', ['name' => trim(optional($activation->creator)->first_name . ' ' . optional($activation->creator)->last_name), 'date' => $activation->created_at->format('d/m/Y H:i'), 'batch' => $activation->migration_batch_id]) }}
                        </p>
                        <ul class="mb-3">
                            <li>{{ trans_choice(':count student in this group|:count students in this group', $students->count(), ['count' => $students->count()]) }}</li>
                            <li>{{ trans_choice(':count has signed in and chosen their own password|:count have signed in and chosen their own password', $students->count() - $waiting->count(), ['count' => $students->count() - $waiting->count()]) }}</li>
                            <li>{{ __(':n still to sign in: their slips are valid', ['n' => $waiting->count()]) }}</li>
                            @if($activation->emailed)
                                <li>{{ trans_choice(':count was also sent their password by email|:count were also sent their password by email', $activation->emailed, ['count' => $activation->emailed]) }}</li>
                            @endif
                        </ul>

                        @if($printed && $students->firstWhere('id', $printed))
                            <div class="alert alert-success data-migration-reissued">
                                {{ __('New password ready for :name.', ['name' => optional($students->firstWhere('id', $printed))->first_name]) }}
                                <a href="{{ route('admin.data-migration.slips', ['activation' => $activation->id, 'student' => $printed]) }}" target="_blank" class="btn btn-sm btn-success ms-2">{{ __('Print the slip') }}</a>
                            </div>
                        @endif

                        @if($waiting->isNotEmpty())
                            <a href="{{ route('admin.data-migration.slips', $activation->id) }}" target="_blank" class="btn btn-primary mb-3">{{ trans_choice('Print :count slip|Print :count slips', $waiting->count(), ['count' => $waiting->count()]) }}</a>
                        @endif

                        <div class="table-responsive">
                            <table class="table table-sm table-striped data-migration-activation-list">
                                <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Email') }}</th><th>{{ __('Signed in') }}</th><th></th></tr></thead>
                                <tbody>
                                @foreach($students as $s)
                                    <tr>
                                        <td><a href="{{ route('admin.student.show', $s->id) }}">{{ $s->student_id }}</a></td>
                                        <td>{{ $s->last_name }} {{ $s->first_name }}</td>
                                        <td>{{ optional($s->program)->title }}</td>
                                        <td>{{ $s->email ?: '—' }}</td>
                                        <td>
                                            @if($s->must_change_password)
                                                <span class="badge badge-warning">{{ __('Not yet') }}</span>
                                            @else
                                                <span class="badge badge-success">{{ __('Yes, own password') }}</span>
                                            @endif
                                        </td>
                                        <td class="text-nowrap">
                                            @if($s->must_change_password)
                                                <a href="{{ route('admin.data-migration.slips', ['activation' => $activation->id, 'student' => $s->id]) }}" target="_blank" class="btn btn-sm btn-light">{{ __('Slip') }}</a>
                                            @endif
                                            <form method="post" action="{{ route('admin.data-migration.reissue', [$activation->id, $s->id]) }}" class="d-inline" onsubmit="return confirm({{ \Illuminate\Support\Js::from(__('Give :name a new temporary password? The current password stops working.', ['name' => $s->first_name])) }})">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('New password') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>

                        @foreach(collect($activation->history ?? [])->where('what', 'reissued') as $h)
                            <div class="small text-muted">{{ __('New password given to :name on :date', ['name' => optional($students->firstWhere('id', $h['student_id']))->student_id, 'date' => $h['at']]) }}</div>
                        @endforeach

                        <a href="{{ route('admin.data-migration.batch', $activation->migration_batch_id) }}" class="btn btn-light mt-3">{{ __('Back to the upload') }}</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
