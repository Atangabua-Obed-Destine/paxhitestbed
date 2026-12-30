{{-- Where one course stands today: $c, a row of CourseStates --}}
<span class="eq-pill {{ \App\Services\Academic\CourseStates::STATES[$c->state][3] }}">{{ __(\App\Services\Academic\CourseStates::STATES[$c->state][0]) }}</span>@if($c->said)<small>{{ $c->said }}</small>@endif
