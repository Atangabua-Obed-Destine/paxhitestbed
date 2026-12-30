{{-- Under a course's title: who has no mark and no recorded absence. Expects $gaps (UnfilledMarks rows of this course), or nothing. --}}
@if(!empty($gaps) && count($gaps))
<details class="small mt-1 unfilled-gaps" data-count="{{ count($gaps) }}">
    <summary class="text-danger font-weight-bold" style="cursor: pointer;">{{ trans_choice('{1} 1 student without a mark|[2,*] :count students without a mark', count($gaps), ['count' => count($gaps)]) }}</summary>
    @foreach($gaps as $gap)
    <div class="text-dark">{{ $gap->name }} ({{ $gap->matricule }}): {{ collect($gap->missing)->map(fn ($m) => $m->title . ', ' . $m->why)->implode('; ') }}</div>
    @endforeach
</details>
@endif
