{{-- The same choices on the performance page: best students, courses, male and female, who needs help --}}
@if(($selected_session ?? '0') != '0' && ($selected_semesters[0] ?? $selected_semester ?? '0') != '0')
<a href="{{ \App\Services\Academic\Performance::url($selected_session, $selected_semesters[0] ?? $selected_semester, $selected_program ?? null, null, $selected_faculty ?? null) }}" class="btn btn-primary"><i class="fas fa-chart-line"></i> {{ __('Performance') }}</a>
@endif
