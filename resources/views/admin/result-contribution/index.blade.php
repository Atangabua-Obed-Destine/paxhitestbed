@extends('admin.layouts.master')
@section('title', $title)
@section('content')

<!-- Start Content-->
<div class="main-body">
    <div class="page-wrapper">
        <!-- [ Main Content ] start -->
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $title }}</h5>
                        <span>{{ __('How each course\'s final mark is made up. The parts must make 100%.') }}</span>
                    </div>
                    <div class="card-block">
                        <form class="needs-validation" novalidate method="get" action="{{ route($route.'.index') }}">
                            <div class="row gx-2">
                                <div class="form-group col-md-3">
                                    <label for="faculty">{{ __('field_faculty') }} <span>*</span></label>
                                    <select class="form-control faculty" name="faculty" id="faculty" required>
                                        <option value="0">{{ __('select') }}</option>
                                        @foreach( $faculties as $faculty )
                                        <option value="{{ $faculty->id }}" @if( $selected_faculty == $faculty->id) selected @endif>{{ $faculty->title }}</option>
                                        @endforeach
                                    </select>

                                    <div class="invalid-feedback">
                                      {{ __('required_field') }} {{ __('field_faculty') }}
                                    </div>
                                </div>

                                <div class="form-group col-md-3">
                                    <label for="program">{{ __('field_program') }} <span>*</span></label>
                                    <select class="form-control program" name="program" id="program" required>
                                        <option value="0">{{ __('select') }}</option>
                                        @foreach( $programs as $program )
                                        <option value="{{ $program->id }}" @if( $selected_program == $program->id) selected @endif>{{ $program->title }}</option>
                                        @endforeach
                                    </select>

                                    <div class="invalid-feedback">
                                      {{ __('required_field') }} {{ __('field_program') }}
                                    </div>
                                </div>

                                <div class="form-group col-md-4">
                                    <label for="subject">{{ __('field_course') }} <span>*</span></label>
                                    <select class="form-control subject select2" name="subject" id="subject" required>
                                        <option value="0">{{ __('select') }}</option>
                                        @foreach( $subjects as $subject )
                                        <option value="{{ $subject->id }}" @if( $selected_subject == $subject->id) selected @endif>{{ $subject->code }} - {{ $subject->title }}</option>
                                        @endforeach
                                    </select>

                                    <div class="invalid-feedback">
                                      {{ __('required_field') }} {{ __('field_course') }}
                                    </div>
                                </div>

                                <div class="form-group col-md-2">
                                    <button type="submit" class="btn btn-info btn-filter"><i class="fas fa-search"></i> {{ __('btn_search') }}</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            @if(isset($missing) && $missing->isNotEmpty() && $selected_subject == '0')
            @php
                $start = old('weights') !== null ? ['exams' => old('weights'), 'attendances' => old('attendances'), 'assignments' => old('assignments'), 'activities' => old('activities')] : ($suggested ?? null);
            @endphp
            <div class="col-md-12" id="missing">
                <form method="post" action="{{ route($route.'.bulk') }}" class="card rc-missing" data-total-form
                      onsubmit="return confirm(@json(__('Set this mark distribution for the ticked courses?')));">
                    @csrf
                    <input type="hidden" name="faculty" value="{{ $selected_faculty }}">
                    <input type="hidden" name="program" value="{{ $selected_program }}">
                    <div class="card-header">
                        <h5 class="text-danger"><i class="fas fa-exclamation-triangle"></i> {{ trans_choice('{1} 1 course has no mark distribution|[2,*] :count courses have no mark distribution', $missing->count(), ['count' => $missing->count()]) }}</h5>
                        <span>
                            @if($scope_label)<strong>{{ $scope_label }}:</strong>@endif
                            {{ __('Students are registered for them in :year, but their lecturers cannot submit marks until a distribution is set. Set one for all the ticked courses at once, or open a course to set it alone.', ['year' => $session_title]) }}
                            @unless($scope_label){{ __('To give one faculty or programme its own distribution, choose it above first.') }}@endunless
                        </span>
                    </div>
                    <div class="card-block">
                        <div class="row gx-2 align-items-end">
                            @foreach($active_exams as $exam)
                            <div class="form-group col-6 col-md-2">
                                <label for="w-{{ $exam->id }}">{{ $exam->title }} (%)</label>
                                <input type="number" step="0.01" min="0" max="100" class="form-control" name="weights[{{ $exam->id }}]" id="w-{{ $exam->id }}" data-part
                                       value="{{ $start['exams'][$exam->id] ?? 0 }}" required>
                            </div>
                            @endforeach
                            <div class="form-group col-6 col-md-2">
                                <label for="b-att">{{ __('field_attendance') }} (%)</label>
                                <input type="number" step="0.01" min="0" max="100" class="form-control" name="attendances" id="b-att" data-part value="{{ $start['attendances'] ?? 0 }}" required>
                            </div>
                            <div class="form-group col-6 col-md-2">
                                <label for="b-asg">{{ __('field_assignment') }} (%)</label>
                                <input type="number" step="0.01" min="0" max="100" class="form-control" name="assignments" id="b-asg" data-part value="{{ $start['assignments'] ?? 0 }}" required>
                            </div>
                            <div class="form-group col-6 col-md-2">
                                <label for="b-act">{{ __('field_activities') }} (%)</label>
                                <input type="number" step="0.01" min="0" max="100" class="form-control" name="activities" id="b-act" data-part value="{{ $start['activities'] ?? 0 }}" required>
                            </div>
                        </div>
                        <p class="small mb-2"><span data-total class="fw-bold"></span>
                            @if($suggested)<span class="text-muted"> &middot; {{ $scope_label ? __('Filled in with the distribution most of these courses already use.') : __('Filled in with the distribution most of your courses already use.') }}</span>@endif
                            @if($scope_label)<span class="text-muted"> &middot; {{ __('A course these programmes share with others gets it for these programmes only.') }}</span>@endif
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width:3%"><input type="checkbox" data-all checked aria-label="{{ __('Tick all') }}"></th>
                                        <th style="width:10%">{{ __('Code') }}</th>
                                        <th>{{ __('Course') }}</th>
                                        <th>{{ __('Programmes') }}</th>
                                        <th class="text-end" style="width:9%">{{ __('Students') }}</th>
                                        <th style="width:10%"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($missing as $c)
                                    <tr>
                                        <td><input type="checkbox" name="courses[]" value="{{ $c->subject_id }}" data-course checked aria-label="{{ $c->code }}"></td>
                                        <td><strong>{{ $c->code }}</strong></td>
                                        <td>{{ $c->title }}</td>
                                        <td class="small text-muted">{{ implode(', ', $c->program_names) }}@if($c->shared) <span class="badge bg-light text-dark border" title="{{ __('Other programmes take this course too: it is set for the programmes listed only.') }}">{{ __('shared') }}</span>@endif</td>
                                        <td class="text-end">{{ $c->students }}</td>
                                        <td class="text-end">
                                            @if($c->first_program)
                                            <a href="{{ route($route.'.index', ['faculty' => $c->first_program->faculty_id, 'program' => $c->first_program->id, 'subject' => $c->subject_id] + ($c->shared ? ['scope' => $c->first_program->id] : ['scope' => 0])) }}#course-rule">{{ __('Set alone') }}</a>
                                            @endif
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-success" data-save><i class="fas fa-check"></i> <span data-save-label>{{ __('Set for the ticked courses') }}</span></button>
                    </div>
                </form>
            </div>
            @endif

            @if(isset($subject_config_status) && count($subject_config_status) > 0)
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>
                            <h5><i class="fas fa-clipboard-check"></i> Configuration Status</h5>
                            <span>
                                <span class="badge badge-success">{{ $configured_count }}</span> Configured
                                @if($unconfigured_count > 0)
                                    &nbsp;|&nbsp;
                                    <span class="badge badge-danger">{{ $unconfigured_count }}</span> Not Configured
                                @endif
                                &nbsp;|&nbsp;
                                <span class="badge badge-info">{{ count($subject_config_status) }}</span> Total Courses
                            </span>
                        </div>
                        @if($unconfigured_count > 0)
                        <span class="text-danger fw-bold"><i class="fas fa-exclamation-triangle"></i> {{ $unconfigured_count }} course(s) need mark distribution setup</span>
                        @else
                        <span class="text-success fw-bold"><i class="fas fa-check-circle"></i> All courses configured</span>
                        @endif
                    </div>
                    <div class="card-block">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width: 5%;">#</th>
                                        <th style="width: 12%;">Code</th>
                                        <th>Course Title</th>
                                        <th style="width: 15%;" class="text-center">Status</th>
                                        <th style="width: 10%;" class="text-center">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($subject_config_status as $idx => $scs)
                                    <tr class="{{ !$scs['configured'] ? 'table-warning' : '' }}">
                                        <td>{{ $idx + 1 }}</td>
                                        <td><strong>{{ $scs['code'] }}</strong></td>
                                        <td>{{ $scs['title'] }}</td>
                                        <td class="text-center">
                                            @if($scs['configured'])
                                                <span class="badge badge-success"><i class="fas fa-check"></i> Configured</span>
                                            @else
                                                <span class="badge badge-danger"><i class="fas fa-times"></i> Not Configured</span>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            <a href="{{ route($route.'.index', ['faculty' => $selected_faculty, 'program' => $selected_program, 'subject' => $scs['id']]) }}" class="btn btn-sm {{ $scs['configured'] ? 'btn-outline-info' : 'btn-warning' }}">
                                                <i class="fas fa-{{ $scs['configured'] ? 'edit' : 'cog' }}"></i>
                                                {{ $scs['configured'] ? 'Edit' : 'Configure' }}
                                            </a>
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            @endif

            @if($selected_subject != '0' && isset($form))
            @php
                $v = fn ($x) => $x === null ? '' : rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.');
                $scopeName = $scope ? optional($course_programs->firstWhere('id', $scope))->title : null;
            @endphp
            <div class="col-md-12 col-lg-12" id="course-rule">
                <form class="needs-validation" novalidate action="{{ route($route.'.store') }}" method="post" data-total-form>
                @csrf
                <div class="card">
                    <div class="card-header">
                        <h5>{{ optional($subject_model)->code }} {{ optional($subject_model)->title }}</h5>
                        <span>{{ __('Saving applies from :year on. Earlier years keep the distribution they were marked under.', ['year' => $session_title]) }}</span>
                    </div>
                    <div class="card-block row">
                        <input name="subject" type="hidden" value="{{ $selected_subject }}">

                        @if($course_programs->count() > 1)
                        <div class="form-group col-md-12">
                            <label for="scope">{{ __('For') }}</label>
                            <select class="form-control" name="scope" id="scope" style="max-width:520px"
                                    data-base="{{ route($route.'.index', ['faculty' => $selected_faculty, 'program' => $selected_program, 'subject' => $selected_subject]) }}"
                                    onchange="location.href = this.dataset.base + '&scope=' + this.value + '#course-rule'">
                                <option value="0" @selected(!$scope)>{{ __('All the programmes that take it') }} ({{ $course_programs->count() }})</option>
                                @foreach($course_programs as $p)
                                <option value="{{ $p->id }}" @selected($scope == $p->id)>{{ __('Only :programme', ['programme' => $p->title]) }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">
                                @if($scope)
                                    {{ $form_inherited ? __(':programme has no distribution of its own for this course yet: below is the one it uses now. Saving gives it its own.', ['programme' => $scopeName]) : __('The distribution :programme uses for this course.', ['programme' => $scopeName]) }}
                                @else
                                    {{ __('Used by every programme that has no distribution of its own for this course.') }}
                                @endif
                            </small>
                        </div>
                        @elseif($scope)
                        <input name="scope" type="hidden" value="{{ $scope }}">
                        @endif

                        @if(!$configured_now)
                        <div class="col-md-12"><div class="alert alert-warning py-2">{{ __('This course has no mark distribution yet: its lecturers cannot submit marks.') }}</div></div>
                        @endif

                        @foreach($exams as $key => $exam)
                        <input type="hidden" name="exams[]" value="{{ $exam->id }}">
                        <div class="form-group col-md-4">
                            <label for="exam-{{ $key }}">{{ $exam->title }} (%) <span>*</span></label>
                            <input type="number" step="0.01" min="0" max="100" data-part class="form-control" name="contributions[]" id="exam-{{ $key }}"
                                   value="{{ old('contributions.' . $key, $v($form['exams'][$exam->id] ?? 0)) }}" required>
                            <div class="invalid-feedback">{{ __('required_field') }} {{ $exam->title }}</div>
                            <small class="form-text text-muted">{{ __('Lecturers type this mark out of the same figure: :exam 40% is marked out of 40.', ['exam' => $exam->title]) }}</small>
                        </div>
                        @endforeach

                        <div class="form-group col-md-4">
                            <label for="attendances">{{ __('field_attendance') }} (%) <span>*</span></label>
                            <input type="number" step="0.01" min="0" max="100" data-part class="form-control" name="attendances" id="attendances" value="{{ old('attendances', $v($form['attendances'] ?? 0)) }}" required>
                            <div class="invalid-feedback">{{ __('required_field') }} {{ __('field_attendance') }}</div>
                            <small class="form-text text-muted">{{ __('Earned from attendance: a student present at every class gets all of it. Taken from the attendance register, or the absences typed on the CA sheet.') }}</small>
                        </div>

                        <div class="form-group col-md-4">
                            <label for="assignments">{{ __('field_assignment') }} (%) <span>*</span></label>
                            <input type="number" step="0.01" min="0" max="100" data-part class="form-control" name="assignments" id="assignments" value="{{ old('assignments', $v($form['assignments'] ?? 0)) }}" required>
                            <div class="invalid-feedback">{{ __('required_field') }} {{ __('field_assignment') }}</div>
                            <small class="form-text text-muted">{{ __('Not calculated by the system: it counts only when entered by hand in Subject Marking. Leave it at 0 otherwise.') }}</small>
                        </div>

                        <div class="form-group col-md-4">
                            <label for="activities">{{ __('field_activities') }} (%) <span>*</span></label>
                            <input type="number" step="0.01" min="0" max="100" data-part class="form-control" name="activities" id="activities" value="{{ old('activities', $v($form['activities'] ?? 0)) }}" required>
                            <div class="invalid-feedback">{{ __('required_field') }} {{ __('field_activities') }}</div>
                            <small class="form-text text-muted">{{ __('Not calculated by the system: it counts only when entered by hand in Subject Marking. Leave it at 0 otherwise.') }}</small>
                        </div>
                    </div>
                    <div class="card-footer">
                        <p class="small mb-2"><span data-total class="fw-bold"></span></p>
                        @if(!$scope && isset($group_siblings) && $group_siblings->isNotEmpty())
                        <div class="mb-2 small">
                            <label style="cursor:pointer">
                                <input type="checkbox" name="apply_to_group" value="1">
                                {{ __('Also apply this distribution to the same course in the other programmes:') }}
                                <strong>{{ $group_siblings->pluck('code')->implode(', ') }}</strong>
                            </label>
                            <div class="text-muted">{{ __('Leave unticked when those programmes weigh their marks differently. Each keeps its own distribution.') }}</div>
                        </div>
                        @endif
                        <button type="submit" class="btn btn-success" data-save><i class="fas fa-check"></i> {{ $scope ? __('Save for :programme', ['programme' => $scopeName]) : __('btn_save') }}</button>
                    </div>
                </div>
                </form>

                @if($rules->isNotEmpty())
                <div class="card" id="course-rules">
                    <div class="card-header"><h5>{{ __('Distributions of this course') }}</h5>
                        <span>{{ __('A programme with its own distribution uses it; every other programme uses the one for all. Each year uses the distribution in force that year.') }}</span>
                    </div>
                    <div class="card-block p-0">
                        <table class="table table-sm mb-0">
                            <tbody>
                                @foreach($rules as $r)
                                <tr>
                                    <td class="ps-3"><strong>{{ $r['who'] }}</strong></td>
                                    <td class="text-muted">{{ $r['from'] }}</td>
                                    <td>{{ $r['parts'] }}</td>
                                    <td class="text-end pe-3">
                                        @if($r['removable'])
                                        <form method="post" action="{{ route($route.'.remove') }}" class="d-inline" onsubmit="return confirm(@json(__('Remove this distribution? This year goes back to the one before it.')));">
                                            @csrf
                                            <input type="hidden" name="subject" value="{{ $selected_subject }}">
                                            <input type="hidden" name="program_id" value="{{ $r['program_id'] }}">
                                            <button type="submit" class="btn btn-link btn-sm text-danger p-0">{{ __('Remove') }}</button>
                                        </form>
                                        @endif
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                @endif
            </div>
            @endif
        </div>
        <!-- [ Main Content ] end -->
    </div>
</div>
<!-- End Content-->

@endsection

@section('page_js')
<script type="text/javascript">
"use strict";
// Ajax List
// Running total of a distribution: saving is held back until the parts make 100%
$('[data-total-form]').each(function () {
    var form = $(this);
    function update() {
        var total = 0;
        form.find('[data-part]').each(function () { total += parseFloat(this.value) || 0; });
        total = Math.round(total * 100) / 100;
        var ok = Math.abs(total - 100) < 0.01, ticked = form.find('[data-course]').length ? form.find('[data-course]:checked').length : 1;
        form.find('[data-total]').text(@json(__('Total')) + ': ' + total + '%' + (ok ? '' : ' (' + @json(__('must be 100%')) + ')'))
            .toggleClass('text-success', ok).toggleClass('text-danger', !ok);
        form.find('[data-save]').prop('disabled', !ok || !ticked);
        if (form.find('[data-course]').length) {
            form.find('[data-save-label]').text(ticked === 1 ? @json(__('Set for 1 course')) : @json(__('Set for :n courses')).replace(':n', ticked));
        }
    }
    form.on('input change', '[data-part], [data-course]', update);
    form.on('change', '[data-all]', function () { form.find('[data-course]').prop('checked', this.checked); update(); });
    update();
});

$(".faculty").on('change',function(e){
    e.preventDefault(e);
    var faculty=$('.faculty').val();
    $.ajax({
        type:'POST',
        url: "{{ route('filter-program') }}",
        data:{
            _token  : "{{ csrf_token() }}",
            faculty : faculty
        },
        success:function(data){
            // FilterController returns array directly, not {success, data} format
            $('.program').html('<option value="0">{{ __("select") }}</option>');
            if(data && data.length > 0){
                $.each(data,function(key, value){
                    $('.program').append('<option value="'+ value.id +'">'+ value.title +'</option>');
                });
            }
            $('.subject').html('<option value="0">{{ __("select") }}</option>');
            $('.subject').trigger('change.select2');
        }
    });
});

$(".program").on('change',function(e){
    e.preventDefault(e);
    var program=$('.program').val();
    $.ajax({
        type:'POST',
        url: "{{ route('filter-subject') }}",
        data:{
            _token  : "{{ csrf_token() }}",
            program : program
        },
        success:function(data){
            // FilterController returns array directly, not {success, data} format
            $('.subject').html('<option value="0">{{ __("select") }}</option>');
            if(data && data.length > 0){
                $.each(data,function(key, value){
                    $('.subject').append('<option value="'+ value.id +'">'+ value.code +' - '+ value.title +'</option>');
                });
            }
            $('.subject').trigger('change.select2');
        }
    });
});
</script>
@endsection