{{--
  Results waiting for this person, class by class, each with a button that opens
  that class with its courses ticked. Shown until a class is open. Expects
  $waiting (App\Services\Academic\ResultsWaiting::forUser), or nothing.
--}}
@if(isset($waiting))
<div class="col-sm-12 no-print" id="waiting">
    <div class="card">
        <div class="card-header">
            <h5><i class="fas fa-file-signature"></i> {{ __('Results waiting for you') }}</h5>
        </div>
        <div class="card-block">
            @forelse($waiting->groupBy('step') as $step => $classes)
                <p class="mb-2 text-dark {{ $loop->first ? '' : 'mt-4' }}">
                    <strong class="fw-bold">{{ trans_choice('{1} 1 course|[2,*] :count courses', $n = $classes->sum(fn ($c) => $c->courses->count()), ['count' => $n]) }}</strong>
                    {{ \App\Services\Academic\ResultsWaiting::label($step) }}
                </p>
                <div class="list-group">
                    @foreach($classes as $class)
                    <div class="list-group-item d-flex flex-wrap align-items-center justify-content-between" style="gap: .5rem 1rem;">
                        <div style="flex: 1 1 240px; min-width: 0;">
                            <span class="fw-bold text-dark">{{ $class->program->title }}</span><br>
                            {{ $class->semester->title }} &middot; {{ $class->session->title }} &middot; {{ $class->type->title }}
                            <div class="text-muted small text-wrap">
                                {{ trans_choice('{1} 1 course|[2,*] :count courses', $class->courses->count(), ['count' => $class->courses->count()]) }}:
                                {{ $class->courses->take(8)->implode(', ') }}@if($class->courses->count() > 8) {{ __('and :count more', ['count' => $class->courses->count() - 8]) }}@endif
                            </div>
                            @if($class->unfilled->isNotEmpty())
                            <div class="small text-danger text-wrap"><i class="fas fa-exclamation-triangle"></i>
                                {{ trans_choice('{1} 1 student without a mark|[2,*] :count students without a mark', $u = $class->unfilled->unique('enrol')->count(), ['count' => $u]) }}:
                                {{ $class->unfilled->take(4)->map(fn ($r) => $r->name . ' (' . $r->code . ')')->implode(', ') }}@if($class->unfilled->count() > 4) {{ __('and :count more', ['count' => $class->unfilled->count() - 4]) }}@endif
                            </div>
                            @endif
                        </div>
                        <a href="{{ $class->url }}" class="btn btn-primary btn-sm m-0">
                            {{ ['checked' => __('Check them'), 'approved' => __('Approve them'), 'published' => __('Publish them')][$class->next] }}
                        </a>
                    </div>
                    @endforeach
                </div>
            @empty
                <p class="mb-0"><i class="fas fa-check-circle text-success"></i>
                    {{ __('No results are waiting for you to check, approve or publish. To look at any class, choose it below.') }}</p>
            @endforelse
        </div>
    </div>
</div>
@endif
