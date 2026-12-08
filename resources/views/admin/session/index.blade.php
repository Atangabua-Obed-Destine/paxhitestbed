@extends('admin.layouts.master')
@section('title', $title)
@section('content')

<!-- Start Content-->
<div class="main-body">
    <div class="page-wrapper">
        <!-- [ Main Content ] start -->
        <div class="row">
            @can($access.'-create')
            <div class="col-md-4">
                <form class="needs-validation" novalidate action="{{ route($route.'.store') }}" method="post" enctype="multipart/form-data">
                @csrf
                    <div class="card">
                        <div class="card-header">
                            <h5>{{ __('btn_create') }} {{ $title }}</h5>
                        </div>
                        <div class="card-block">
                            <!-- Form Start -->
                            <div class="form-group">
                                <label for="title" class="form-label">{{ __('field_title') }} <span>*</span></label>
                                <input type="text" class="form-control" name="title" id="title" value="{{ old('title') }}" required>

                                <div class="invalid-feedback">
                                  {{ __('required_field') }} {{ __('field_title') }}
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="start_date" class="form-label">{{ __('field_start_date') }} <span>*</span></label>
                                <input type="date" class="form-control date" name="start_date" id="start_date" value="{{ old('start_date') }}" required>

                                <div class="invalid-feedback">
                                  {{ __('required_field') }} {{ __('field_start_date') }}
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="end_date" class="form-label">{{ __('field_end_date') }} <span>*</span></label>
                                <input type="date" class="form-control date" name="end_date" id="end_date" value="{{ old('end_date') }}" required>

                                <div class="invalid-feedback">
                                  {{ __('required_field') }} {{ __('field_end_date') }}
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label d-block">{{ __('Online Applications') }}</label>
                                <div class="switch d-inline">
                                    <input type="checkbox" id="applications_open" name="applications_open" value="1" {{ old('applications_open') ? 'checked' : '' }}>
                                    <label for="applications_open" class="cr"></label>
                                </div>
                                <span class="ms-2 text-muted">{{ __('Open this intake for online applications') }}</span>
                            </div>

                            <div class="form-group">
                                <label for="program">{{ __('field_assign') }} {{ __('field_program') }} <span>*</span></label>

                                <div class="checkbox">
                                    <input type="checkbox" name="all_check" id="all_check" class="all_check" checked>
                                    <label for="all_check" class="cr">{{ __('all') }}</label>
                                </div>

                                @foreach($programs as $key => $program)
                                <br/>
                                <div class="checkbox d-inline">
                                    <input type="checkbox" class="program" name="programs[]" id="program-{{ $key }}" value="{{ $program->id }}" checked>
                                    <label for="program-{{ $key }}" class="cr">{{ $program->title }}</label>
                                </div>
                                @endforeach

                                <div class="invalid-feedback">
                                {{ __('required_field') }} {{ __('field_program') }}
                                </div>
                            </div>
                            <!-- Form End -->
                        </div>
                        <div class="card-footer">
                            <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> {{ __('btn_save') }}</button>
                        </div>
                    </div>
                </form>
            </div>
            @endcan
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $title }} {{ __('list') }}</h5>
                    </div>
                    <div class="card-block">
                        <!-- [ Data table ] start -->
                        <div class="table-responsive">
                            <table id="basic-table" class="display table nowrap table-striped table-hover" style="width:100%">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>{{ __('field_title') }}</th>
                                        <th>{{ __('field_date') }}</th>
                                        <th>{{ __('field_program') }}</th>
                                        <th>{{ __('field_status') }}</th>
                                        <th>{{ __('Applications') }}</th>
                                        <th>{{ __('Progression') }}</th>
                                        <th>{{ __('Course registration') }}</th>
                                        <th>{{ __('Marks deadlines') }}</th>
                                        <th>{{ __('field_action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                  @foreach( $rows as $key => $row )
                                    <tr>
                                        <td>{{ $key + 1 }}</td>
                                        <td>{{ $row->title }}</td>
                                        <td>
                                            @if(isset($setting->date_format))
                                            {{ date($setting->date_format, strtotime($row->start_date)) }}
                                            @else
                                            {{ date("Y-m-d", strtotime($row->start_date)) }}
                                            @endif
                                            <br/>
                                            @if(isset($setting->date_format))
                                            {{ date($setting->date_format, strtotime($row->end_date)) }}
                                            @else
                                            {{ date("Y-m-d", strtotime($row->end_date)) }}
                                            @endif
                                        </td>
                                        <td>
                                            @foreach($row->programs as $key => $program)
                                            <span class="badge badge-primary">{{ $program->title }}</span><br>
                                            @endforeach
                                        </td>
                                        <td>
                                            @if( $row->status == 1 )
                                            <span class="badge badge-pill badge-success">{{ __('status_active') }}</span>
                                            @else
                                            <span class="badge badge-pill badge-danger">{{ __('status_inactive') }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            @can($access.'-edit')
                                                @if( $row->applications_open )
                                                <a href="{{ route($route.'.toggle-applications', $row->id) }}" class="btn btn-success btn-sm" title="{{ __('Click to close applications') }}">
                                                    <i class="fas fa-lock-open"></i> {{ __('Open') }}
                                                </a>
                                                @else
                                                <a href="{{ route($route.'.toggle-applications', $row->id) }}" class="btn btn-secondary btn-sm" title="{{ __('Click to open applications') }}">
                                                    <i class="fas fa-lock"></i> {{ __('Closed') }}
                                                </a>
                                                @endif
                                            @else
                                                @if( $row->applications_open )
                                                <span class="badge badge-pill badge-success">{{ __('Open') }}</span>
                                                @else
                                                <span class="badge badge-pill badge-secondary">{{ __('Closed') }}</span>
                                                @endif
                                            @endcan
                                        </td>

                                        {{-- Whether students may move INTO this academic year. Closed
                                             while its courses are still being set up: otherwise a
                                             student whose marks are published is invited into a year
                                             with no courses in it. --}}
                                        <td>
                                            @can($access.'-edit')
                                                @if( $row->progression_open )
                                                <a href="{{ route($route.'.toggle-progression', $row->id) }}" class="btn btn-success btn-sm" title="{{ __('Students can progress into this year. Click to pause.') }}">
                                                    <i class="fas fa-arrow-circle-up"></i> {{ __('Open') }}
                                                </a>
                                                @else
                                                <a href="{{ route($route.'.toggle-progression', $row->id) }}" class="btn btn-warning btn-sm" title="{{ __('Progression into this year is paused. Click to open.') }}">
                                                    <i class="fas fa-pause-circle"></i> {{ __('Paused') }}
                                                </a>
                                                @endif

                                                @if( !$row->progression_open )
                                                    <button type="button" class="btn btn-link btn-sm p-0 d-block mt-1"
                                                            data-bs-toggle="modal" data-bs-target="#progressionNote{{ $row->id }}"
                                                            style="font-size: 11px;">
                                                        <i class="fas fa-pen"></i> {{ __('What students are told') }}
                                                    </button>

                                                    <div class="modal fade" id="progressionNote{{ $row->id }}" tabindex="-1" aria-hidden="true">
                                                        <div class="modal-dialog modal-dialog-centered">
                                                            <div class="modal-content">
                                                                <form action="{{ route($route.'.progression-note', $row->id) }}" method="post">
                                                                    @csrf
                                                                    <div class="modal-header">
                                                                        <h5 class="modal-title">{{ __('What students are told') }} — {{ $row->title }}</h5>
                                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                                    </div>
                                                                    <div class="modal-body">
                                                                        <label for="progression_note{{ $row->id }}" class="form-label">
                                                                            {{ __('Shown on their portal while progression is paused') }}
                                                                        </label>
                                                                        <textarea class="form-control" name="progression_note" id="progression_note{{ $row->id }}"
                                                                                  rows="3" maxlength="191"
                                                                                  placeholder="{{ __('e.g. Courses for this year are still being set up. Progression opens in November.') }}">{{ $row->progression_note }}</textarea>
                                                                        <small class="form-text text-muted">
                                                                            {{ __('Leave empty and students see:') }}
                                                                            "{{ $row->progressionNote() }}"
                                                                        </small>
                                                                    </div>
                                                                    <div class="modal-footer">
                                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
                                                                        <button type="submit" class="btn btn-primary">{{ __('btn_save') }}</button>
                                                                    </div>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endif
                                            @else
                                                @if( $row->progression_open )
                                                <span class="badge badge-pill badge-success">{{ __('Open') }}</span>
                                                @else
                                                <span class="badge badge-pill badge-warning">{{ __('Paused') }}</span>
                                                @endif
                                            @endcan
                                        </td>
                                        {{-- By when students of each semester type must have registered
                                             their courses. One chip per type; its colour is the urgency
                                             and the small figure is how many have registered nothing. --}}
                                        <td>
                                            @foreach([1, 2] as $semesterType)
                                                @php
                                                    $deadline = $deadlines[$row->id . ':' . $semesterType] ?? null;
                                                    $counts = $registrationCounts[$row->id . ':' . $semesterType] ?? ['total' => 0, 'unregistered' => 0];
                                                    $typeLabel = \App\Models\CourseRegistrationDeadline::typeLabel($semesterType);
                                                    $modalId = 'registrationDeadline' . $row->id . 'T' . $semesterType;
                                                @endphp
                                                <div class="mb-1 text-nowrap">
                                                    <small class="text-muted d-inline-block" style="width: 48px;">{{ $semesterType === 1 ? __('First') : __('Second') }}</small>
                                                    @if($deadline)
                                                        @can($access.'-edit')
                                                        <button type="button" class="btn btn-{{ $deadline->colour() }} btn-sm py-0" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}"
                                                                title="{{ $typeLabel }}: {{ $deadline->urgency() === 'closed' ? __('closed') : __('closes') }} {{ $deadline->closesAtLabel() }}">
                                                        @else
                                                        <span class="badge badge-pill badge-{{ $deadline->colour() }}">
                                                        @endcan
                                                            @if($deadline->urgency() === 'closed')
                                                                <i class="fas fa-lock"></i> {{ __('Closed') }} {{ $deadline->closesAtLabel() }}
                                                            @elseif($deadline->urgency() === 'imminent')
                                                                <i class="fas fa-exclamation-circle"></i> {{ $deadline->closesAtLabel() }} &middot; {{ $deadline->countdown() }}
                                                            @elseif($deadline->urgency() === 'soon')
                                                                <i class="fas fa-hourglass-half"></i> {{ $deadline->closesAtLabel() }} &middot; {{ $deadline->countdown() }}
                                                            @else
                                                                <i class="fas fa-calendar-check"></i> {{ $deadline->closesAtLabel() }} &middot; {{ $deadline->countdown() }}
                                                            @endif
                                                        @can($access.'-edit')
                                                        </button>
                                                        @else
                                                        </span>
                                                        @endcan
                                                    @else
                                                        @can($access.'-edit')
                                                        <button type="button" class="btn btn-outline-secondary btn-sm py-0" data-bs-toggle="modal" data-bs-target="#{{ $modalId }}" title="{{ __('Set a deadline for :type', ['type' => $typeLabel]) }}">
                                                            <i class="far fa-calendar-plus"></i> {{ __('No deadline') }}
                                                        </button>
                                                        @else
                                                        <span class="badge badge-pill badge-secondary">{{ __('No deadline') }}</span>
                                                        @endcan
                                                    @endif
                                                    @if($counts['total'] > 0)
                                                        <small class="{{ $counts['unregistered'] > 0 ? ($deadline && $deadline->isPast() ? 'text-danger font-weight-bold' : 'text-muted') : 'text-success' }}"
                                                               title="{{ __(':n of :total students of this semester type have registered nothing', ['n' => $counts['unregistered'], 'total' => $counts['total']]) }}">
                                                            &nbsp;{{ $counts['unregistered'] }}/{{ $counts['total'] }} {{ __('unregistered') }}
                                                        </small>
                                                    @endif
                                                </div>

                                                @can($access.'-edit')
                                                <div class="modal fade" id="{{ $modalId }}" tabindex="-1" aria-hidden="true">
                                                    <div class="modal-dialog modal-dialog-centered">
                                                        <div class="modal-content">
                                                            <form action="{{ route($route.'.registration-deadline', $row->id) }}" method="post" class="needs-validation" novalidate>
                                                                @csrf
                                                                <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                                                                <div class="modal-header">
                                                                    <h5 class="modal-title">{{ __('Course registration deadline') }} &mdash; {{ $typeLabel }}, {{ $row->title }}</h5>
                                                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                                </div>
                                                                <div class="modal-body text-wrap">
                                                                    <p class="text-muted small">
                                                                        {{ __('Applies to every student enrolled in a :type of :session, whatever their year of study (:total students today). After this moment they can neither register nor drop courses on their portal. The Assign Subjects screen is not affected, so the department can still fix a late case.', ['type' => $typeLabel, 'session' => $row->title, 'total' => $counts['total']]) }}
                                                                    </p>
                                                                    <div class="form-group">
                                                                        <label for="closes_at{{ $modalId }}" class="form-label">{{ __('Registration closes at') }} <span>*</span></label>
                                                                        <input type="datetime-local" class="form-control" name="closes_at" id="closes_at{{ $modalId }}"
                                                                               value="{{ $deadline ? $deadline->closes_at->format('Y-m-d\TH:i') : '' }}" required>
                                                                        <div class="invalid-feedback">{{ __('required_field') }} {{ __('Registration closes at') }}</div>
                                                                        @if($deadline)
                                                                        <small class="form-text text-muted">{{ __('Set a later date and time to extend the deadline.') }}</small>
                                                                        @endif
                                                                    </div>
                                                                    <div class="form-group mb-0">
                                                                        <label for="note{{ $modalId }}" class="form-label">{{ __('What students are told once it has passed') }}</label>
                                                                        <textarea class="form-control" name="note" id="note{{ $modalId }}" rows="3" maxlength="191"
                                                                                  placeholder="{{ __('e.g. Registration is closed. See the Registrar before 30 November to have a course added.') }}">{{ $deadline->note ?? '' }}</textarea>
                                                                        <small class="form-text text-muted">
                                                                            {{ __('Leave empty and students see:') }}
                                                                            "{{ __('Course registration for this semester closed on :when. If you still need a course added or removed, speak to your department.', ['when' => $deadline ? $deadline->closesAtLong() : '...']) }}"
                                                                        </small>
                                                                    </div>
                                                                    @if($deadline && $deadline->setter)
                                                                        <p class="text-muted small mb-0 mt-2">
                                                                            {{ __('Last set by :who on :when', ['who' => $deadline->setter->name, 'when' => $deadline->updated_at->format('d/m/Y H:i')]) }}
                                                                        </p>
                                                                    @endif
                                                                </div>
                                                                <div class="modal-footer">
                                                                    @if($deadline)
                                                                    <button type="submit" class="btn btn-outline-danger me-auto" name="remove" value="1" formnovalidate
                                                                            onclick="return confirm('{{ __('Remove this deadline? Registration for :type will stay open with no deadline.', ['type' => $typeLabel]) }}');">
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
                                                @endcan
                                            @endforeach
                                        </td>
                                        {{-- By when lecturers submit their marks: one chip per semester and
                                             exam type. Who has submitted is on the Marks deadlines screen. --}}
                                        <td>
                                            @foreach([1, 2] as $semesterType)
                                                @foreach($marksTypes as $marksType)
                                                <div class="mb-1 text-nowrap">
                                                    <small class="text-muted d-inline-block" style="min-width: 110px;">{{ $semesterType === 1 ? __('First') : __('Second') }}, {{ $marksType->title }}</small>
                                                    @include('admin.marks-deadline.partials.date', [
                                                        'session' => $row, 'semesterType' => $semesterType, 'type' => $marksType,
                                                        'deadline' => $marksDeadlines[$row->id . ':' . $semesterType . ':' . $marksType->id] ?? null,
                                                    ])
                                                </div>
                                                @endforeach
                                            @endforeach
                                        </td>
                                        <td>
                                            @if( $row->current == 1 )
                                            <span class="btn btn-success btn-sm">{{ __('status_current') }}</span>
                                            @else
                                            <a href="{{ route($route.'.current', $row->id) }}" class="btn btn-secondary btn-sm">{{ __('status_not_current') }}</a>
                                            @endif

                                            @can($access.'-edit')
                                            <button type="button" class="btn btn-icon btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#editModal-{{ $row->id }}">
                                                <i class="far fa-edit"></i>
                                            </button>
                                            <!-- Include Edit modal -->
                                            @include($view.'.edit')
                                            @endcan

                                            @if( $row->current != 1 )
                                            @can($access.'-delete')
                                            <button type="button" class="btn btn-icon btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteModal-{{ $row->id }}">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                            <!-- Include Delete modal -->
                                            @include('admin.layouts.inc.delete')
                                            @endcan
                                            @endif
                                        </td>
                                    </tr>
                                  @endforeach
                                </tbody>
                            </table>
                        </div>
                        <!-- [ Data table ] end -->
                    </div>
                </div>
            </div>
        </div>
        <!-- [ Main Content ] end -->
    </div>
</div>
<!-- End Content-->

@endsection

@section('page_js')
<script type="text/javascript">
    "use strict";
    // checkbox all-check-button selector
    $(".all_check").on('click',function(e){
        if($(this).is(":checked")){
            // check all checkbox
            $(".program").prop('checked', true);
        }
        else if($(this).is(":not(:checked)")){
            // uncheck all checkbox
            $(".program").prop('checked', false);
        }
    });
</script>
@endsection