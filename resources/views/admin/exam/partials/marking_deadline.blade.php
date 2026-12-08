{{--
  By when these marks are due, and what on this sheet is only a draft.

  Expects $marks_deadlines (App\Services\Academic\MarksDeadlines::onSheet),
  $closed_exams and $drafts, all from the controller.
--}}
@foreach($marks_deadlines as $due)
    @php
        $deadline = $due['deadline'];
        $mine = $due['extension'];
        $date = $mine ?: $deadline;
        $urgency = $date->urgency();
    @endphp
    <div class="exm-due is-{{ $urgency }}" role="status">
        <i class="fas {{ $urgency === 'closed' ? 'fa-calendar-times' : 'fa-calendar-check' }}"></i>
        <div>
            @if($due['closed'])
                <b>{{ $mine ? __('Your extra time for :title marks ended on :when.', ['title' => $deadline->title(), 'when' => $mine->closesAtLong()]) : $deadline->closedNote() }}</b>
                {{ __('You can read this sheet but not change it.') }}
            @elseif($urgency === 'closed')
                <b>{{ __(':title marks closed for lecturers on :when.', ['title' => $deadline->title(), 'when' => $deadline->closesAtLong()]) }}</b>
                {{ __('You can still enter marks because your role manages the deadlines.') }}
            @else
                <b>{{ __(':title marks are due by :when', ['title' => $deadline->title(), 'when' => $date->closesAtLong()]) }}</b>
                ({{ $date->countdown() }}).
                @if($mine)
                    {{ __('This is your own extended date.') }}
                @elseif($deadline->note)
                    {{ $deadline->note }}
                @endif
                {{ __('A draft does not count as submitted.') }}
            @endif
            @can(\App\Services\Academic\MarksDeadlines::PERMISSION)
                <a href="{{ route('admin.marks-deadline.index', ['session' => $deadline->session_id, 'semester_type' => $deadline->semester_type, 'type' => $deadline->exam_type_id]) }}">{{ __('Marks deadlines') }}</a>
            @endcan
        </div>
    </div>
@endforeach

@if($drafts->isNotEmpty())
    @php $lastDraft = $drafts->sortByDesc('updated_at')->first(); @endphp
    <div class="exm-due is-draft" role="status">
        <i class="fas fa-pencil-alt"></i>
        <div>
            <b>{{ trans_choice('{1} Draft for 1 student|[2,*] Draft for :count students', $drafts->count(), ['count' => $drafts->count()]) }}</b>,
            {{ __('last saved by :who on :when.', ['who' => optional($lastDraft->saver)->name ?? '—', 'when' => $lastDraft->updated_at->format('d/m/Y H:i')]) }}
            {{ __('Nothing is submitted until you press Submit marks.') }}
        </div>
    </div>
@endif
