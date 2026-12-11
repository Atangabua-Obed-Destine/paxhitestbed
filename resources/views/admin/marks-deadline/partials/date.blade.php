{{--
  One marks deadline: its date as a chip coloured by urgency, and the form that
  sets, moves or removes it. Used on the Marks deadlines and Academic Session
  screens.

  Expects $session, $semesterType, $type (exam type) and $deadline (or null).
--}}
@php
    $modalId = 'marksDeadline' . $session->id . 'T' . $semesterType . 'E' . $type->id;
    $name = \App\Models\CourseRegistrationDeadline::typeLabel($semesterType) . ' ' . $type->title;
    $canSet = auth()->user()->can(\App\Services\Academic\MarksDeadlines::PERMISSION);
    $icon = $deadline ? ['closed' => 'fa-lock', 'imminent' => 'fa-exclamation-circle', 'soon' => 'fa-hourglass-half', 'open' => 'fa-calendar-check'][$deadline->urgency()] : null;
@endphp

@if($deadline)
    @if($canSet)
    <button type="button" class="btn btn-{{ $deadline->colour() }} btn-sm py-0" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}" title="{{ __('Change the date') }}">
    @else
    <span class="badge badge-pill badge-{{ $deadline->colour() }}">
    @endif
        <i class="fas {{ $icon }}"></i>
        {{ $deadline->isPast() ? __('Closed') : '' }} {{ $deadline->closesAtLabel() }}@unless($deadline->isPast()) &middot; {{ $deadline->countdown() }}@endunless
    @if($canSet)
    </button>
    @else
    </span>
    @endif
@elseif($canSet)
    <button type="button" class="btn btn-outline-secondary btn-sm py-0" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}">
        <i class="far fa-calendar-plus"></i> {{ __('No deadline') }}
    </button>
@else
    <span class="badge badge-pill badge-secondary">{{ __('No deadline') }}</span>
@endif

@if($canSet)
<div class="modal fade text-start" id="{{ $modalId }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="{{ route('admin.marks-deadline.store') }}" method="post" class="needs-validation" novalidate>
                @csrf
                <input type="hidden" name="session_id" value="{{ $session->id }}">
                <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                <input type="hidden" name="exam_type_id" value="{{ $type->id }}">
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Marks deadline') }} &mdash; {{ $name }}, {{ $session->title }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('btn_close') }}"></button>
                </div>
                <div class="modal-body text-wrap">
                    <p class="text-muted small">
                        {{ __('After this moment lecturers can read their :title sheets but no longer save or submit marks, or import them from a spreadsheet. You can give one lecturer extra time. Resit semesters are not affected.', ['title' => $name]) }}
                    </p>
                    <div class="form-group">
                        <label for="closes_at{{ $modalId }}" class="form-label">{{ __('Marks close at') }} <span>*</span></label>
                        <input type="datetime-local" class="form-control" name="closes_at" id="closes_at{{ $modalId }}"
                               value="{{ $deadline ? $deadline->closes_at->format('Y-m-d\TH:i') : '' }}" required>
                        <div class="invalid-feedback">{{ __('required_field') }} {{ __('Marks close at') }}</div>
                    </div>
                    <div class="form-group">
                        <label for="office_extra_days{{ $modalId }}" class="form-label">{{ __('Records office: extra days to type paper mark sheets') }}</label>
                        <input type="number" class="form-control" name="office_extra_days" id="office_extra_days{{ $modalId }}" min="0" max="60" step="1"
                               value="{{ $deadline->office_extra_days ?? 7 }}">
                        <small class="form-text text-muted">{{ __('Staff given the duty "Enter CA and Final marks" on Staff Assignment can still type marks for this many days after the date.') }}</small>
                    </div>
                    <div class="form-group mb-0">
                        <label for="note{{ $modalId }}" class="form-label">{{ __('Note to lecturers (optional)') }}</label>
                        <textarea class="form-control" name="note" id="note{{ $modalId }}" rows="2" maxlength="191"
                                  placeholder="{{ __('e.g. For extra time, see the Dean of Studies before 29 January.') }}">{{ $deadline->note ?? '' }}</textarea>
                        <small class="form-text text-muted">{{ __('Shown on their marks sheets, before and after the date.') }}</small>
                    </div>
                    @if($deadline && $deadline->setter)
                        <p class="text-muted small mb-0 mt-2">{{ __('Last set by :who on :when', ['who' => $deadline->setter->name, 'when' => $deadline->updated_at->format('d/m/Y H:i')]) }}</p>
                    @endif
                </div>
                <div class="modal-footer">
                    @if($deadline)
                    <button type="submit" class="btn btn-outline-danger me-auto" name="remove" value="1" formnovalidate
                            onclick="return confirm('{{ __('Remove this deadline? Marks will stay open with no deadline, and any extra time given is removed too.') }}');">
                        <i class="fas fa-times"></i> {{ __('Remove deadline') }}
                    </button>
                    @endif
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> {{ __('btn_save') }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
