@extends('admin.layouts.master')
@section('title', $title)
@section('content')

@php
    $student = $context['student'];
    $enrolment = $context['enrolment'];
    $existing = $context['existing'];
    $preview = session('transferPreview');
    $oldCredits = old('credits');
@endphp

<style>
    .tc-table td, .tc-table th { vertical-align: middle; }
    .tc-table .form-control { min-width: 90px; }
    .tc-table tr.tc-owed .tc-source { opacity: .35; pointer-events: none; }
    .tc-semester th { background: #f1f4f9; font-weight: 600; }
    .tc-hundred { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .tc-preview { border-left: 4px solid #2e7d32; background: #f3faf3; padding: 14px 18px; margin-bottom: 16px; }
    .tc-preview ul { margin: 6px 0 0; }
</style>

<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ __('Credit evaluation') }}: {{ $student->first_name ?? '' }} {{ $student->last_name ?? '' }}
                            <small class="text-muted">({{ $enrolment->matricule ?? $student->student_id ?? '' }})</small></h5>
                    </div>
                    <div class="card-block">
                        <a href="{{ route($route.'.index') }}" class="btn btn-primary"><i class="fas fa-arrow-left"></i> {{ __('btn_back') }}</a>
                        @if($student)
                        <a href="{{ route('admin.student.show', $student->id) }}" class="btn btn-info"><i class="fas fa-user"></i> {{ __('Student record') }}</a>
                        @endif
                    </div>

                    <form class="needs-validation" novalidate action="{{ route($route.'.update', $row->id) }}" method="post" id="tc-form">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="confirm" id="tc-confirm" value="0">

                    <div class="card-block">
                        @if($errors->any())
                        <div class="alert alert-danger">
                            <strong>{{ __('Nothing was saved. Please correct:') }}</strong>
                            <ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                        </div>
                        @endif

                        @if($preview)
                        <div class="tc-preview">
                            <strong>{{ __('Check before saving') }}</strong>
                            <ul>
                                <li>{{ __(':n courses credited from the previous school (:c credits)', ['n' => $preview['credited'], 'c' => rtrim(rtrim(number_format($preview['credited_credits'], 1), '0'), '.')]) }}
                                    @if($preview['gpa'] !== null) &middot; {{ __('GPA of the credited courses') }}: <strong>{{ number_format($preview['gpa'], 2) }}</strong>@endif</li>
                                <li>{{ __(':n courses owed: the student takes them here, like carry-overs (:c credits)', ['n' => $preview['owed'], 'c' => rtrim(rtrim(number_format($preview['owed_credits'], 1), '0'), '.')]) }}</li>
                            </ul>
                            <p class="mb-2 mt-2 small">{{ __('Credited courses appear on the transcript under "Credits transferred from" the previous school, with its marks, and count in the GPA. They are not offered at course registration.') }}</p>
                            <button type="button" class="btn btn-success" id="tc-confirm-btn"><i class="fas fa-check"></i> {{ __('Confirm and save') }}</button>
                            <span class="small text-muted ml-2">{{ __('or change anything below and check again') }}</span>
                        </div>
                        @endif

                        <fieldset class="row scheduler-border">
                        <legend>{{ __('Previous school') }}</legend>
                        <div class="row">
                            <div class="form-group col-md-5">
                                <label for="university_name">{{ __('School the student is transferring from') }} <span>*</span></label>
                                <input type="text" class="form-control" name="university_name" id="university_name" value="{{ old('university_name', $row->university_name) }}" required>
                            </div>
                            <div class="form-group col-md-3">
                                <label for="transfer_id">{{ __('Reference (optional)') }}</label>
                                <input type="text" class="form-control" name="transfer_id" id="transfer_id" value="{{ old('transfer_id', $row->transfer_id) }}">
                            </div>
                            <div class="form-group col-md-4">
                                <label for="date">{{ __('Transfer date') }} <span>*</span></label>
                                <input type="date" class="form-control" name="date" id="date" value="{{ old('date', $row->date ? date('Y-m-d', strtotime($row->date)) : date('Y-m-d')) }}" required>
                            </div>
                            <div class="form-group col-md-12">
                                <label for="note">{{ __('field_note') }}</label>
                                <textarea class="form-control" name="note" id="note" rows="2">{{ old('note', $row->note) }}</textarea>
                            </div>
                        </div>
                        </fieldset>

                        <fieldset class="row scheduler-border">
                        <legend>{{ __('Courses before the entry semester') }}</legend>
                        <div class="col-12">
                        @if(!$enrolment)
                            <div class="alert alert-warning">{{ __('This student has no enrolment yet, so there is nothing to evaluate against.') }}</div>
                        @elseif($context['groups']->isEmpty())
                            <div class="alert alert-info">
                                {{ __('The student entered :semester of :program; there are no courses of this programme before it.', ['semester' => $enrolment->semester->title ?? '', 'program' => $enrolment->program->title ?? '']) }}
                            </div>
                        @else
                            <p class="text-muted">
                                {{ __('The student entered :semester of :program. For each course below, either credit it from the previous school\'s transcript (its matching course and the mark obtained there) or leave it owed, so the student takes it here.', ['semester' => $enrolment->semester->title ?? '', 'program' => $enrolment->program->title ?? '']) }}
                            </p>
                            <div class="table-responsive">
                            <table class="table table-bordered table-sm tc-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('Our course') }}</th>
                                        <th>{{ __('Credits') }}</th>
                                        <th>{{ __('Decision') }}</th>
                                        <th>{{ __('Matching course at the previous school') }}</th>
                                        <th>{{ __('Mark obtained') }}</th>
                                        <th>{{ __('Out of') }}</th>
                                        <th>{{ __('Out of 100') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                @foreach($context['groups'] as $group)
                                    <tr class="tc-semester"><th colspan="7">{{ $group['semester']->title }}</th></tr>
                                    @foreach($group['subjects'] as $subject)
                                    @php
                                        $saved = $existing->get($subject->id);
                                        $v = $oldCredits[$subject->id] ?? [
                                            'decision' => $saved->decision ?? 'owed',
                                            'source_code' => $saved->source_code ?? '',
                                            'source_title' => $saved->source_title ?? '',
                                            'source_mark' => $saved && $saved->source_mark !== null ? rtrim(rtrim(number_format($saved->source_mark, 2, '.', ''), '0'), '.') : '',
                                            'source_scale' => $saved->source_scale ?? 20,
                                        ];
                                        $isCredited = ($v['decision'] ?? 'owed') === 'credited';
                                        $n = 'credits[' . $subject->id . ']';
                                    @endphp
                                    <tr class="tc-row {{ $isCredited ? '' : 'tc-owed' }}">
                                        <td><strong>{{ $subject->code }}</strong> {{ $subject->title }}</td>
                                        <td>{{ rtrim(rtrim(number_format($subject->credit_hour, 1), '0'), '.') }}</td>
                                        <td>
                                            <select class="form-control form-control-sm tc-decision" name="{{ $n }}[decision]">
                                                <option value="owed" {{ $isCredited ? '' : 'selected' }}>{{ __('Owed: take it here') }}</option>
                                                <option value="credited" {{ $isCredited ? 'selected' : '' }}>{{ __('Credited from previous school') }}</option>
                                            </select>
                                        </td>
                                        <td class="tc-source">
                                            <div class="d-flex" style="gap:6px">
                                                <input type="text" class="form-control form-control-sm" style="max-width:110px" name="{{ $n }}[source_code]" value="{{ $v['source_code'] ?? '' }}" placeholder="{{ __('Code') }}">
                                                <input type="text" class="form-control form-control-sm" name="{{ $n }}[source_title]" value="{{ $v['source_title'] ?? '' }}" placeholder="{{ __('Course title on their transcript') }}">
                                            </div>
                                        </td>
                                        <td class="tc-source"><input type="text" inputmode="decimal" class="form-control form-control-sm tc-mark" name="{{ $n }}[source_mark]" value="{{ $v['source_mark'] ?? '' }}"></td>
                                        <td class="tc-source">
                                            <select class="form-control form-control-sm tc-scale" name="{{ $n }}[source_scale]">
                                                @foreach($scales as $scale)
                                                <option value="{{ $scale }}" {{ (int) ($v['source_scale'] ?? 20) === $scale ? 'selected' : '' }}>/{{ $scale }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td class="tc-source tc-hundred">—</td>
                                    </tr>
                                    @endforeach
                                @endforeach
                                </tbody>
                            </table>
                            </div>
                        @endif
                        </div>
                        </fieldset>
                    </div>

                    @if($enrolment && $context['groups']->isNotEmpty())
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary" id="tc-check-btn"><i class="fas fa-search"></i> {{ __('Check before saving') }}</button>
                    </div>
                    @endif
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

@endsection

@section('page_js')
<script>
(function () {
    function refresh(row) {
        var credited = row.querySelector('.tc-decision').value === 'credited';
        row.classList.toggle('tc-owed', !credited);
        var mark = parseFloat((row.querySelector('.tc-mark').value || '').replace(',', '.'));
        var scale = parseInt(row.querySelector('.tc-scale').value, 10);
        var cell = row.querySelector('.tc-hundred');
        cell.textContent = (credited && !isNaN(mark) && scale) ? (Math.round(mark * 10000 / scale) / 100) : '—';
    }
    document.querySelectorAll('.tc-row').forEach(function (row) {
        row.querySelectorAll('select, input').forEach(function (el) {
            el.addEventListener('input', function () { refresh(row); });
            el.addEventListener('change', function () { refresh(row); });
        });
        refresh(row);
    });
    var form = document.getElementById('tc-form');
    var confirmBtn = document.getElementById('tc-confirm-btn');
    if (confirmBtn) {
        confirmBtn.addEventListener('click', function () {
            document.getElementById('tc-confirm').value = '1';
            form.submit();
        });
    }
    // Any change after the check needs checking again.
    form.querySelectorAll('select, input, textarea').forEach(function (el) {
        el.addEventListener('change', function () {
            if (confirmBtn) { confirmBtn.disabled = true; confirmBtn.title = @json(__('Changed: check again first')); }
        });
    });
})();
</script>
@endsection
