    <!-- Add modal content -->
    <div id="addModal-{{ $row->id }}" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="myModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
              <form class="needs-validation" novalidate action="{{ route($route.'.store') }}" method="post" enctype="multipart/form-data">
                @csrf

                <div class="modal-header">
                    <h5 class="modal-title" id="myModalLabel">{{ $title }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                    <!-- View Start -->
                    <div class="">
                        <div class="row">
                            <div class="col-md-6">
                                @php
                                    // Get latest enrollment for certificate
                                    $latestEnroll = \App\Models\StudentEnroll::where('student_id', $row->id)
                                        ->with('program')->orderBy('id', 'desc')->first();
                                @endphp
                                <p><mark class="text-primary">{{ __('field_matricule') }}:</mark> 
                                    <strong style="font-size: 15px; color: #667eea;">#{{ $latestEnroll->matricule ?? $row->student_id }}</strong>
                                    @if($latestEnroll && $latestEnroll->program)
                                        <span class="badge" style="background: {{ $latestEnroll->program->academic_level == 'M' ? '#f5576c' : ($latestEnroll->program->academic_level == 'D' ? '#00f2fe' : '#38f9d7') }}; color: white; font-size: 9px; margin-left: 5px;">
                                            {{ $latestEnroll->program->academic_level == 'A' ? 'UG' : ($latestEnroll->program->academic_level == 'M' ? 'MS' : 'PhD') }}
                                        </span>
                                    @endif
                                </p><hr/>
                                <p><mark class="text-primary">{{ __('field_name') }}:</mark> {{ $row->first_name }} {{ $row->last_name }}</p><hr/>
                            </div>
                            <div class="col-md-6">
                                <p><mark class="text-primary">{{ __('field_program') }}:</mark> {{ $row->program->title ?? '' }}</p><hr/>
                                <p><mark class="text-primary">{{ __('field_batch') }}:</mark> {{ $row->batch->title ?? '' }}</p><hr/>
                            </div>
                        </div>
                    </div>
                    <!-- View End -->

                    <br/>

                    <!-- Form Start -->
                    <input type="hidden" name="student_id" value="{{ $row->id }}">
                    <input type="hidden" name="template_id" value="{{ $selected_template }}">
                    <div class="clearfix"></div>

                    @php
                        // One programme only: a student who took two has a
                        // certificate for each. The figures are the official
                        // transcript's (App\Services\Academic\ProgrammeResults).
                        $certProgramId = (int) ((isset($selected_program) && $selected_program != '0') ? $selected_program : $row->program_id);
                        $certSummary = app(\App\Services\Academic\ProgrammeResults::class)->summary($row, $certProgramId);
                        $certSessions = $row->studentEnrolls->where('program_id', $certProgramId)->pluck('session')->filter()->sortBy('start_date')->values();
                        $starting_year = optional($certSessions->first())->start_date ?: '0000';
                        $ending_year = optional($certSessions->last())->end_date ?: '0000';
                        $total_credits = $certSummary['credits_earned'];
                        $total_cgpa = ($certSummary['cgpa'] ?? 0) * ($total_credits > 0 ? $total_credits : 1);
                    @endphp
                    <input type="hidden" name="program_id" value="{{ $certProgramId }}">

                    <div class="">
                    <div class="row">
                        <div class="form-group col-md-4">
                            <label for="date">{{ __('field_date') }} <span>*</span></label>
                            <input type="date" class="form-control date" name="date" id="date" value="{{ date('Y-m-d') }}" required>

                            <div class="invalid-feedback">
                              {{ __('required_field') }} {{ __('field_date') }}
                            </div>
                        </div>

                        <div class="form-group col-md-4">
                            <label for="starting_year">{{ __('field_starting_year') }} <span>*</span></label>
                            <input type="number" class="form-control" name="starting_year" id="starting_year" value="{{ date('Y',strtotime($starting_year)) }}" required readonly>

                            <div class="invalid-feedback">
                              {{ __('required_field') }} {{ __('field_starting_year') }}
                            </div>
                        </div>

                        <div class="form-group col-md-4">
                            <label for="ending_year">{{ __('field_ending_year') }} <span>*</span></label>
                            <input type="number" class="form-control" name="ending_year" id="ending_year" value="{{ date('Y',strtotime($ending_year)) }}" required readonly>

                            <div class="invalid-feedback">
                              {{ __('required_field') }} {{ __('field_ending_year') }}
                            </div>
                        </div>

                        <div class="form-group col-md-4">
                            <label for="credits">{{ __('field_total_credit_hour') }} <span>*</span></label>
                            <input type="text" class="form-control autonumber" name="credits" id="credits" value="{{ round($total_credits, 2) }}" required readonly>

                            <div class="invalid-feedback">
                              {{ __('required_field') }} {{ __('field_total_credit_hour') }}
                            </div>
                        </div>

                        @php
                            if($total_credits <= 0){
                                $total_credits = 1;
                            }
                            $com_gpa = $total_cgpa / $total_credits;
                        @endphp
                        <div class="form-group col-md-4">
                            <label for="point">{{ __('field_cumulative_gpa') }} <span>*</span></label>
                            <input type="text" class="form-control autonumber" name="point" id="point" value="{{ number_format((float)$com_gpa, 2, '.', '') }}" required readonly>

                            <div class="invalid-feedback">
                              {{ __('required_field') }} {{ __('field_cumulative_gpa') }}
                            </div>
                        </div>
                    </div>
                    </div>
                    <!-- Form End -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="fas fa-times"></i> {{ __('btn_close') }}</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> {{ __('btn_save') }}</button>
                </div>

              </form>
            </div>
        </div>
    </div>