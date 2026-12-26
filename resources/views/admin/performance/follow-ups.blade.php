@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.performance._style')
@php
    use App\Models\PerformanceFollowUp;
    use App\Services\Academic\FollowUps;
    use App\Services\Academic\Performance;
    $here = fn ($change) => route('admin.performance.follow-ups', $change + ['show' => $show, 'whose' => $whose]);
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        @if($all || $me->can('exam-marking'))<a class="eq-back" href="{{ route('admin.performance.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('Performance') }}</a>@endif
        <div class="eq-head"><div><h4 class="eq-title">{{ __('Follow-ups') }}</h4><p class="eq-sub">{{ __('What was decided after looking at the marks, who does it, and what came of it.') }}</p></div></div>
        @if($all)
        <nav class="pf-chips" aria-label="{{ __('Whose follow-ups') }}">
            <a href="{{ $here(['whose' => 'all']) }}" @if($whose === 'all') aria-current="page" @endif>{{ __('Everybody') }}<b>{{ $counts['all'] }}</b></a>
            <a href="{{ $here(['whose' => 'mine']) }}" @if($whose === 'mine') aria-current="page" @endif>{{ __('Given to me') }}<b>{{ $counts['mine'] }}</b></a>
        </nav>
        @endif
        <nav class="pf-chips" aria-label="{{ __('Open or closed') }}">
            <a href="{{ $here(['show' => 'open']) }}" @if($show === 'open') aria-current="page" @endif>{{ __('Open') }}</a>
            <a href="{{ $here(['show' => 'closed']) }}" @if($show === 'closed') aria-current="page" @endif>{{ __('Closed') }}</a>
        </nav>
        @if($errors->any())<div class="eq-warn" role="alert" style="margin-bottom:16px">{{ $errors->first() }}</div>@endif
        @if($rows->isEmpty())
        <div class="eq-card eq-empty">{{ $show === 'open' ? __('Nothing is open.') : __('Nothing has been closed yet.') }}</div>
        @else
        <div class="eq-card pf-wrap">
        <table class="pf-table">
            <thead><tr><th scope="col">{{ __('About') }}</th><th scope="col">{{ __('What to do') }}</th><th scope="col">{{ __('Who, by when') }}</th><th scope="col">{{ $show === 'open' ? __('Close it') : __('Outcome') }}</th></tr></thead>
            <tbody>
            @foreach($rows as $f)
            @php
                $link = ['year' => $f->session_id, 'period' => $f->period, 'stage' => $f->stage];
                $to = match (true) {
                    $f->about === 'student' => $all && $f->student ? route('admin.performance.student', ['student' => $f->student_id, 'programme' => $f->program_id] + $link) : null,
                    $f->about === 'course' => ($all || $f->action === PerformanceFollowUp::RETURNED) && $f->subject ? route('admin.performance.course', ['course' => \App\Services\Academic\CourseGroups::key((int) $f->subject_id)] + $link) : null,
                    default => $all ? route('admin.performance.index', ['tab' => 'lecturers'] + $link) : null,
                };
                $later = $f->about === 'student' && $f->stage === 'result' ? ($now[$f->student_id . ':' . $f->program_id] ?? null) : null;
            @endphp
            <tr>
                <th scope="row">@if($to)<a href="{{ $to }}">{{ $f->subjectLine() }}</a>@else{{ $f->subjectLine() }}@endif<small>{{ __(Performance::PERIODS[$f->period] ?? '') }} {{ $f->session?->title }}, {{ __(Performance::STAGES[$f->stage] ?? '') }}</small></th>
                <td><b>{{ $f->actionLabel() }}</b>
                    @if($f->reason)<small>{{ __('Why') }}: {{ $f->reason }}</small>@endif
                    @if($f->note)<small>{{ __('Note') }}: {{ $f->note }}</small>@endif
                    @if($later && $f->figure !== null && $later['at'] !== $f->session_id . ':' . $f->period)<small class="{{ $later['avg'] >= $f->figure ? 'pf-up' : 'pf-down' }}">{{ __('Average then: :then%. :period: :now%.', ['then' => $f->figure, 'period' => $later['label'], 'now' => $later['avg']]) }}</small>@endif</td>
                <td>{{ $f->assignee?->name ?? '–' }}
                    <small>{{ $f->due_on ? $f->due_on->format('d M Y') : __('No date') }}@if($f->isLate()) <span class="eq-pill bad">{{ __('Late') }}</span>@endif</small>
                    <small>{{ __('Started by :name, :day', ['name' => $f->creator?->name ?? '–', 'day' => $f->created_at->format('d M Y')]) }}</small></td>
                <td style="min-width:230px">
                    @if($f->status !== PerformanceFollowUp::OPEN)
                    <span class="eq-pill {{ $f->status === 'done' ? 'good' : 'muted' }}">{{ $f->status === 'done' ? __('Done') : __('Dropped') }}</span> {{ $f->outcome }}<small>{{ $f->closer?->name }}, {{ $f->closed_at?->format('d M Y') }}</small>
                    @elseif(FollowUps::mayClose($f, $me))
                    @if($f->action === PerformanceFollowUp::RETURNED)<small style="margin-bottom:6px">{{ __('Closes by itself when the marks are submitted again.') }}</small>@endif
                    <form method="post" action="{{ route('admin.performance.follow-ups.close', $f->id) }}" style="display:grid;gap:7px">
                        @csrf
                        <textarea class="eq-textarea" name="outcome" rows="2" maxlength="2000" required aria-label="{{ __('What came of it') }}" placeholder="{{ __('What came of it') }}" style="font-size:14px"></textarea>
                        <div class="eq-inline" style="gap:8px"><button class="eq-btn eq-btn-good eq-btn-sm" name="how" value="done">{{ __('Done') }}</button><button class="eq-btn eq-btn-ghost eq-btn-sm" name="how" value="dropped">{{ __('Drop it') }}</button></div>
                    </form>
                    @endif
                </td>
            </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div style="margin-top:14px">{{ $rows->links() }}</div>
        @endif
    </div>
</div>
@endsection
