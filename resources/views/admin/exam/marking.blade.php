@extends('admin.layouts.master')
@section('title', $title)

@section('page_css')
<style>
    /* Marking Status Indicator Styles */
    .marking-status-indicator .status-content {
        background: #f8f9fc;
        border: 1px solid #e3e6f0;
        transition: all 0.3s ease;
    }
    .marking-status-indicator .status-content.status-not_taken {
        background: #fff3cd;
        border-color: #ffc107;
    }
    .marking-status-indicator .status-content.status-partial {
        background: #d1ecf1;
        border-color: #17a2b8;
    }
    .marking-status-indicator .status-content.status-completed {
        background: #d4edda;
        border-color: #28a745;
    }
    .marking-status-indicator .status-content.status-no_students {
        background: #e9ecef;
        border-color: #6c757d;
    }
    .marking-status-indicator .status-icon {
        font-size: 14px;
    }
    .marking-status-indicator .status-message {
        font-weight: 500;
    }
    .marking-status-indicator .status-details span {
        font-size: 11px;
    }
    .marking-status-indicator .status-details .marked-count::before {
        content: '\f00c';
        font-family: 'Font Awesome 5 Free';
        font-weight: 900;
        margin-right: 2px;
    }
    .marking-status-indicator .status-details .pending-count::before {
        content: '\f017';
        font-family: 'Font Awesome 5 Free';
        font-weight: 400;
        margin-right: 2px;
    }
    .marking-status-indicator .status-details .avg-marks {
        font-weight: 600;
    }
    .status-loading {
        text-align: center;
        color: #6c757d;
    }
    .status-loading i {
        animation: spin 1s linear infinite;
    }
    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
    
    .bg-gradient-primary {
        background: linear-gradient(135deg, #4e73df 0%, #224abe 100%);
    }
    .course-card {
        transition: all 0.3s ease;
    }
    .course-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.15) !important;
    }
    .badge-outline-info {
        background-color: transparent;
        border: 1px solid #36b9cc;
        color: #36b9cc;
    }
    .opacity-75 {
        opacity: 0.75;
    }
    #quickProgramSelector {
        border-left: none;
        font-weight: 500;
    }
    .program-section {
        animation: fadeIn 0.3s ease;
    }
    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(10px); }
        to { opacity: 1; transform: translateY(0); }
    }
    .year-section {
        background: #f8f9fc;
        border-radius: 8px;
        padding: 15px;
    }
</style>
@endsection

@section('content')

{{-- The marking screen's own styling, scoped to .exm so none of it reaches the
     six other views that include common/inc/subject_search_filter. --}}
@include('admin.exam.partials.theme')

<!-- Start Content-->
<div class="main-body exm">
    <div class="page-wrapper">
        <!-- [ Main Content ] start -->
        <div class="row">
            
            {{-- My Assigned Courses Quick Access Section --}}
            @if(isset($myAssignedCourses) && $myAssignedCourses->count() > 0)
            <div class="col-sm-12">
                <div class="card border-primary shadow-sm">
                    <div class="card-header bg-gradient-primary text-white">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="mb-0">
                                    <i class="fas fa-chalkboard-teacher"></i> {{ __('My Assigned Courses') }}
                                </h5>
                                @php
                                    $shownCount = $myAssignedCourses->sum(function($p) { return $p['subjects']->count(); });
                                    $hiddenCount = (($assignedUnfilteredCount ?? $shownCount) - $shownCount);
                                @endphp
                                <small class="opacity-75">
                                    @if(isset($currentSession))
                                        <i class="fas fa-calendar-alt"></i> {{ $currentSession->title }}
                                    @endif
                                    • {{ $shownCount }} {{ __('Total Courses') }}
                                    @if($show_assigned_all ?? false)
                                        <span class="badge badge-light text-dark ml-1">{{ __('showing all') }}</span>
                                    @elseif($hiddenCount > 0)
                                        <span class="badge badge-light text-dark ml-1">{{ $hiddenCount }} {{ __('published hidden') }}</span>
                                    @endif
                                </small>
                            </div>
                            <div class="d-flex align-items-center">
                                @if($show_assigned_all ?? false)
                                    <a href="{{ route('admin.exam-marking.index') }}" class="btn btn-sm btn-light mr-2" title="{{ __('Hide published courses') }}">
                                        <i class="fas fa-eye-slash"></i> {{ __('Hide published') }}
                                    </a>
                                @else
                                    <a href="{{ route('admin.exam-marking.index', ['show_assigned_all' => 1]) }}" class="btn btn-sm btn-light mr-2" title="{{ __('Show all assigned courses, including published') }}">
                                        <i class="fas fa-eye"></i> {{ __('Show all') }}
                                    </a>
                                @endif
                                <button class="btn btn-sm btn-outline-light" type="button" data-bs-toggle="collapse" data-bs-target="#myCoursesCollapse" aria-expanded="false">
                                    <i class="fas fa-chevron-down" id="collapseIcon"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div class="collapse" id="myCoursesCollapse">
                        <div class="card-body">
                            {{-- Program Selector Dropdown --}}
                            <div class="row mb-4">
                                <div class="col-md-6">
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text bg-primary text-white">
                                                <i class="fas fa-graduation-cap"></i>
                                            </span>
                                        </div>
                                        <select class="form-control form-control-lg" id="quickProgramSelector">
                                            <option value="all">{{ __('All Programs') }} ({{ $myAssignedCourses->count() }})</option>
                                            @foreach($myAssignedCourses as $idx => $programData)
                                            <option value="{{ $idx }}" data-faculty="{{ $programData['faculty_title'] }}">
                                                {{ $programData['program_title'] }} 
                                                ({{ $programData['subjects']->count() }} {{ __('courses') }})
                                            </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <small class="text-muted">
                                        <i class="fas fa-info-circle"></i> {{ __('Select a program to filter your courses') }}
                                    </small>
                                </div>
                                <div class="col-md-6 text-right">
                                    <div class="btn-group" role="group">
                                        <button type="button" class="btn btn-outline-primary active" id="viewCards" title="Card View">
                                            <i class="fas fa-th-large"></i>
                                        </button>
                                        <button type="button" class="btn btn-outline-primary" id="viewTable" title="Table View">
                                            <i class="fas fa-list"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            {{-- Course Cards Container --}}
                            <div id="coursesContainer">
                                @foreach($myAssignedCourses as $programIndex => $programData)
                                <div class="program-section mb-4" data-program-index="{{ $programIndex }}">
                                    {{-- Program Header --}}
                                    <div class="d-flex align-items-center mb-3 pb-2 border-bottom">
                                        <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center mr-3" style="width: 45px; height: 45px;">
                                            <i class="fas fa-book-open"></i>
                                        </div>
                                        <div>
                                            <h5 class="mb-0 text-primary">{{ $programData['program_title'] }}</h5>
                                            <small class="text-muted">
                                                <i class="fas fa-university"></i> {{ $programData['faculty_title'] }}
                                            </small>
                                        </div>
                                        <span class="ml-auto badge badge-primary badge-pill px-3 py-2">
                                            {{ $programData['subjects']->count() }} {{ __('Courses') }}
                                        </span>
                                    </div>

                                    {{-- Card View --}}
                                    <div class="row course-cards-view">
                                        @foreach($programData['subjects'] as $subjectIndex => $subjectData)
                                        @php 
                                            $uniqueId = $programIndex . '_' . $subjectIndex;
                                        @endphp
                                        <div class="col-lg-4 col-md-6 mb-3">
                                            <div class="card h-100 border-left-primary shadow-sm course-card" style="border-left: 4px solid #4e73df !important;">
                                                <div class="card-body p-3">
                                                    {{-- Course Header --}}
                                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                                        <span class="badge badge-dark">{{ $subjectData['subject_code'] }}</span>
                                                        <span class="badge badge-outline-info">
                                                            <i class="fas fa-users"></i> {{ $subjectData['sections']->count() }} {{ __('Section(s)') }}
                                                        </span>
                                                    </div>
                                                    
                                                    {{-- Course Title --}}
                                                    <h6 class="font-weight-bold text-dark mb-2" title="{{ $subjectData['subject_title'] }}">
                                                        {{ Str::limit($subjectData['subject_title'], 35) }}
                                                    </h6>

                                                    {{-- Program Tag --}}
                                                    <div class="mb-3">
                                                        <span class="badge badge-primary" title="{{ $programData['program_title'] }}">
                                                            <i class="fas fa-graduation-cap"></i> {{ Str::limit($programData['program_code'], 20) }}
                                                        </span>
                                                    </div>

                                                    {{-- Year & Semester Selectors --}}
                                                    <div class="row mb-2">
                                                        <div class="col-6">
                                                            <label class="small text-muted mb-1">{{ __('Year') }}</label>
                                                            <select class="form-control form-control-sm quick-year" 
                                                                    id="year_{{ $uniqueId }}"
                                                                    data-unique="{{ $uniqueId }}">
                                                                @foreach($subjectData['years'] as $yr)
                                                                <option value="{{ $yr }}" {{ $yr == $subjectData['first_year'] ? 'selected' : '' }}>
                                                                    {{ __('Year') }} {{ $yr }}
                                                                </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="small text-muted mb-1">{{ __('Semester') }}</label>
                                                            <select class="form-control form-control-sm quick-semester" 
                                                                    id="semester_{{ $uniqueId }}"
                                                                    data-subject="{{ $subjectData['subject_id'] }}"
                                                                    data-semesters="{{ $subjectData['semesters']->toJson() }}">
                                                                @foreach($subjectData['semesters'] as $sem)
                                                                <option value="{{ $sem->id }}" 
                                                                        data-year="{{ $sem->year }}"
                                                                        data-is-resit="{{ $sem->is_resit ? '1' : '0' }}"
                                                                        {{ $sem->id == $subjectData['first_semester_id'] ? 'selected' : '' }}>
                                                                    {{ $sem->title }}@if($sem->is_resit) (Resit)@endif
                                                                </option>
                                                                @endforeach
                                                            </select>
                                                        </div>
                                                    </div>

                                                    {{-- Section Selector --}}
                                                    <div class="row mb-2">
                                                        <div class="col-12">
                                                            <label class="small text-muted mb-1">{{ __('Section') }}</label>
                                                            @if($subjectData['sections']->count() > 1)
                                                            <select class="form-control form-control-sm quick-section" id="section_{{ $uniqueId }}">
                                                                <option value="0">{{ __('All Sections') }}</option>
                                                                @foreach($subjectData['sections'] as $secIdx => $sec)
                                                                <option value="{{ $sec->id }}" {{ $secIdx === 0 ? 'selected' : '' }}>{{ $sec->title }}</option>
                                                                @endforeach
                                                            </select>
                                                            @else
                                                            <input type="text" class="form-control form-control-sm" value="{{ $subjectData['first_section_title'] }}" disabled>
                                                            <input type="hidden" id="section_{{ $uniqueId }}" value="{{ $subjectData['first_section_id'] ?? 0 }}">
                                                            @endif
                                                        </div>
                                                    </div>

                                                    {{-- Exam Type Selector --}}
                                                    <div class="mb-3">
                                                        <label class="small text-muted mb-1">{{ __('Exam Type') }} <span class="text-danger">*</span></label>
                                                        <select class="form-control form-control-sm quick-exam-type" id="examtype_{{ $uniqueId }}" required>
                                                            <option value="">-- {{ __('Select Exam Type') }} --</option>
                                                            @foreach($examTypes as $et)
                                                            <option value="{{ $et->id }}" data-is-final="{{ $et->is_final }}">
                                                                {{ $et->title }} 
                                                                @if($et->is_final) (Final) @endif
                                                            </option>
                                                            @endforeach
                                                        </select>
                                                    </div>

                                                    {{-- Action Button --}}
                                                    <button type="button" 
                                                            class="btn btn-success btn-block quick-enter-marks"
                                                            data-faculty="{{ $programData['faculty_id'] }}"
                                                            data-program="{{ $programData['program_id'] }}"
                                                            data-session="{{ $currentSession->id ?? '' }}"
                                                            data-subject="{{ $subjectData['subject_id'] }}"
                                                            data-unique="{{ $uniqueId }}">
                                                        <i class="fas fa-edit"></i> {{ __('Enter Marks') }}
                                                    </button>
                                                    
                                                    {{-- Status Indicator --}}
                                                    <div class="marking-status-indicator mt-2" id="status_{{ $uniqueId }}" style="display: none;">
                                                        <div class="status-content d-flex align-items-center justify-content-between p-2 rounded">
                                                            <div class="status-info d-flex align-items-center">
                                                                <i class="status-icon mr-2"></i>
                                                                <span class="status-message small"></span>
                                                            </div>
                                                            <div class="status-details small">
                                                                <span class="marked-count text-success" title="Marked"></span>
                                                                <span class="pending-count text-warning ml-1" title="Pending"></span>
                                                                <span class="avg-marks text-primary ml-1" title="Average"></span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        @endforeach
                                    </div>

                                    {{-- Table View (Hidden by default) --}}
                                    <div class="course-table-view d-none">
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover table-bordered mb-0">
                                                <thead class="thead-dark">
                                                    <tr>
                                                        <th style="width: 8%;">{{ __('Code') }}</th>
                                                        <th style="width: 18%;">{{ __('Course Title') }}</th>
                                                        <th style="width: 14%;">{{ __('Program') }}</th>
                                                        <th style="width: 10%;">{{ __('Year') }}</th>
                                                        <th style="width: 14%;">{{ __('Semester') }}</th>
                                                        <th style="width: 12%;">{{ __('Section') }}</th>
                                                        <th style="width: 18%;">{{ __('Exam Type') }}</th>
                                                        <th style="width: 12%;">{{ __('Action') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($programData['subjects'] as $subjectIndex => $subjectData)
                                                    @php 
                                                        $uniqueIdTable = 'tbl_' . $programIndex . '_' . $subjectIndex;
                                                    @endphp
                                                    <tr>
                                                        <td><span class="badge badge-secondary">{{ $subjectData['subject_code'] }}</span></td>
                                                        <td><strong>{{ Str::limit($subjectData['subject_title'], 25) }}</strong></td>
                                                        <td>
                                                            <span class="badge badge-primary" title="{{ $programData['program_title'] }}">
                                                                <i class="fas fa-graduation-cap"></i> {{ Str::limit($programData['program_code'], 15) }}
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <select class="form-control form-control-sm quick-year" 
                                                                    id="year_{{ $uniqueIdTable }}"
                                                                    data-unique="{{ $uniqueIdTable }}">
                                                                @foreach($subjectData['years'] as $yr)
                                                                <option value="{{ $yr }}" {{ $yr == $subjectData['first_year'] ? 'selected' : '' }}>
                                                                    {{ __('Year') }} {{ $yr }}
                                                                </option>
                                                                @endforeach
                                                            </select>
                                                        </td>
                                                        <td>
                                                            <select class="form-control form-control-sm quick-semester" 
                                                                    id="semester_{{ $uniqueIdTable }}"
                                                                    data-subject="{{ $subjectData['subject_id'] }}"
                                                                    data-semesters="{{ $subjectData['semesters']->toJson() }}">
                                                                @foreach($subjectData['semesters'] as $sem)
                                                                <option value="{{ $sem->id }}" 
                                                                        data-year="{{ $sem->year }}"
                                                                        data-is-resit="{{ $sem->is_resit ? '1' : '0' }}"
                                                                        {{ $sem->id == $subjectData['first_semester_id'] ? 'selected' : '' }}>
                                                                    {{ $sem->title }}@if($sem->is_resit) (Resit)@endif
                                                                </option>
                                                                @endforeach
                                                            </select>
                                                        </td>
                                                        <td>
                                                            @if($subjectData['sections']->count() > 1)
                                                            <select class="form-control form-control-sm quick-section" id="section_{{ $uniqueIdTable }}">
                                                                <option value="0">{{ __('All') }}</option>
                                                                @foreach($subjectData['sections'] as $secIdx => $sec)
                                                                <option value="{{ $sec->id }}" {{ $secIdx === 0 ? 'selected' : '' }}>{{ $sec->title }}</option>
                                                                @endforeach
                                                            </select>
                                                            @else
                                                            <span class="badge badge-light">{{ $subjectData['first_section_title'] }}</span>
                                                            <input type="hidden" id="section_{{ $uniqueIdTable }}" value="{{ $subjectData['first_section_id'] ?? 0 }}">
                                                            @endif
                                                        </td>
                                                        <td>
                                                            <select class="form-control form-control-sm quick-exam-type" id="examtype_{{ $uniqueIdTable }}" required>
                                                                <option value="">{{ __('Select') }}</option>
                                                                @foreach($examTypes as $et)
                                                                <option value="{{ $et->id }}">{{ $et->title }}</option>
                                                                @endforeach
                                                            </select>
                                                        </td>
                                                        <td>
                                                            <button type="button" 
                                                                    class="btn btn-sm btn-success quick-enter-marks"
                                                                    data-faculty="{{ $programData['faculty_id'] }}"
                                                                    data-program="{{ $programData['program_id'] }}"
                                                                    data-session="{{ $currentSession->id ?? '' }}"
                                                                    data-subject="{{ $subjectData['subject_id'] }}"
                                                                    data-unique="{{ $uniqueIdTable }}">
                                                                <i class="fas fa-edit"></i> {{ __('Go') }}
                                                            </button>
                                                        </td>
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            @elseif(($assignedUnfilteredCount ?? 0) > 0 && !($show_assigned_all ?? false) && !isset($selected_subject))
            {{-- Lecturer HAS assigned courses, but all are published (hidden). Offer the toggle. --}}
            <div class="col-sm-12">
                <div class="card border-success">
                    <div class="card-body text-center py-5">
                        <i class="fas fa-check-circle fa-4x text-success mb-3"></i>
                        <h5 class="text-muted">{{ __('All your assigned courses are published') }}</h5>
                        <p class="text-muted mb-3">
                            {{ __('Nothing pending for the current session.') }}
                        </p>
                        <a href="{{ route('admin.exam-marking.index', ['show_assigned_all' => 1]) }}" class="btn btn-primary">
                            <i class="fas fa-eye"></i> {{ __('Show all courses') }}
                        </a>
                    </div>
                </div>
            </div>
            @elseif(isset($myAssignedCourses) && $myAssignedCourses->count() === 0 && !isset($selected_subject))
            <div class="col-sm-12">
                <div class="card border-warning">
                    <div class="card-body text-center py-5">
                        <i class="fas fa-chalkboard fa-4x text-muted mb-3"></i>
                        <h5 class="text-muted">{{ __('No Courses Assigned') }}</h5>
                        <p class="text-muted mb-0">
                            {{ __('No courses assigned to you for the current session.') }}<br>
                            {{ __('Use the filter below to search for courses.') }}
                        </p>
                    </div>
                </div>
            </div>
            @endif

            {{-- Divider --}}
            @if(isset($myAssignedCourses) && $myAssignedCourses->count() > 0)
            <div class="col-sm-12 my-3">
                <div class="d-flex align-items-center">
                    <div class="flex-grow-1 border-bottom"></div>
                    <span class="badge badge-secondary px-4 py-2 mx-3">
                        <i class="fas fa-filter"></i> {{ __('Advanced Filter') }}
                    </span>
                    <div class="flex-grow-1 border-bottom"></div>
                </div>
            </div>
            @endif

            <div class="col-sm-12">
                <div class="card" id="advancedFilterCard">
                    <div class="card-header">
                        <h5>{{ $title }}</h5>

                        @can($access.'-import')
                        <a href="{{ route('admin.exam-attendance.import') }}" class="btn btn-dark btn-sm float-right"><i class="fas fa-upload"></i> {{ __('btn_import') }}</a>
                        @endcan
                    </div>
                    <div class="card-block">
                        <form class="needs-validation" novalidate method="get" action="{{ route($route.'.index') }}" id="advancedFilterForm">
                            <div class="row gx-2">
                                @include('common.inc.subject_search_filter', ['course_duty' => 'marks'])

                                <div class="form-group col-md-3">
                                    <label for="type">{{ __('field_type') }} <span>*</span></label>
                                    <select class="form-control" name="type" id="type" required>
                                        <option value="">{{ __('select') }}</option>
                                        @foreach( $types as $type )
                                        <option value="{{ $type->id }}" @if( $selected_type == $type->id) selected @endif>{{ $type->title }}</option>
                                        @endforeach
                                    </select>

                                    <div class="invalid-feedback">
                                      {{ __('required_field') }} {{ __('field_type') }}
                                    </div>
                                </div>
                                <div class="form-group col-md-3">
                                    <button type="submit" class="btn btn-info btn-filter"><i class="fas fa-search"></i> {{ __('btn_search') }}</button>
                                </div>
                            </div>
                            {{-- Preserve cross-programme toggle state across filter submissions --}}
                            @if($cross_program)
                                <input type="hidden" name="cross_program" value="1">
                            @endif
                        </form>
                    </div>
                </div>
            </div>

            {{-- ================================================================
                 CROSS-PROGRAMME TOGGLE
                 ================================================================ --}}
            @if(isset($rows) && isset($sharing_programs) && $sharing_programs->count() > 1)
            <div class="col-sm-12">
                <div class="card border-info shadow-sm mb-3">
                    <div class="card-block py-3 px-4">
                        <div class="d-flex flex-wrap align-items-center justify-content-between">
                            <div class="d-flex align-items-center">
                                <div class="custom-control custom-switch mr-3">
                                    <input type="checkbox" class="custom-control-input" id="crossProgramToggle"
                                           {{ $cross_program ? 'checked' : '' }}>
                                    <label class="custom-control-label font-weight-bold" for="crossProgramToggle" style="font-size: 14px; cursor: pointer;">
                                        <i class="fas fa-project-diagram text-info"></i>
                                        {{ __('Cross-Programme Marking') }}
                                    </label>
                                </div>
                                <span class="text-muted small">
                                    @if($cross_program)
                                        Marking students from <strong class="text-info">{{ $sharing_programs->count() }} programmes</strong> taking this course
                                    @else
                                        This course is shared by <strong>{{ $sharing_programs->count() }} programmes</strong>@if(isset($group_courses) && $group_courses->count() > 1) ({{ __('course group') }}: {{ $group_courses->pluck('code')->implode(', ') }})@endif &mdash; toggle to mark all
                                    @endif
                                </span>
                            </div>

                            {{-- Sharing Programmes List --}}
                            <div>
                                <button class="btn btn-sm btn-outline-info" type="button" data-bs-toggle="collapse" data-bs-target="#sharingProgramsListMarking">
                                    <i class="fas fa-eye"></i> {{ __('View Programmes') }}
                                </button>
                            </div>
                        </div>

                        <div class="collapse {{ $cross_program ? 'show' : '' }} mt-2" id="sharingProgramsListMarking">
                            <div class="border rounded p-2 bg-light">
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach($sharing_programs as $sp)
                                        <span class="badge {{ $sp->id == $selected_program ? 'badge-primary' : 'badge-light border' }} px-2 py-1" style="font-size: 11px;">
                                            <i class="fas fa-graduation-cap mr-1"></i>
                                            {{ $sp->title }}
                                            @if($sp->faculty)
                                                <small class="text-muted">({{ Str::limit($sp->faculty->title, 15) }})</small>
                                            @endif
                                            @if($sp->id == $selected_program)
                                                <i class="fas fa-check-circle ml-1"></i>
                                            @endif
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                            @if($cross_program)
                                <div class="mt-2 small">
                                    <i class="fas fa-info-circle text-info"></i>
                                    Cross-programme mode is <strong>active</strong>. Students from all {{ $sharing_programs->count() }} programmes are shown below, grouped by programme.
                                    Marks entered here apply across all sharing programmes.
                                </div>
                            @endif
                            @if(isset($group_courses) && $group_courses->count() > 1)
                                <div class="mt-2 small">
                                    <i class="fas fa-link text-info"></i>
                                    {{ __('This course is in a course group. Each programme takes it under its own code:') }}
                                    @foreach($group_courses as $gc)
                                        <span class="badge badge-light border" style="font-family:monospace">{{ $gc->code }}</span>
                                    @endforeach
                                    {{ __("Each student's mark is saved on their own course, so credits and transcripts stay per programme. Every course needs its own mark distribution.") }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
            @elseif(isset($rows) && isset($sharing_programs) && $sharing_programs->count() == 1)
            <div class="col-sm-12">
                <div class="alert alert-light border mb-3 py-2 px-3" style="font-size: 13px;">
                    <i class="fas fa-lock"></i> This course is exclusive to <strong>{{ $sharing_programs->first()->title }}</strong>
                    &mdash; cross-programme toggle is not available.
                </div>
            </div>
            @endif

            @php $isFinalExamPanel = (bool) optional($selected_exam_type)->is_final; @endphp
            @if(isset($rows) && count($rows) > 0 && !$isFinalExamPanel)
            <div class="col-sm-12">
                <div class="card border-info">
                    <div class="card-header bg-light py-2">
                        <i class="fas fa-user-clock text-info"></i> <strong>{{ __('Attendance Migration') }}</strong>
                        <small class="text-muted ml-2">{{ __('Bulk-record class attendance for CA: set the date range and total classes held, then type the classes each student attended in the table below.') }}</small>
                    </div>
                    <div class="card-block p-3">
                        @php
                            $unrecorded = count($attendance_unrecorded ?? []);
                            $attCounts = collect($attendance_counts ?? []);
                            $attCounting = $attCounts->where('weight', '>', 0);
                            $attNotCounting = $attCounts->where('weight', '<=', 0);
                            $fmtW = fn ($w) => rtrim(rtrim(number_format((float) $w, 2), '0'), '.');
                            $countingLabel = $attCounting->pluck('weight')->map($fmtW)->unique()->implode(' ' . __('or') . ' ');
                        @endphp
                        {{-- Does attendance count toward the mark? Each programme's mark distribution says. --}}
                        @if($attCounts->isNotEmpty())
                        <div class="mb-3 small" id="attendance-counts">
                            @if($attNotCounting->isEmpty())
                                <div><i class="fas fa-check-circle text-success"></i> <strong>{{ __('Attendance counts toward the mark: :w% of it.', ['w' => $countingLabel]) }}</strong>
                                    {{ __('A student who attends every class gets all :w.', ['w' => $countingLabel]) }}</div>
                            @elseif($attCounting->isEmpty())
                                <div><i class="fas fa-info-circle text-info"></i> <strong>{{ __('Attendance does not count toward the mark for this course.') }}</strong>
                                    {{ __('Its mark distribution gives attendance 0%. Recording it is optional: it is kept in the attendance register and can still decide who may sit the final exam.') }}</div>
                            @else
                                @foreach($attCounting as $c)
                                <div><i class="fas fa-check-circle text-success"></i> <strong>{{ __('Counts for :w% of the mark', ['w' => $fmtW($c['weight'])]) }}</strong>
                                    &mdash; {{ implode(', ', $c['programs']) }} ({{ trans_choice('{1} 1 student|[2,*] :count students', $c['students'], ['count' => $c['students']]) }})</div>
                                @endforeach
                                @foreach($attNotCounting as $c)
                                <div><i class="fas fa-minus-circle text-muted"></i> <strong>{{ __('Not counted in the mark') }}</strong>
                                    &mdash; {{ implode(', ', $c['programs']) }} ({{ trans_choice('{1} 1 student|[2,*] :count students', $c['students'], ['count' => $c['students']]) }}):
                                    {{ __('their mark distribution gives attendance 0%. It is still recorded for the register and exam eligibility.') }}</div>
                                @endforeach
                            @endif
                        </div>
                        @endif
                        @if($unrecorded)
                        <div class="alert alert-warning py-2 mb-3" id="attendance-unrecorded" role="alert">
                            <i class="fas fa-exclamation-triangle"></i>
                            <strong>{{ trans_choice('{1} No attendance is recorded for 1 student on this sheet.|[2,*] No attendance is recorded for :count students on this sheet.', $unrecorded, ['count' => $unrecorded]) }}</strong>
                            {{ __('Attendance counts for :w% of their mark: without it they get 0 of the :w. Set the dates and total classes below and type the classes each student attended, or take attendance in the register.', ['w' => $countingLabel !== '' ? $countingLabel : rtrim(rtrim(number_format((float) $attendance_weight, 2), '0'), '.')]) }}
                        </div>
                        @endif
                        {{-- These inputs belong to the marks form (#marksForm) so the single
                             Update/Save button saves marks AND attendance together. --}}
                        <div class="row align-items-end">
                            <div class="col-md-3 form-group mb-2">
                                <label class="mb-1">{{ __('Start Date') }}</label>
                                <input type="date" name="start_date" id="att_start_date" form="marksForm" class="form-control" value="{{ $mig_start_date ?? '' }}">
                            </div>
                            <div class="col-md-3 form-group mb-2">
                                <label class="mb-1">{{ __('End Date') }}</label>
                                <input type="date" name="end_date" id="att_end_date" form="marksForm" class="form-control" value="{{ $mig_end_date ?? '' }}">
                            </div>
                            <div class="col-md-3 form-group mb-2">
                                <label class="mb-1">{{ __('Total Classes') }}</label>
                                <input type="number" name="total_classes" id="att_total_classes" form="marksForm" class="form-control" min="1" value="{{ $mig_total_classes ?? '' }}">
                            </div>
                            <div class="col-md-3 form-group mb-2">
                                <label class="mb-1">{{ __('Attendance Weight') }}</label>
                                <input type="text" class="form-control" value="{{ $attendance_weight_label ?? ($attendance_weight ?? 0) }}" readonly title="{{ !empty($attendance_weight_label) ? __('Depends on the student\'s programme (mark distribution)') : __('From mark distribution (result contribution)') }}">
                            </div>
                        </div>
                        <small class="text-muted d-block">
                            <i class="fas fa-info-circle"></i>
                            {{ (float) ($attendance_weight ?? 0) > 0 ? '' : __('Optional:') }} {{ __('To also record attendance, set the dates + total classes and type the classes each student attended below, then click Submit marks: it saves marks and attendance together. Save draft keeps them here without recording them. Absences = Total Classes − Classes attended; records are placed on real class days from the timetable when available. Saving REPLACES the student\'s entire attendance for this subject; students left blank are untouched.') }}
                        </small>
                    </div>
                </div>
            </div>
            @endif

            <div class="col-sm-12">
                <div class="card">
                    <form id="marksForm" class="needs-validation" novalidate action="{{ route($route.'.store') }}" method="post" enctype="multipart/form-data">
                    @csrf
                    @if($cross_program)
                        <input type="hidden" name="cross_program" value="1">
                    @endif
                    {{-- Filters carried so the save can return to this exact screen and bundle attendance --}}
                    <input type="hidden" name="faculty" value="{{ $selected_faculty }}">
                    <input type="hidden" name="program" value="{{ $selected_program }}">
                    <input type="hidden" name="session" value="{{ $selected_session }}">
                    <input type="hidden" name="semester" value="{{ $selected_semester }}">
                    <input type="hidden" name="section" value="{{ $selected_section }}">
                    <input type="hidden" name="subject" value="{{ $selected_subject }}">
                    <input type="hidden" name="type" value="{{ $selected_type }}">
                    <input type="hidden" name="exam_type" value="{{ $selected_type }}">

                    @if(isset($rows))
                    @php
                        $isFinalExam = (bool) optional($selected_exam_type)->is_final;
                        $firstRow = head($rows);
                        // each student's exam is out of its weight in their programme's distribution:
                        // one sheet can mix them (e.g. CA out of 40 for one programme, 30 for another)
                        $outOfs = collect($rows)->map(fn ($r) => $r->outOf())->filter(fn ($v) => $v !== null);
                        $maxMarks = $outOfs->isNotEmpty() ? $outOfs->max() : null;
                        $outOfLabel = \App\Models\Exam::outOfLabel($rows);
                        $mixedOutOf = $outOfs->map(fn ($v) => round($v, 2))->unique()->count() > 1;
                        $hasRows = count($rows) > 0;
                    @endphp

                    @if($hasRows)
                    @can('subject-marking-unlock')
                    <div class="card-header border-bottom-0 pb-0">
                        <button type="button" class="btn btn-warning btn-sm" id="btn-bulk-unlock" style="display: none;">
                            <i class="fas fa-unlock"></i> Bulk Unlock
                        </button>
                    </div>
                    @endcan
                    <div class="card-block">
                        <!-- [ Data table ] start -->
                        {{-- The band and the table are partials now: this view was
                             1,922 lines and the table alone was 156 of them. --}}
                        @include('admin.exam.partials.marking_band', [
                            'subjectTitle' => optional(optional($firstRow)->subject)->title
                                ?? optional(optional($firstRow)->subject)->code,
                        ])

                        @include('admin.exam.partials.marking_deadline')

                        @include('admin.exam.partials.marking_table')
                    </div>

                    <div class="exm-actions">
                        @if(count($closed_exams) < count($rows))
                        <button type="button" class="exm-btn" id="btnSaveDraft" data-url="{{ route('admin.exam-marking.draft') }}"
                                data-saving="{{ __('Saving…') }}"
                                data-refused="{{ __('Not kept:') }}"
                                data-failed="{{ __('The draft was not saved. Check your connection and try again; what you typed is still here.') }}">
                            <i class="far fa-save"></i> {{ __('Save draft') }}
                        </button>
                        <button type="button" class="exm-btn exm-btn-main" id="btnShowConfirmModal">
                            <i class="fas fa-check"></i> {{ __('Submit marks') }}
                        </button>
                        @endif
                        <span id="exmDraftState" class="exm-count-ok" role="status"></span>

                        <div class="exm-right">
                            {{-- The inline red message per field already exists; this is
                                 the count, so nothing is missed in a list of 88. --}}
                            <span id="exmOutOfRange" class="exm-count-ok"
                                  data-label="{{ __('exam_out_of_range') }}"></span>
                        </div>
                    </div>

                    @include('admin.exam.partials.marking_aids')
                    @include('admin.exam.partials.marking_draft')
                    @else
                    <div class="card-block">
                        <h5>{{ __('no_result_found') }}</h5>
                    </div>
                    @endif
                    @endif
                    </form>
                </div>
            </div>
            
            {{-- Submission Logs Section --}}
            @if(isset($submissionLogs) && $submissionLogs->count() > 0)
            <div class="col-sm-12 mt-4">
                <div class="card border-primary shadow-sm">
                    <div class="card-header bg-gradient-primary text-white d-flex justify-content-between align-items-center">
                        <h5 class="mb-0 text-white">
                            <i class="fas fa-history"></i> {{ __('Submission Logs') }}
                        </h5>
                        <span class="badge badge-light text-primary">{{ $submissionLogs->count() }} {{ __('Sessions') }}</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="accordion" id="submissionLogsAccordion">
                            @foreach($submissionLogs as $sessionKey => $logs)
                            @php 
                                $firstLog = $logs->first(); 
                                $sessionTime = $firstLog->created_at->format('d M Y, h:i A');
                                $userName = $firstLog->user_name;
                                $logCount = $logs->count();
                            @endphp
                            <div class="card mb-0 border-0 border-bottom">
                                <div class="card-header bg-light p-3" id="heading-{{ $loop->index }}" style="cursor: pointer;" data-bs-toggle="collapse" data-bs-target="#collapse-{{ $loop->index }}" aria-expanded="false" aria-controls="collapse-{{ $loop->index }}">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center">
                                            <div class="mr-3 bg-primary text-white rounded-circle d-flex align-items-center justify-content-center" style="width: 40px; height: 40px;">
                                                <i class="fas fa-user"></i>
                                            </div>
                                            <div>
                                                <h6 class="mb-1 text-dark font-weight-bold">{{ $userName }}</h6>
                                                <small class="text-muted"><i class="far fa-clock"></i> {{ $sessionTime }}</small>
                                            </div>
                                        </div>
                                        <div>
                                            <span class="badge badge-success px-3 py-2 mr-2">{{ $logCount }} {{ __('marks updated') }}</span>
                                            <i class="fas fa-chevron-down text-muted"></i>
                                        </div>
                                    </div>
                                </div>

                                <div id="collapse-{{ $loop->index }}" class="collapse" aria-labelledby="heading-{{ $loop->index }}" data-bs-parent="#submissionLogsAccordion" data-parent="#submissionLogsAccordion">
                                    <div class="card-body p-0">
                                        <div class="table-responsive">
                                            <table class="table table-sm table-striped table-hover mb-0">
                                                <thead class="thead-dark">
                                                    <tr>
                                                        <th style="width: 5%;">#</th>
                                                        <th style="width: 25%;">{{ __('Student') }}</th>
                                                        <th style="width: 15%;">{{ __('Matricule') }}</th>
                                                        <th style="width: 20%;" class="text-center">{{ __('Old Mark') }}</th>
                                                        <th style="width: 20%;" class="text-center">{{ __('New Mark') }}</th>
                                                        <th style="width: 15%;">{{ __('Action') }}</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($logs as $index => $log)
                                                    @php
                                                        $changes = $log->differences();
                                                        $oldMark = $changes['achieve_marks']['old'] ?? '-';
                                                        $newMark = $changes['achieve_marks']['new'] ?? '-';
                                                        $student = $log->auditable->studentEnroll->student ?? null;
                                                        $studentName = $student ? $student->first_name . ' ' . $student->last_name : 'Unknown';
                                                        $matricule = $log->auditable->studentEnroll->matricule ?? 'N/A';
                                                        
                                                        $actionBadge = 'badge-primary';
                                                        $actionText = 'Updated';
                                                        if ($oldMark === null || $oldMark === '-') {
                                                            $actionBadge = 'badge-success';
                                                            $actionText = 'Added';
                                                        } elseif ($newMark > $oldMark) {
                                                            $actionBadge = 'badge-info';
                                                            $actionText = 'Increased';
                                                        } elseif ($newMark < $oldMark) {
                                                            $actionBadge = 'badge-warning';
                                                            $actionText = 'Decreased';
                                                        }
                                                    @endphp
                                                    <tr>
                                                        <td class="align-middle">{{ $index + 1 }}</td>
                                                        <td class="align-middle">{{ $studentName }}</td>
                                                        <td class="align-middle"><span class="badge badge-light border">{{ $matricule }}</span></td>
                                                        <td class="text-center align-middle">
                                                            <span class="badge badge-secondary" style="font-size: 13px;">{{ $oldMark }}</span>
                                                        </td>
                                                        <td class="text-center align-middle">
                                                            <i class="fas fa-arrow-right text-muted mx-2" style="font-size: 10px;"></i>
                                                            <span class="badge {{ $actionBadge }}" style="font-size: 13px;">{{ $newMark }}</span>
                                                        </td>
                                                        <td class="align-middle"><span class="badge {{ $actionBadge }}">{{ $actionText }}</span></td>
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
            @endif

        </div>
        <!-- [ Main Content ] end -->
    </div>
</div>
<!-- End Content-->

@if(isset($rows) && count($rows) > 0 && !((bool) optional($selected_exam_type)->is_final))
<script>
(function(){
    var attWeight = {{ $attendance_weight ?? 0 }};
    function recalcAttScores(){
        var totalEl = document.getElementById('att_total_classes');
        var T = totalEl ? parseFloat(totalEl.value) : NaN;
        document.querySelectorAll('.att-of-total').forEach(function(el){ el.textContent = (!isNaN(T) && T > 0) ? '/ ' + T : ''; });
        document.querySelectorAll('.att-present').forEach(function(inp){
            var enroll = inp.getAttribute('data-enroll');
            var span = document.querySelector('.att-score[data-enroll="' + enroll + '"]');
            // each student's own attendance weight (their programme's distribution)
            var w = parseFloat(inp.getAttribute('data-weight'));
            if(isNaN(w)){ w = attWeight; }
            if(!isNaN(T) && T > 0){ inp.setAttribute('max', T); } else { inp.removeAttribute('max'); }
            var P = parseFloat(inp.value);
            var bad = inp.value !== '' && (isNaN(P) || P < 0 || Math.floor(P) !== P || (!isNaN(T) && T > 0 && P > T));
            inp.classList.toggle('is-invalid', bad);
            inp.title = bad ? "{{ __('Cannot be more than the classes held') }} (" + T + ")" : "{{ __('How many of the classes held the student attended. Blank: nothing recorded.') }}";
            if(!span){ return; }
            if(w <= 0){ return; } // the student's programme gives attendance no marks: the cell says "Not counted"
            if(inp.value === ''){ span.textContent = '–'; return; } // blank records nothing
            if(isNaN(T) || T <= 0 || bad){ span.textContent = '?'; return; }
            var score = w * P / T; // attended / held x the weight
            span.textContent = (Math.round(score * 100) / 100);
        });
    }
    document.addEventListener('input', function(e){
        if(e.target && (e.target.classList.contains('att-present') || e.target.id === 'att_total_classes')){
            recalcAttScores();
        }
    });
    recalcAttScores();
})();
</script>
@endif

<!-- Confirmation Modal -->
@if(isset($rows) && count($rows) > 0)
<div class="modal fade" id="confirmMarksModal" tabindex="-1" role="dialog" aria-labelledby="confirmMarksModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="confirmMarksModalLabel">
                    <i class="fas fa-edit"></i> Confirm Marks Submission
                </h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <!-- Exam Details Section -->
                <div class="card mb-3 border-primary">
                    <div class="card-header bg-light">
                        <h6 class="mb-0"><i class="fas fa-info-circle text-primary"></i> Exam Details</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <p class="mb-2"><strong><i class="fas fa-book"></i> Subject:</strong> 
                                    <span class="badge badge-info">
                                        {{ $firstRow->subject->code ?? '' }} - {{ $firstRow->subject->title ?? '' }}
                                    </span>
                                </p>
                                <p class="mb-2"><strong><i class="fas fa-file-alt"></i> Exam Type:</strong>
                                    <span class="badge {{ $isFinalExam ? 'badge-danger' : 'badge-warning' }}">
                                        {{ $firstRow->type->title ?? '' }}
                                        @if($isFinalExam) (Final Exam) @endif
                                    </span>
                                </p>
                            </div>
                            <div class="col-md-6">
                                <p class="mb-2"><strong><i class="fas fa-calendar-alt"></i> Session:</strong>
                                    {{ $firstRow->studentEnroll->session->title ?? 'N/A' }}
                                </p>
                                <p class="mb-2"><strong><i class="fas fa-star"></i> Maximum Marks:</strong> 
                                    <span class="badge badge-dark">{{ $outOfLabel }}</span>
                                </p>
                                @if($cross_program)
                                <p class="mb-2">
                                    <span class="badge badge-info"><i class="fas fa-project-diagram"></i> Cross-Programme Mode</span>
                                    <small class="text-muted">({{ $sharing_programs->count() }} programmes)</small>
                                </p>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Marks Summary Section -->
                <div class="card mb-3 border-success">
                    <div class="card-header bg-light">
                        <h6 class="mb-0"><i class="fas fa-chart-bar text-success"></i> Marks Summary</h6>
                    </div>
                    <div class="card-body">
                        <div class="row text-center">
                            <div class="col-md-3">
                                <div class="p-3 bg-light rounded">
                                    <h3 class="mb-0 text-primary" id="totalStudents">0</h3>
                                    <small class="text-muted">Total Students</small>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 bg-success text-white rounded">
                                    <h3 class="mb-0" id="markedCount">0</h3>
                                    <small>Marks Entered</small>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 bg-secondary text-white rounded">
                                    <h3 class="mb-0" id="unmarkedCount">0</h3>
                                    <small>Not Entered</small>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="p-3 bg-info text-white rounded">
                                    <h3 class="mb-0" id="averageMarks">0</h3>
                                    <small>Average</small>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Completion Progress Bar -->
                        <div class="mt-3">
                            <div class="d-flex justify-content-between mb-1">
                                <span>Completion Rate</span>
                                <span id="completionRate">0%</span>
                            </div>
                            <div class="progress" style="height: 20px;">
                                <div class="progress-bar bg-success" role="progressbar" id="completionProgressBar" style="width: 0%"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Performance Distribution Section -->
                <div class="card mb-3 border-info">
                    <div class="card-header bg-light">
                        <h6 class="mb-0"><i class="fas fa-chart-pie text-info"></i> Performance Distribution</h6>
                    </div>
                    <div class="card-body">
                        <div class="row text-center">
                            <div class="col-md-4">
                                <div class="p-2 border rounded border-success">
                                    <h4 class="mb-0 text-success" id="passCount">0</h4>
                                    <small class="text-muted">Pass (≥50%)</small>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2 border rounded border-danger">
                                    <h4 class="mb-0 text-danger" id="failCount">0</h4>
                                    <small class="text-muted">Fail (&lt;50%)</small>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2 border rounded">
                                    <h4 class="mb-0 text-primary" id="passRate">0%</h4>
                                    <small class="text-muted">Pass Rate</small>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Marks Range Distribution -->
                        <div class="mt-3">
                            <small class="text-muted d-block mb-2">Marks Range Distribution:</small>
                            <div class="d-flex justify-content-between" style="font-size: 12px;">
                                <div class="text-center px-1">
                                    <div class="badge badge-success" id="rangeExcellent">0</div>
                                    <div>80-100%</div>
                                </div>
                                <div class="text-center px-1">
                                    <div class="badge badge-primary" id="rangeGood">0</div>
                                    <div>60-79%</div>
                                </div>
                                <div class="text-center px-1">
                                    <div class="badge badge-info" id="rangeAverage">0</div>
                                    <div>50-59%</div>
                                </div>
                                <div class="text-center px-1">
                                    <div class="badge badge-warning" id="rangePoor">0</div>
                                    <div>40-49%</div>
                                </div>
                                <div class="text-center px-1">
                                    <div class="badge badge-danger" id="rangeFail">0</div>
                                    <div>0-39%</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Highest & Lowest Marks -->
                <div class="row mb-3">
                    <div class="col-md-6">
                        <div class="card border-success h-100">
                            <div class="card-body text-center py-2">
                                <i class="fas fa-trophy text-warning fa-2x mb-2"></i>
                                <h4 class="mb-0 text-success" id="highestMarks">--</h4>
                                <small class="text-muted">Highest Marks</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card border-danger h-100">
                            <div class="card-body text-center py-2">
                                <i class="fas fa-arrow-down text-danger fa-2x mb-2"></i>
                                <h4 class="mb-0 text-danger" id="lowestMarks">--</h4>
                                <small class="text-muted">Lowest Marks</small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Attendance summary (only when an attendance migration is bundled) -->
                <div class="card border-info mb-3" id="confirmAttendanceBlock" style="display:none;">
                    <div class="card-header bg-light py-2">
                        <i class="fas fa-user-clock text-info"></i> <strong>{{ __('Attendance to be saved') }}</strong>
                    </div>
                    <div class="card-body py-2">
                        <div class="row text-center">
                            <div class="col-4"><small class="text-muted d-block">{{ __('Date Range') }}</small><span id="confirmAttRange">--</span></div>
                            <div class="col-4"><small class="text-muted d-block">{{ __('Total Classes') }}</small><span id="confirmAttTotal">--</span></div>
                            <div class="col-4"><small class="text-muted d-block">{{ __('Students') }}</small><span id="confirmAttStudents">--</span></div>
                        </div>
                        <p class="mb-0 small text-danger mt-2"><i class="fas fa-exclamation-triangle"></i> {{ __('This replaces each listed student\'s entire attendance for this subject.') }}</p>
                    </div>
                </div>

                <!-- Confirmation Notice -->
                <div class="alert alert-warning mb-0">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-exclamation-circle fa-2x mr-3"></i>
                        <div>
                            <strong>Please Review Before Submitting!</strong>
                            <p class="mb-0 small">{{ __('Submitted marks are locked: only the office can open them again. Not finished? Cancel and use Save draft.') }}</p>
                            <p class="mb-0 small" id="confirmOpenNote" style="display:none"><strong></strong></p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <i class="fas fa-times"></i> Cancel
                </button>
                <button type="button" class="btn btn-success" id="btnConfirmSubmit">
                    <i class="fas fa-check"></i> Confirm & Submit Marks
                </button>
            </div>
        </div>
    </div>
</div>
@endif

{{-- ══════════════════════════════════════════════════════════════
     SUCCESS MODAL – shown after marks are saved via session flash
     ══════════════════════════════════════════════════════════════ --}}
@if(session('marks_saved'))
@php $saved = session('marks_saved'); @endphp
<div class="modal fade" id="marksSavedModal" tabindex="-1" role="dialog" aria-labelledby="marksSavedModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content border-success">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="marksSavedModalLabel">
                    <i class="fas fa-check-circle"></i> Marks Submitted Successfully
                </h5>
                <button type="button" class="close text-white" data-bs-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body text-center py-4">
                {{-- Animated checkmark --}}
                <div class="mb-3">
                    <div style="width:80px;height:80px;border-radius:50%;background:#28a745;display:inline-flex;align-items:center;justify-content:center;">
                        <i class="fas fa-check fa-3x text-white"></i>
                    </div>
                </div>

                <h4 class="text-success mb-3">{{ ($saved['open'] ?? 0) > 0 ? __('Submitted') : 'All Done!' }}</h4>

                <p class="mb-2" style="font-size:16px;">
                    <strong>{{ $saved['count'] }}</strong> mark(s) have been saved and locked.
                </p>
                @if(($saved['open'] ?? 0) > 0)
                <p class="mb-2">
                    {{ trans_choice('{1} 1 student still has no mark. Their box is open: come back and submit it.|[2,*] :count students still have no mark. Their boxes are open: come back and submit them.', $saved['open'], ['count' => $saved['open']]) }}
                </p>
                @endif

                <div class="card bg-light border-0 mx-auto" style="max-width:360px;">
                    <div class="card-body py-2 px-3 text-left" style="font-size:14px;">
                        <p class="mb-1"><i class="fas fa-book text-primary mr-1"></i> <strong>Subject:</strong> {{ $saved['subject'] }}</p>
                        <p class="mb-0"><i class="fas fa-file-alt text-info mr-1"></i> <strong>Exam Type:</strong> {{ $saved['type'] }}</p>
                    </div>
                </div>

                @if($saved['blocked'] > 0)
                <div class="alert alert-warning mt-3 mb-0 py-2 small">
                    <i class="fas fa-exclamation-triangle"></i>
                    {{ $saved['blocked'] }} student(s) were skipped because their exam IDs are missing.
                </div>
                @endif
            </div>
            <div class="modal-footer justify-content-center">
                <button type="button" class="btn btn-success px-4" data-bs-dismiss="modal">
                    <i class="fas fa-thumbs-up"></i> OK
                </button>
            </div>
        </div>
    </div>
</div>
@endif

@endsection

@section('page_js')
<script type="text/javascript">
    (function ($) {
        "use strict";

        // ========== SUCCESS MODAL (auto-show after marks saved) ==========
        @if(session('marks_saved'))
        $(function() {
            $('#marksSavedModal').modal('show');
        });
        @endif

        // ========== CROSS-PROGRAMME TOGGLE ==========
        $('#crossProgramToggle').on('change', function() {
            var url = new URL(window.location.href);
            if ($(this).is(':checked')) {
                url.searchParams.set('cross_program', '1');
            } else {
                url.searchParams.delete('cross_program');
            }
            // Show loading indicator
            $(this).closest('.card').find('.card-block, .card-body').css('opacity', '0.5');
            window.location.href = url.toString();
        });
        
        // Toggle collapse icon for My Courses section
        $('#myCoursesCollapse').on('shown.bs.collapse', function () {
            $('#collapseIcon').removeClass('fa-chevron-down').addClass('fa-chevron-up');
        }).on('hidden.bs.collapse', function () {
            $('#collapseIcon').removeClass('fa-chevron-up').addClass('fa-chevron-down');
        });

        // Program dropdown filter
        $('#quickProgramSelector').on('change', function() {
            var selectedValue = $(this).val();
            
            if (selectedValue === 'all') {
                // Show all programs
                $('.program-section').show();
            } else {
                // Hide all, then show only selected
                $('.program-section').hide();
                $('.program-section[data-program-index="' + selectedValue + '"]').show();
            }
        });

        // View toggle (Cards vs Table)
        $('#viewCards').on('click', function() {
            $(this).addClass('active');
            $('#viewTable').removeClass('active');
            $('.course-cards-view').removeClass('d-none');
            $('.course-table-view').addClass('d-none');
        });

        $('#viewTable').on('click', function() {
            $(this).addClass('active');
            $('#viewCards').removeClass('active');
            $('.course-table-view').removeClass('d-none');
            $('.course-cards-view').addClass('d-none');
        });

        // Year narrows the semester list on each card.
        //
        // Was a local copy that narrowed with $option.hide(). Hiding an
        // <option> does nothing in Safari or on iOS, so hidden semesters
        // stayed selectable there; the module rebuilds the list instead.
        SemesterYearSelect.bindCards();

        // Quick Enter Marks button handler - Auto-populate filter and submit
        $(document).on('click', '.quick-enter-marks', function(e) {
            e.preventDefault();
            
            var btn = $(this);
            var uniqueId = btn.data('unique');
            var faculty = btn.data('faculty');
            var program = btn.data('program');
            var session = btn.data('session');
            var subject = btn.data('subject');
            
            // Get selected values from dropdowns
            var semester = $('#semester_' + uniqueId).val();
            var section = $('#section_' + uniqueId).val() || $('#section_' + uniqueId).attr('value') || 0;
            var examType = $('#examtype_' + uniqueId).val();
            
            // Validate exam type selection
            if (!examType || examType === '') {
                // Highlight the exam type dropdown
                $('#examtype_' + uniqueId).addClass('is-invalid').focus();
                
                // Show a tooltip/popover message
                var $examSelect = $('#examtype_' + uniqueId);
                $examSelect.tooltip({
                    title: '{{ __("Please select an Exam Type first") }}',
                    placement: 'top',
                    trigger: 'manual'
                }).tooltip('show');
                
                setTimeout(function() {
                    $examSelect.tooltip('hide');
                }, 3000);
                
                return false;
            }
            
            // Show loading indicator on button
            var originalHtml = btn.html();
            btn.html('<i class="fas fa-spinner fa-spin"></i> {{ __("Loading...") }}').prop('disabled', true);
            
            // Build URL directly and navigate (more reliable than AJAX + form submit)
            var baseUrl = "{{ route('admin.exam-marking.index') }}";
            var params = new URLSearchParams({
                faculty: faculty,
                program: program,
                session: session,
                semester: semester,
                section: section,
                subject: subject,
                type: examType
            });
            
            // Navigate directly to the URL
            window.location.href = baseUrl + '?' + params.toString();
        });

        // Function to populate advanced filter dropdowns
        function populateAdvancedFilter(faculty, program, session, semester, section, subject, examType, callback) {
            // Set faculty and trigger change to load programs
            $('#faculty').val(faculty);
            
            // Load programs for selected faculty
            $.ajax({
                type: 'POST',
                url: "{{ route('filter-program') }}",
                data: {
                    _token: '{{ csrf_token() }}',
                    faculty: faculty
                },
                success: function(response) {
                    $('option', '#program').remove();
                    $('#program').append('<option value="">{{ __("select") }}</option>');
                    $.each(response, function() {
                        var selected = (this.id == program) ? 'selected' : '';
                        $('#program').append('<option value="' + this.id + '" ' + selected + '>' + this.title + '</option>');
                    });
                    
                    // Load sessions for selected program
                    loadSessions(program, session, semester, section, subject, examType, callback);
                }
            });
        }

        function loadSessions(program, sessionId, semester, section, subject, examType, callback) {
            $.ajax({
                type: 'POST',
                url: "{{ route('filter-session') }}",
                data: {
                    _token: '{{ csrf_token() }}',
                    program: program
                },
                success: function(response) {
                    $('option', '#session').remove();
                    $('#session').append('<option value="">{{ __("select") }}</option>');
                    $.each(response, function() {
                        var selected = (this.id == sessionId) ? 'selected' : '';
                        $('#session').append('<option value="' + this.id + '" ' + selected + '>' + this.title + '</option>');
                    });
                    
                    // Load semesters
                    loadSemesters(program, semester, section, subject, examType, callback);
                }
            });
        }

        function loadSemesters(program, semesterId, section, subject, examType, callback) {
            $.ajax({
                type: 'POST',
                url: "{{ route('filter-semester') }}",
                data: {
                    _token: '{{ csrf_token() }}',
                    program: program
                },
                success: function(response) {
                    $('option', '#semester').remove();
                    $('#semester').append('<option value="0">{{ __("all") }}</option>');
                    $.each(response, function() {
                        var selected = (this.id == semesterId) ? 'selected' : '';
                        $('#semester').append('<option value="' + this.id + '" ' + selected + '>' + this.title + '</option>');
                    });
                    
                    // Load sections
                    loadSections(program, semesterId, section, subject, examType, callback);
                }
            });
        }

        function loadSections(program, semester, sectionId, subject, examType, callback) {
            $.ajax({
                type: 'POST',
                url: "{{ route('filter-section') }}",
                data: {
                    _token: '{{ csrf_token() }}',
                    program: program,
                    semester: semester
                },
                success: function(response) {
                    $('option', '#section').remove();
                    $('#section').append('<option value="0">{{ __("all") }}</option>');
                    $.each(response, function() {
                        var selected = (this.id == sectionId) ? 'selected' : '';
                        $('#section').append('<option value="' + this.id + '" ' + selected + '>' + this.title + '</option>');
                    });
                    
                    // Load subjects
                    loadSubjects(program, $('#session').val(), subject, examType, callback);
                }
            });
        }

        function loadSubjects(program, session, subjectId, examType, callback) {
            $.ajax({
                type: 'POST',
                url: "{{ route('filter-techer-subject') }}",
                data: {
                    _token: '{{ csrf_token() }}',
                    program: program,
                    session: session,
                    duty: 'marks'
                },
                success: function(response) {
                    $('option', '#subject').remove();
                    $('#subject').append('<option value="">{{ __("select") }}</option>');
                    
                    var foundSubject = false;
                    $.each(response, function() {
                        var isSelected = (parseInt(this.id) === parseInt(subjectId));
                        if (isSelected) foundSubject = true;
                        var selected = isSelected ? 'selected' : '';
                        var text = this.code ? (this.code + ' - ' + this.title) : this.title;
                        $('#subject').append('<option value="' + this.id + '" ' + selected + '>' + text + '</option>');
                    });
                    
                    // Explicitly set the subject value and trigger change
                    if (subjectId && foundSubject) {
                        $('#subject').val(subjectId).trigger('change');
                        console.log('Subject set to:', subjectId, 'Found:', foundSubject);
                    } else {
                        console.log('Subject NOT found in dropdown. ID:', subjectId, 'Response count:', response.length);
                    }
                    
                    // Set exam type
                    $('#type').val(examType);
                    
                    // Small delay to ensure DOM is updated before form submission
                    setTimeout(function() {
                        // Execute callback
                        if (typeof callback === 'function') {
                            callback();
                        }
                    }, 100);
                }
            });
        }

        // Remove invalid class when exam type is selected
        $(document).on('change', '.quick-exam-type', function() {
            $(this).removeClass('is-invalid').tooltip('hide');
        });

        // Maximum marks value
        var maxMarksValue = {{ $maxMarks ?? 100 }};
        var mixedOutOf = {{ !empty($mixedOutOf) ? 'true' : 'false' }};
        
        // Real-time validation for marks input
        $(document).on('input change', 'input[name^="marks["]', function() {
            var $input = $(this);
            var value = parseFloat($input.val());
            var maxMarks = parseFloat($input.attr('data-v-max'));
            var minMarks = parseFloat($input.attr('data-v-min'));
            
            // Remove any previous error styling
            $input.removeClass('is-invalid');
            $input.siblings('.invalid-feedback').remove();
            
            if ($input.val() !== '') {
                if (isNaN(value)) {
                    $input.addClass('is-invalid');
                    $input.after('<div class="invalid-feedback" style="display: block;">Please enter a valid number</div>');
                } else if (value < minMarks) {
                    $input.addClass('is-invalid');
                    $input.after('<div class="invalid-feedback" style="display: block;">Marks cannot be less than ' + minMarks + '</div>');
                } else if (value > maxMarks) {
                    $input.addClass('is-invalid');
                    $input.after('<div class="invalid-feedback" style="display: block;">Marks cannot be greater than ' + maxMarks + '</div>');
                }
            }
        });
        
        // Show confirmation modal
        $("#btnShowConfirmModal").on('click', function(e) {
            e.preventDefault();
            
            // First validate all inputs
            var isValid = true;
            var errorMessages = [];
            
            
            $('input[name^="marks["]').each(function() {
                var $input = $(this);
                
                if ($input.is(':disabled')) {
                    return true;
                }
                
                var value = parseFloat($input.val());
                var maxMarks = parseFloat($input.attr('data-v-max'));
                var minMarks = parseFloat($input.attr('data-v-min'));
                
                if ($input.val() !== '') {
                    if (isNaN(value)) {
                        isValid = false;
                        errorMessages.push('Please enter valid numbers for all marks');
                        $input.addClass('is-invalid');
                    } else if (value < minMarks) {
                        isValid = false;
                        errorMessages.push('Marks cannot be less than ' + minMarks);
                        $input.addClass('is-invalid');
                    } else if (value > maxMarks) {
                        isValid = false;
                        errorMessages.push('Marks cannot be greater than ' + maxMarks);
                        $input.addClass('is-invalid');
                    }
                }
            });

            // classes attended: whole numbers, no more than the classes held
            var heldTotal = parseFloat($('#att_total_classes').val());
            $('input.att-present').each(function() {
                var v = $(this).val();
                if (v === '') { return true; }
                var p = parseFloat(v);
                if (isNaN(heldTotal) || heldTotal <= 0) {
                    isValid = false;
                    errorMessages.push("{{ __('Set the total classes held before typing the classes each student attended.') }}");
                    $(this).addClass('is-invalid');
                } else if (isNaN(p) || p < 0 || Math.floor(p) !== p || p > heldTotal) {
                    isValid = false;
                    errorMessages.push("{{ __('Classes attended must be a whole number from 0 to the classes held') }} (" + heldTotal + ")");
                    $(this).addClass('is-invalid');
                }
            });
            
            if (!isValid) {
                var uniqueErrors = [...new Set(errorMessages)];
                alert('Please fix the following errors:\n\n• ' + uniqueErrors.join('\n• '));
                var firstError = $('.is-invalid').first();
                if (firstError.length) {
                    $('html, body').animate({
                        scrollTop: firstError.offset().top - 100
                    }, 500);
                }
                return false;
            }
            
            // Calculate statistics
            var totalStudents = 0;
            var markedCount = 0;
            var alreadyIn = 0;      // submitted before, shown but not sent again
            var unmarkedCount = 0;
            var totalMarks = 0;
            var passCount = 0;
            var failCount = 0;
            var highestMarks = null;
            var lowestMarks = null;
            var marksArray = [];
            var pcts = [];
            var highestPct = null, lowestPct = null;
            
            // Range counters
            var rangeExcellent = 0; // 80-100%
            var rangeGood = 0;      // 60-79%
            var rangeAverage = 0;   // 50-59%
            var rangePoor = 0;      // 40-49%
            var rangeFail = 0;      // 0-39%
            
            $('input[name^="marks["]').each(function() {
                var $input = $(this);
                totalStudents++;
                
                if ($input.is(':disabled')) {
                    if ($input.val().trim() !== '') { alreadyIn++; } else { unmarkedCount++; }
                    return true;
                }
                
                var value = $input.val().trim();
                
                if (value !== '' && !isNaN(parseFloat(value))) {
                    var marks = parseFloat(value);
                    markedCount++;
                    totalMarks += marks;
                    marksArray.push(marks);
                    
                    // Calculate percentage (each box is out of its own student's weight)
                    var outOf = parseFloat($(this).attr('data-v-max')) || maxMarksValue;
                    var percentage = (marks / outOf) * 100;
                    pcts.push(percentage);
                    
                    // Pass/Fail (50% threshold)
                    if (percentage >= 50) {
                        passCount++;
                    } else {
                        failCount++;
                    }
                    
                    // Range distribution
                    if (percentage >= 80) {
                        rangeExcellent++;
                    } else if (percentage >= 60) {
                        rangeGood++;
                    } else if (percentage >= 50) {
                        rangeAverage++;
                    } else if (percentage >= 40) {
                        rangePoor++;
                    } else {
                        rangeFail++;
                    }
                    
                    // Highest/Lowest, compared as percentages (a sheet can mix 30 and 40)
                    if (highestPct === null || percentage > highestPct) {
                        highestPct = percentage; highestMarks = marks + '/' + (Math.round(outOf * 100) / 100);
                    }
                    if (lowestPct === null || percentage < lowestPct) {
                        lowestPct = percentage; lowestMarks = marks + '/' + (Math.round(outOf * 100) / 100);
                    }
                } else {
                    unmarkedCount++;
                }
            });
            
            // Calculate averages and rates
            var averageMarks = markedCount > 0 ? (totalMarks / markedCount).toFixed(2) : 0;
            var completionRate = totalStudents > 0 ? Math.round(((markedCount + alreadyIn) / totalStudents) * 100) : 0;
            var passRate = markedCount > 0 ? Math.round((passCount / markedCount) * 100) : 0;
            
            // Update modal with statistics
            $("#totalStudents").text(totalStudents);
            $("#markedCount").text(markedCount + (alreadyIn ? ' (+' + alreadyIn + ')' : ''))
                .attr('title', alreadyIn ? "{{ __('In brackets: marks submitted before') }}" : '');
            $("#unmarkedCount").text(unmarkedCount);
            $("#averageMarks").text(mixedOutOf
                ? (pcts.length ? (pcts.reduce(function (a, b) { return a + b; }, 0) / pcts.length).toFixed(1) : 0) + '%'
                : averageMarks + '/' + maxMarksValue);
            $("#completionRate").text(completionRate + '%');
            $("#completionProgressBar").css('width', completionRate + '%');
            
            // Performance distribution
            $("#passCount").text(passCount);
            $("#failCount").text(failCount);
            $("#passRate").text(passRate + '%');
            
            // Range distribution
            $("#rangeExcellent").text(rangeExcellent);
            $("#rangeGood").text(rangeGood);
            $("#rangeAverage").text(rangeAverage);
            $("#rangePoor").text(rangePoor);
            $("#rangeFail").text(rangeFail);
            
            // Highest/Lowest
            if (highestMarks !== null) {
                $("#highestMarks").text(highestMarks + ' (' + highestPct.toFixed(1) + '%)');
            } else {
                $("#highestMarks").text('--');
            }
            
            if (lowestMarks !== null) {
                $("#lowestMarks").text(lowestMarks + ' (' + lowestPct.toFixed(1) + '%)');
            } else {
                $("#lowestMarks").text('--');
            }
            
            // Students left blank are not locked: say so where the marks are confirmed
            $('#confirmOpenNote').toggle(unmarkedCount > 0).find('strong').text(
                "{{ __(':n student(s) have no mark. They stay open, and this course is not fully submitted until they have one.') }}".replace(':n', unmarkedCount));
            
            // Attendance summary: only when a migration is bundled (dates + total + ≥1 absence entered)
            var attStart = $('#att_start_date').val();
            var attEnd   = $('#att_end_date').val();
            var attTotal = $('#att_total_classes').val();
            var attStudents = 0;
            $('.att-present').each(function(){ if ($(this).val() !== '') { attStudents++; } });
            if (attStart && attEnd && attTotal && attStudents > 0) {
                $('#confirmAttRange').text(attStart + ' → ' + attEnd);
                $('#confirmAttTotal').text(attTotal);
                $('#confirmAttStudents').text(attStudents);
                $('#confirmAttendanceBlock').show();
            } else {
                $('#confirmAttendanceBlock').hide();
            }

            // Show the modal
            $("#confirmMarksModal").modal('show');
        });
        
        // Handle confirm submit
        $("#btnConfirmSubmit").on('click', function() {
            // Close modal and submit form
            $("#confirmMarksModal").modal('hide');
            
            setTimeout(function() {
                document.getElementById('marksForm').dispatchEvent(new Event('exm:kept'));
                $('#marksForm').submit();
            }, 300);
        });
        
        // Prevent typing invalid characters
        $(document).on('keypress', 'input[name^="marks["]', function(e) {
            // Allow: backspace, delete, tab, escape, enter, decimal point
            if ($.inArray(e.keyCode, [46, 8, 9, 27, 13, 110, 190]) !== -1 ||
                // Allow: Ctrl+A, Ctrl+C, Ctrl+V, Ctrl+X
                (e.keyCode === 65 && e.ctrlKey === true) ||
                (e.keyCode === 67 && e.ctrlKey === true) ||
                (e.keyCode === 86 && e.ctrlKey === true) ||
                (e.keyCode === 88 && e.ctrlKey === true) ||
                // Allow: home, end, left, right
                (e.keyCode >= 35 && e.keyCode <= 39)) {
                return;
            }
            
            // Ensure that it is a number or decimal point
            if ((e.shiftKey || (e.keyCode < 48 || e.keyCode > 57)) && (e.keyCode < 96 || e.keyCode > 105)) {
                e.preventDefault();
            }
        });

        // Bulk Unlock Logic
        $('.check-all-unlock').on('change', function() {
            var isChecked = $(this).prop('checked');
            $('.bulk-unlock-checkbox').prop('checked', isChecked);
            toggleBulkUnlockBtn();
        });

        $('.bulk-unlock-checkbox').on('change', function() {
            toggleBulkUnlockBtn();
            var allChecked = $('.bulk-unlock-checkbox:not(:checked)').length === 0 && $('.bulk-unlock-checkbox').length > 0;
            $('.check-all-unlock').prop('checked', allChecked);
        });

        function toggleBulkUnlockBtn() {
            if ($('.bulk-unlock-checkbox:checked').length > 0) {
                $('#btn-bulk-unlock').show();
            } else {
                $('#btn-bulk-unlock').hide();
            }
        }

        $('#btn-bulk-unlock').on('click', function() {
            var selectedIds = [];
            $('.bulk-unlock-checkbox:checked').each(function() {
                selectedIds.push($(this).val());
            });

            if (selectedIds.length === 0) return;

            if(confirm('Are you sure you want to unlock marks for ' + selectedIds.length + ' student(s)?')){
                $.ajax({
                    url: '{{ route("admin.exam-marking.bulk-unlock") }}',
                    type: 'POST',
                    data: {
                        _token: '{{ csrf_token() }}',
                        exam_ids: selectedIds
                    },
                    success: function(response){
                        if(response.status == 'success'){
                            location.reload();
                        } else {
                            alert(response.message);
                        }
                    },
                    error: function(xhr){
                        alert('Error: ' + (xhr.responseJSON ? xhr.responseJSON.message : 'Unknown error'));
                    }
                });
            }
        });

        // Unlock marks
        $(".unlock-marks").on('click', function(){
            var btn = $(this);
            var examId = btn.data('exam');
            
            if(confirm('Are you sure you want to unlock this mark record?')){
                $.ajax({
                    url: '{{ route("admin.exam-marking.unlock") }}',
                    type: 'POST',
                    data: {
                        _token: '{{ csrf_token() }}',
                        exam_id: examId
                    },
                    success: function(response){
                        if(response.status == 'success'){
                            location.reload();
                        } else {
                            alert(response.message);
                        }
                    },
                    error: function(xhr){
                        alert('Error: ' + (xhr.responseJSON ? xhr.responseJSON.message : 'Unknown error'));
                    }
                });
            }
        });
        
        // ========== MARKING STATUS INDICATOR ==========
        
        // Function to check marking status
        function checkMarkingStatus(uniqueId) {
            var subjectId = $('.quick-enter-marks[data-unique="' + uniqueId + '"]').data('subject');
            var sessionId = $('.quick-enter-marks[data-unique="' + uniqueId + '"]').data('session');
            var semesterId = $('#semester_' + uniqueId).val();
            var sectionId = $('#section_' + uniqueId).val();
            var examTypeId = $('#examtype_' + uniqueId).val();
            
            var statusDiv = $('#status_' + uniqueId);
            
            // Only check if exam type is selected
            if (!examTypeId) {
                statusDiv.hide();
                return;
            }
            
            // Show loading state
            statusDiv.show();
            statusDiv.find('.status-content')
                .removeClass('status-not_taken status-partial status-completed status-no_students')
                .html('<div class="status-loading p-2"><i class="fas fa-spinner"></i> Checking status...</div>');
            
            $.ajax({
                url: "{{ route('admin.exam-marking.check-status') }}",
                type: 'GET',
                data: {
                    subject_id: subjectId,
                    semester_id: semesterId,
                    section_id: sectionId,
                    exam_type_id: examTypeId,
                    session_id: sessionId
                },
                success: function(response) {
                    var statusContent = statusDiv.find('.status-content');
                    statusContent.removeClass('status-not_taken status-partial status-completed status-no_students');
                    
                    if (response.status === 'incomplete') {
                        statusDiv.hide();
                        return;
                    }
                    
                    statusContent.addClass('status-' + response.status);
                    
                    var html = '<div class="d-flex align-items-center justify-content-between">' +
                        '<div class="status-info d-flex align-items-center">' +
                        '<i class="' + response.icon + ' mr-2 text-' + response.color + '"></i>' +
                        '<span class="status-message text-' + response.color + '">' + response.message + '</span>' +
                        '</div>';
                    
                    if (response.total > 0 && response.status !== 'no_students') {
                        html += '<div class="status-details">' +
                            '<span class="marked-count text-success" title="Marked">' + response.marked + '</span>' +
                            '<span class="pending-count text-warning ml-2" title="Pending">' + response.pending + '</span>';
                        
                        // Show average marks if available
                        if (response.avg !== null) {
                            html += '<span class="avg-marks text-primary ml-2" title="Average">Avg: ' + response.avg + '</span>';
                        }
                        
                        html += '</div>';
                    }
                    
                    html += '</div>';
                    statusContent.html(html);
                },
                error: function(xhr, status, error) {
                    console.log('Status check error:', xhr.responseText);
                    var statusContent = statusDiv.find('.status-content');
                    statusContent.removeClass('status-not_taken status-partial status-completed status-no_students');
                    statusContent.addClass('status-no_students');
                    statusContent.html('<div class="d-flex align-items-center p-1"><i class="fas fa-exclamation-triangle mr-2 text-warning"></i><span class="small text-muted">Unable to check status</span></div>');
                }
            });
        }
        
        // Check status when exam type changes
        $(document).on('change', '.quick-exam-type', function() {
            var uniqueId = $(this).attr('id').replace('examtype_', '');
            checkMarkingStatus(uniqueId);
        });
        
        // Also check when semester or section changes (if exam type is already selected)
        $(document).on('change', '.quick-semester, .quick-section', function() {
            var id = $(this).attr('id');
            var uniqueId = id.replace('semester_', '').replace('section_', '');
            var examTypeId = $('#examtype_' + uniqueId).val();
            if (examTypeId) {
                checkMarkingStatus(uniqueId);
            }
        });
        
    }(jQuery));
</script>
@endsection