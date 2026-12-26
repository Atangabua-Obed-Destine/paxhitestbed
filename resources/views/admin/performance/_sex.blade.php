@php
    use App\Services\Academic\Performance;
    $t = $of->totals();
    $ranked = $of->students()->whereNotNull('rank')->sortBy('rank');
    $with = fn ($by, $param) => $of->groups($by)->map(fn ($g) => $g + ['link' => $of->link($param($g['key']))]);
    $gaps = $of->courses()->filter(fn ($c) => $c->m['n'] >= 5 && $c->f['n'] >= 5)->sortByDesc(fn ($c) => abs($c->m['avg'] - $c->f['avg']))->take(10);
@endphp
<div class="st-tops">
    @foreach(['m' => __('Best male students'), 'f' => __('Best female students')] as $sex => $label)
    <section class="eq-card st-card" aria-label="{{ $label }}">
        <h6>{{ $label }}</h6>
        <p>{{ __(':n students, average :avg, :rate of their marks are passes', ['n' => $t[$sex]['students'], 'avg' => $p($t[$sex]['avg']), 'rate' => $p($t[$sex]['rate'])]) }}</p>
        <table class="st-table"><tbody>
            @forelse($ranked->where('sex', $sex)->take(5) as $s)
            <tr><th scope="row"><a href="{{ route('admin.performance.student', ['student' => $s->id, 'programme' => $s->programme] + $of->link()) }}">{{ $s->name }}</a><small style="display:block;color:var(--eq-muted)">{{ $s->programme_name }}, {{ __('Year :n', ['n' => $s->level]) }}</small></th><td>{{ __('Place :n', ['n' => $s->rank]) }}</td><td>{{ $p($s->avg) }}</td></tr>
            @empty
            <tr><th scope="row">{{ __('Nobody is ranked here.') }}</th></tr>
            @endforelse
        </tbody></table>
        <p style="padding-top:10px"><a href="{{ $here(['tab' => 'students', 'list' => 'best', 'sex' => $sex]) }}">{{ __('All in order') }}</a></p>
    </section>
    @endforeach
</div>
<div class="st-grid" style="margin-top:16px">
    @include('admin.performance._groups', ['heading' => __('By programme'), 'first' => __('Programme'), 'groups' => $with('programme', fn ($k) => ['in' => 'p' . $k])])
    <div class="pf-stack">
        @include('admin.performance._groups', ['heading' => __('By year of study'), 'first' => __('Year of study'), 'groups' => $with('level', fn ($k) => ['level' => $k])])
        @include('admin.performance._spread', ['spread' => $of->spread(), 'heading' => $of->stage === 'result' ? __('Grades') : __('How the marks are spread')])
    </div>
    @if($of->groups('faculty')->count() > 1)@include('admin.performance._groups', ['heading' => __('By faculty'), 'first' => __('Faculty'), 'groups' => $with('faculty', fn ($k) => ['in' => 'f' . $k])])@endif
    @if($gaps->isNotEmpty())@include('admin.performance._groups', ['heading' => __('Courses with the widest gap'), 'first' => __('Course'), 'note' => __('Courses with at least 5 male and 5 female marks.'), 'groups' => $gaps->map(fn ($c) => ['label' => $c->code . ' ' . $c->title] + (array) $c)])@endif
</div>
