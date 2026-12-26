@extends('admin.layouts.master')
@section('title', $title)
@section('content')
{{--
  Asked before results move on: these students have no mark and no recorded
  absence. Shown in answer to the action itself (App\Traits\AsksAboutUnfilledMarks),
  so it cannot get lost on the way; nothing was changed yet.
--}}
@php
    $verb = ['submitted' => __('Submit'), 'checked' => __('Check'), 'approved' => __('Approve'), 'published' => __('Publish')][$review['to']] ?? ucfirst($review['to']);
    $n = $review['students'];
@endphp
<style>
    .ur { max-width: 860px; margin: 0 auto; }
    .ur p { text-align: left; }
    .ur-list { border: 1px solid #e3e7ed; border-radius: 8px; }
    .ur-course { padding: .75rem 1rem; }
    .ur-course + .ur-course { border-top: 1px solid #e3e7ed; }
    .ur-head { display: flex; flex-wrap: wrap; gap: .25rem .75rem; justify-content: space-between; align-items: baseline; text-align: left; }
    .ur-head a { color: #0b6bcb; text-decoration: underline; }
    .ur-list ul { list-style: none; margin: .5rem 0 0; padding: 0; }
    .ur-list li { display: flex; flex-wrap: wrap; gap: 0 .75rem; padding: .3rem 0; color: #1f2937; }
    .ur-list li b { flex: 1 1 200px; font-weight: 600; }
    .ur-list li span { flex: 1 1 200px; color: #b42318; }
    .ur-do { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; }
    .ur-do .btn { margin: 0; }
    @media (max-width: 575px) { .ur-do .btn { width: 100%; } }
</style>
<div class="main-body">
    <div class="page-wrapper">
        <div class="card ur" id="unfilledReview">
            <div class="card-header">
                <h5><i class="fas fa-exclamation-triangle text-danger"></i> {{ trans_choice('{1} Stop: 1 student has no mark|[2,*] Stop: :count students have no mark', $n, ['count' => $n]) }}</h5>
            </div>
            <form class="card-block" method="POST" action="{{ $review['action'] }}">
                @csrf
                @foreach($review['input'] as $name => $value)
                    @if(is_array($value))
                        @foreach($value as $one)<input type="hidden" name="{{ $name }}[]" value="{{ is_scalar($one) ? $one : '' }}">@endforeach
                    @else
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endif
                @endforeach
                <input type="hidden" name="unfilled_ok" value="{{ $review['sign'] }}">
                <input type="hidden" name="unfilled_back" value="{{ $review['back'] }}">

                @if($review['problem'])
                <div class="alert alert-danger" role="alert">{{ $review['problem'] }}</div>
                @endif
                <p class="text-dark mb-3">
                    {{ __('Nobody typed a mark for them or recorded them absent. Nothing has been changed yet.') }}
                    {{ $review['to'] === 'published'
                        ? __('Published like this, the missing part counts as 0 and they may fail a course that was never marked for them.')
                        : __('Passed on like this, the missing part will count as 0 when the results are published.') }}
                </p>
                <div class="ur-list">
                    @foreach($review['courses'] as $course)
                    <div class="ur-course">
                        <div class="ur-head">
                            <div class="text-dark"><strong>{{ $course['code'] }}</strong> {{ $course['title'] }}<br><small class="text-muted">{{ $course['class'] }}</small></div>
                            @can('exam-marking')
                            <a href="{{ $course['sheet'] }}">{{ __('Open the marks sheet') }}</a>
                            @endcan
                        </div>
                        <ul>
                            @foreach($course['students'] as $student)
                            <li><b>{{ $student['name'] }} <small class="text-muted">{{ $student['matricule'] }}</small></b><span>{{ implode(' · ', $student['missing']) }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                    @endforeach
                </div>
                <p class="text-muted small mt-2 mb-3">{{ __('A student who did not sit the paper should be recorded absent in Exam Attendance; they are then no longer listed here.') }}</p>
                <label for="unfilledReason" class="text-dark">{{ __('To go on without these marks, say why') }}</label>
                <input type="text" class="form-control" id="unfilledReason" name="unfilled_reason" maxlength="300" value="{{ $review['reason'] }}"
                    placeholder="{{ __('For example: the internship report is still with the supervisor') }}">
                <small class="text-muted">{{ __('Your name, these students and the reason are kept in the history of the course.') }}</small>
                <div class="ur-do">
                    <a href="{{ $review['back'] }}" class="btn btn-primary" id="unfilledBack">{{ __('Go back, change nothing') }}</a>
                    @if($review['whole'] > 0)
                    <button type="submit" class="btn btn-outline-primary" name="unfilled_skip" value="1">
                        {{ trans_choice('{1} :verb only the complete course|[2,*] :verb only the :count complete courses', $review['whole'], ['count' => $review['whole'], 'verb' => $verb]) }}</button>
                    @endif
                    <button type="submit" class="btn btn-outline-danger" id="unfilledGo">{{ __(':verb anyway', ['verb' => $verb]) }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
    (function () {
        var reason = document.getElementById('unfilledReason'), go = document.getElementById('unfilledGo');
        var ready = function () { go.disabled = reason.value.trim().length < 5; };
        reason.addEventListener('input', ready);
        // Enter in the box must not press "only the complete courses"
        reason.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); if (!go.disabled) { go.click(); } } });
        ready();
    })();
</script>
@endsection
