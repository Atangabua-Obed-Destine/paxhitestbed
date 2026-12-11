{{--
  Duties on other lecturers' courses: the records office typing marks from
  paper mark sheets, someone filling exam codes, taking exam or class
  attendance. A duty adds courses for that one kind of work only.

  Expects $duties (StaffDuty rows grouped by user), $duty_kinds
  (StaffDuties::all()), $duty_staff and $duty_faculties.
--}}
<div class="card" id="duties">
    <div class="card-header">
        <h5>{{ __('Duties on other lecturers\' courses') }}</h5>
    </div>
    <div class="card-block">
        <p class="text-muted mb-3">
            {{ __('A lecturer works on the courses they teach. A duty lets someone do one kind of work on other courses too, e.g. the records office typing the marks lecturers hand in on paper. It opens nothing else.') }}
        </p>

        @if(\App\Services\Academic\StaffDuties::anyone(\App\Services\Academic\StaffDuties::EXAM_CODES))
            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i>
                {{ __('Someone has the exam codes duty, so exam codes are now filled only by the staff given it (and Super Admins). Lecturers no longer fill them.') }}
            </div>
        @endif

        <div class="table-responsive">
            <table class="table table-sm table-hover">
                <thead>
                    <tr>
                        <th>{{ __('Staff Name') }}</th>
                        <th>{{ __('Duty') }}</th>
                        <th>{{ __('Courses') }}</th>
                        <th>{{ __('The course\'s lecturer') }}</th>
                        <th>{{ __('Given by') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @forelse($duties as $userId => $rows)
                    @php $overlap = \App\Services\Academic\StaffDuties::codesAndMarksOverlap((int) $userId); @endphp
                    @foreach($rows as $i => $row)
                        <tr>
                            @if($i === $rows->keys()->first())
                                <td rowspan="{{ $rows->count() }}">
                                    <strong>{{ optional($row->user)->first_name }} {{ optional($row->user)->last_name }}</strong>
                                    @if(optional($row->user)->staff_id)<br><small class="text-muted">{{ $row->user->staff_id }}</small>@endif
                                    @if($overlap)
                                        <br><small class="text-danger"><i class="fas fa-exclamation-triangle"></i>
                                            {{ __('Fills exam codes and types marks for :what: they can tell whose final script is whose.', ['what' => implode(__(' and '), $overlap)]) }}</small>
                                    @endif
                                </td>
                            @endif
                            <td>{{ \App\Services\Academic\StaffDuties::label($row->duty) }}</td>
                            <td>{{ $row->scopeLabel() }}</td>
                            <td>
                                @if($row->duty === \App\Services\Academic\StaffDuties::MARKS)
                                    @if($row->lecturer_keeps_entry)
                                        <span class="badge badge-success">{{ __('Still types marks') }}</span>
                                    @else
                                        <span class="badge badge-warning">{{ __('Reads only: this person types') }}</span>
                                    @endif
                                @else
                                    <span class="text-muted">&mdash;</span>
                                @endif
                            </td>
                            <td>{{ optional($row->creator)->first_name }} {{ optional($row->creator)->last_name }}<br><small class="text-muted">{{ optional($row->created_at)->format('d/m/Y') }}</small></td>
                            <td class="text-right">
                                @can('staff-assignment-delete')
                                <form action="{{ route('admin.staff-duty.destroy', $row->id) }}" method="post" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="{{ __('Remove') }}"
                                            onclick="return confirm('{{ __('Remove this duty?') }}')"><i class="fas fa-times"></i></button>
                                </form>
                                @endcan
                            </td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="6" class="text-center text-muted">{{ __('No duties given. Every lecturer works on their own courses only.') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @can('staff-assignment-create')
        <hr>
        <h6 class="mb-3">{{ __('Give a duty') }}</h6>
        <form action="{{ route('admin.staff-duty.store') }}" method="post" id="duty-form">
            @csrf
            <div class="row">
                <div class="form-group col-md-4">
                    <label for="duty_user">{{ __('Staff') }} <span class="text-danger">*</span></label>
                    <select class="form-control select2" name="user_id" id="duty_user" required>
                        <option value="">{{ __('select') }}</option>
                        @foreach($duty_staff as $s)
                            <option value="{{ $s->id }}" @selected(old('user_id') == $s->id)>{{ $s->first_name }} {{ $s->last_name }}@if($s->staff_id) ({{ $s->staff_id }})@endif</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-8">
                    <label>{{ __('Duties') }} <span class="text-danger">*</span></label>
                    <div class="row">
                        @foreach($duty_kinds as $key => $kind)
                            <div class="col-md-6">
                                <div class="custom-control custom-checkbox">
                                    <input type="checkbox" class="custom-control-input duty-kind" id="duty_{{ $key }}" name="duties[]" value="{{ $key }}"
                                           @checked(in_array($key, (array) old('duties', [])))>
                                    <label class="custom-control-label" for="duty_{{ $key }}"><b>{{ $kind['label'] }}</b><br><small class="text-muted">{{ $kind['help'] }}</small></label>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="form-group col-md-4">
                    <label for="duty_faculty">{{ __('Faculty') }} <span class="text-danger">*</span></label>
                    <select class="form-control select2" name="faculty_id" id="duty_faculty" required>
                        <option value="">{{ __('select') }}</option>
                        @foreach($duty_faculties as $f)
                            <option value="{{ $f->id }}">{{ $f->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-4">
                    <label for="duty_programs">{{ __('Programmes') }}</label>
                    <select class="form-control select2" name="program_ids[]" id="duty_programs" multiple disabled
                            data-placeholder="{{ __('The whole faculty') }}"></select>
                </div>
                <div class="form-group col-md-4">
                    <label for="duty_courses">{{ __('Courses') }}</label>
                    <select class="form-control select2" name="course_ids[]" id="duty_courses" multiple disabled
                            data-placeholder="{{ __('Every course of these programmes') }}"></select>
                </div>
            </div>
            <small class="form-text text-muted mb-2">{{ __('Leave programmes empty for the whole faculty, and courses empty for every course of the programmes chosen. A course brings the other codes of its course group with it.') }}</small>

            <div class="form-group" id="duty_keeps_wrap" style="display:none">
                <div class="custom-control custom-checkbox">
                    <input type="hidden" name="lecturer_keeps_entry" value="0">
                    <input type="checkbox" class="custom-control-input" id="duty_keeps" name="lecturer_keeps_entry" value="1" checked>
                    <label class="custom-control-label" for="duty_keeps">
                        {{ __('The course\'s own lecturer can still type marks') }}
                        <br><small class="text-muted">{{ __('Untick when the lecturer hands in a paper mark sheet and only this person types it: the lecturer then reads the sheet but cannot change it.') }}</small>
                    </label>
                </div>
            </div>

            <button type="submit" class="btn btn-primary"><i class="fas fa-user-check"></i> {{ __('Give duty') }}</button>
        </form>
        @endcan
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    if (!window.jQuery) { return; }
    var $ = window.jQuery;
    var $faculty = $('#duty_faculty'), $programs = $('#duty_programs'), $courses = $('#duty_courses');

    function toggleKeeps() {
        $('#duty_keeps_wrap').toggle($('#duty_marks').is(':checked'));
    }
    $(document).on('change', '.duty-kind', toggleKeeps);
    toggleKeeps();

    $faculty.on('change', function () {
        $programs.empty().prop('disabled', true).trigger('change.select2');
        $courses.empty().prop('disabled', true).trigger('change.select2');
        if (!this.value) { return; }
        $.post('{{ route('admin.staff-assignment.get-programs') }}', {_token: '{{ csrf_token() }}', faculty_id: this.value}, function (rows) {
            rows.forEach(function (p) { $programs.append(new Option(p.title, p.id)); });
            $programs.prop('disabled', rows.length === 0).trigger('change.select2');
        });
    });

    $programs.on('change', function () {
        var ids = $programs.val() || [];
        var kept = $courses.val() || [];
        $courses.empty().prop('disabled', true);
        if (!ids.length) { $courses.trigger('change.select2'); return; }
        $.post('{{ route('admin.staff-assignment.get-courses') }}', {_token: '{{ csrf_token() }}', program_ids: ids}, function (rows) {
            rows.forEach(function (c) { $courses.append(new Option(c.code + ' - ' + c.title, c.id, false, kept.indexOf(String(c.id)) !== -1)); });
            $courses.prop('disabled', rows.length === 0).trigger('change.select2');
        });
    });
});
</script>
