{{--
  By when these marks are due, and what on this sheet is only a draft.

  Expects $marks_deadlines (App\Services\Academic\MarksDeadlines::onSheet),
  $closed_exams and $drafts, all from the controller.
--}}
@if(!empty($office_only))
    <div class="exm-due is-closed" role="status">
        <i class="fas fa-user-lock"></i>
        <div>
            <b>{{ __('The marks of this course are typed by the records office:who.', ['who' => $office_typist ? ' (' . ($office_typist->name ?? trim($office_typist->first_name . ' ' . $office_typist->last_name)) . ')' : '']) }}</b>
            {{ __('Hand your mark sheet to them; you can read this sheet but not change it.') }}
        </div>
    </div>
@endif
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
                @if(!empty($due['office_until']) && !app(\App\Services\Academic\MarksDeadlines::class)->manages(auth()->user()))
                    {{ __('As the records office you can still enter them until :when.', ['when' => $due['office_until']->format('d/m/Y H:i')]) }}
                @else
                    {{ __('You can still enter marks because your role manages the deadlines.') }}
                @endif
            @else
                <b>{{ __(':title marks are due by :when', ['title' => $deadline->title(), 'when' => $date->closesAtLong()]) }}</b>
                ({{ $date->countdown() }}).
                @if(!empty($due['office_until']))
                    {{ __('Lecturers hand in by then; as the records office you have until :when.', ['when' => $due['office_until']->format('d/m/Y H:i')]) }}
                @elseif($mine)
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
