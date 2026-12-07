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
                        @if($batch->sheetLabel())
                            <p class="fw-bold mb-1">{{ $batch->sheetLabel() }} <span class="text-muted fw-normal">&middot; {{ __('marks out of :n', ['n' => $batch->out_of]) }}</span></p>
                        @endif
                        <ul class="mb-3">
                        @if($batch->type === 'marks')
                            <li>{{ __(':r course results for :n students (:f below 50, :a absent)', ['r' => $s['results'] ?? 0, 'n' => $s['students'] ?? 0, 'f' => $s['failed'] ?? 0, 'a' => $s['absent'] ?? 0]) }}</li>
                            <li>
                                @if($batch->isVerified())
                                    {{ __('Verified by :name on :date: the results are on the students\' transcripts.', ['name' => trim(optional($batch->verifier)->first_name . ' ' . optional($batch->verifier)->last_name), 'date' => optional($batch->verified_at)->format('d/m/Y H:i')]) }}
                                @elseif(!$batch->isWithdrawn())
                                    {{ __('Not verified yet: students see none of these results.') }}
                                @endif
                            </li>
                            @foreach(collect($s['history'] ?? [])->where('what', 'reopened') as $h)
                                <li class="text-muted">{{ __('Reopened on :date: ":reason"', ['date' => $h['at'], 'reason' => $h['reason'] ?? '']) }}</li>
                            @endforeach
                        @elseif($batch->type === 'graduations')
                            <li>{{ __(':n graduations recorded; :k already recorded were skipped', ['n' => $s['graduations'] ?? 0, 'k' => $s['skipped'] ?? 0]) }}</li>
                        @else
                            <li>{{ __(':n current students, enrolled in their semester of the current year', ['n' => $s['active'] ?? 0]) }}</li>
                            <li>{{ __(':n graduates', ['n' => $s['graduated'] ?? 0]) }}</li>
                            <li>{{ __(':n students who left', ['n' => $s['left'] ?? 0]) }}</li>
                            <li>{{ __(':n fees raised for this year, :total FCFA in all', ['n' => $s['fees'] ?? 0, 'total' => number_format((float) ($s['fee_total'] ?? 0), 0, '.', ',')]) }}</li>
                            <li>{{ __(':n already here, skipped', ['n' => $s['skipped'] ?? 0]) }}</li>
                            @if(!empty($s['batches_created']))
                                <li>{{ __('Batches created: :list', ['list' => implode(', ', $s['batches_created'])]) }}</li>
                            @endif
                        @endif
                        </ul>

                        @if($batch->type === 'marks' && !$batch->isWithdrawn())
                            @can('data-migration-verify')
                                @if(!$batch->isVerified())
                                    @if((int) $batch->created_by === (int) auth('web')->id())
                                        <div class="alert alert-info small data-migration-verify-note">{{ __('You imported this sheet, so somebody else verifies it.') }}</div>
                                    @else
                                        <form method="post" action="{{ route('admin.data-migration.verify', $batch->id) }}" class="border rounded p-3 mb-3 data-migration-verify">
                                            @csrf
                                            <div class="fw-bold mb-1">{{ __('Verify this sheet') }}</div>
                                            <p class="small text-muted mb-2">{{ __('Compare the marks below with the school\'s records. Verifying puts them on the students\' transcripts and locks the sheet.') }}</p>
                                            <button type="submit" class="btn btn-success">{{ __('Verify') }}</button>
                                        </form>
                                    @endif
                                @else
                                    <form method="post" action="{{ route('admin.data-migration.reopen', $batch->id) }}" class="border rounded p-3 mb-3 data-migration-reopen">
                                        @csrf
                                        <div class="fw-bold mb-1">{{ __('Reopen for correction') }}</div>
                                        <p class="small text-muted mb-2">{{ __('Hides these results from students until the sheet is verified again. The reason is kept.') }}</p>
                                        <div class="input-group">
                                            <input type="text" name="reason" class="form-control" maxlength="500" placeholder="{{ __('Why, e.g. NUS111 mark of one student mistyped') }}" required>
                                            <button type="submit" class="btn btn-outline-warning">{{ __('Reopen') }}</button>
                                        </div>
                                    </form>
                                @endif
                            @endcan
                        @endif

                        @if($activationOptions)
                            @can('data-migration-activate')
                            <div class="border rounded p-3 mb-3 data-migration-logins">
                                <div class="fw-bold mb-1">{{ __('Switch logins on') }}</div>
                                <p class="small text-muted mb-2">{{ __(':w of :t students from this upload have no login yet. Choose a group: each student gets a temporary password on a printed slip and chooses their own at first sign-in. Students sign in with their matricule, or their email if they have one.', ['w' => $activationOptions['waiting'], 't' => $activationOptions['total']]) }}</p>
                                @if($activationOptions['waiting'] > 0)
                                <form method="get" action="{{ route('admin.data-migration.activate.preview', $batch->id) }}" class="row g-2 align-items-end">
                                    <div class="col-md-4">
                                        <label class="form-label small mb-1">{{ __('Who') }}</label>
                                        <div>
                                            @foreach(\App\Services\Migration\LoginActivation::STATUSES as $code => $label)
                                                <label class="me-3 small"><input type="checkbox" name="status[]" value="{{ $code }}" {{ $code == '1' ? 'checked' : '' }}> {{ __($label) }}</label>
                                            @endforeach
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small mb-1" for="act-program">{{ __('Programme') }}</label>
                                        <select name="program_id" id="act-program" class="form-control form-control-sm">
                                            <option value="">{{ __('All') }}</option>
                                            @foreach($activationOptions['programs'] as $id => $t)<option value="{{ $id }}">{{ $t }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small mb-1" for="act-intake">{{ __('Intake') }}</label>
                                        <select name="intake_id" id="act-intake" class="form-control form-control-sm">
                                            <option value="">{{ __('All') }}</option>
                                            @foreach($activationOptions['intakes'] as $id => $t)<option value="{{ $id }}">{{ $t }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-2"><button type="submit" class="btn btn-primary btn-sm w-100">{{ __('See who') }}</button></div>
                                </form>
                                @endif
                                @if($activations->isNotEmpty())
                                    <div class="small mt-3">
                                        <div class="fw-bold">{{ __('Groups switched on') }}</div>
                                        @foreach($activations as $a)
                                            <div><a href="{{ route('admin.data-migration.activation', $a->id) }}">#{{ $a->id }} &middot; {{ $a->groupLabel() }}</a> &middot; {{ trans_choice(':count student|:count students', $a->students, ['count' => $a->students]) }} &middot; {{ $a->created_at->format('d/m/Y H:i') }}</div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            @endcan
                        @endif

                        @if(!$batch->isWithdrawn())
                            @can('data-migration-import')
                                @if($blockers === [])
                                <form method="post" action="{{ route('admin.data-migration.withdraw', $batch->id) }}" class="border rounded p-3 mb-3 data-migration-withdraw">
                                    @csrf
                                    <div class="fw-bold mb-1">{{ __('Withdraw this upload') }}</div>
                                    <p class="small text-muted mb-2">{{ $batch->type === 'students' ? __('Removes every student, enrolment and fee this upload created. Possible only while none of them has a login, a payment or a result.') : __('Removes everything this upload created. Possible until it is verified.') }}</p>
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

                        @if($sheet->isNotEmpty())
                        @php $codes = $sheet->flatMap(fn ($e) => $e->subjectMarks->map(fn ($m) => optional($m->subject)->code))->filter()->unique()->sort()->values(); @endphp
                        <div class="table-responsive">
                            <table class="table table-sm table-striped data-migration-sheet">
                                <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th>@foreach($codes as $code)<th class="text-center">{{ $code }}</th>@endforeach</tr></thead>
                                <tbody>
                                @foreach($sheet->sortBy(fn ($e) => optional($e->student)->last_name) as $enrol)
                                    @php $byCode = $enrol->subjectMarks->keyBy(fn ($m) => optional($m->subject)->code); @endphp
                                    <tr>
                                        <td>{{ $enrol->matricule }}</td>
                                        <td>{{ optional($enrol->student)->last_name }} {{ optional($enrol->student)->first_name }}</td>
                                        @foreach($codes as $code)
                                            @php $m = $byCode[$code] ?? null; @endphp
                                            <td class="text-center {{ $m && $m->total_marks < 50 ? 'text-danger' : '' }}">{{ $m ? rtrim(rtrim(number_format((float) $m->total_marks, 2, '.', ''), '0'), '.') : '' }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        @endif

                        @if($graduations->isNotEmpty())
                        <div class="table-responsive">
                            <table class="table table-sm table-striped">
                                <thead><tr><th>{{ __('Matricule') }}</th><th>{{ __('Name') }}</th><th>{{ __('Programme') }}</th><th>{{ __('Year') }}</th><th>{{ __('CGPA printed') }}</th><th>{{ __('CGPA computed') }}</th><th>{{ __('Class') }}</th><th>{{ __('Certificate') }}</th></tr></thead>
                                <tbody>
                                @foreach($graduations as $g)
                                    <tr>
                                        <td>{{ $g->matricule }}</td><td>{{ optional($g->student)->last_name }} {{ optional($g->student)->first_name }}</td><td>{{ optional($g->program)->title }}</td>
                                        <td>{{ $g->graduation_year }}</td><td>{{ $g->cgpa_printed }}</td><td>{{ $g->cgpa_computed }}</td><td>{{ $g->class_of_degree }}</td><td>{{ $g->certificate_number }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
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
