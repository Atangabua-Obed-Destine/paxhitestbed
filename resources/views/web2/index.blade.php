{{--
    The front page of the public website.

    Everything on it is the school's own: the pictures are the office's slides,
    the faculties and programmes come from the system, the news, questions,
    papers and pictures from the website's screens. A part with nothing behind
    it is left out, never filled in, and every figure is a count.

    1 opening   2 the window of pictures (and the season's greeting)   3 programmes
    passing by   4 ways in   5 faculties   6 the welcome   7 figures and services
    8 how to join   9 news   10 the wall of pictures   11 questions and papers
    12 the office's own call   13 the last word
--}}
@extends('web2.layouts.master')
@php
    $front = \App\Support\Front::class;
    $name = $front::tidy(institution_name());
    $code = institution_code();
    $crest = $front::crest();
    $faculties = $front::faculties();
    $programmes = $faculties->flatMap(fn ($f) => $f->programs->map(function ($p) use ($f, $front) {
        return (object) ($front::programme($p) + ['url' => $p->slug ? url('/programs/' . $p->slug) : url('/programs?faculty=' . $f->id), 'faculty' => $front::tidy($f->title), 'faculty_id' => $f->id]);
    }));
    $open = \App\Models\ApplicationSetting::status();
    $apply = $front::applyUrl();
    $headline = trim((string) optional($about)->title) ?: $name;
    $festive = \App\Support\Festive::on();
    $slides = $sliders->map(function ($s) { $s->picture = upload_or('slider', $s->attach); return $s; })->filter(fn ($s) => $s->picture)->values();
    $events = \App\Models\Web\WebEvent::where('status', 1)->whereDate('date', '>=', now()->toDateString())->orderBy('date')->take(2)->get();

    // The wall: the gallery first, then the news and the slides, until there are six.
    $wall = \App\Models\Web\Gallery::where('status', 1)->latest('id')->take(14)->get()->map(fn ($g) => [upload_or('gallery', $g->attach), $front::tidy($g->title), url('/gallery')])
        ->concat($newses->map(fn ($n) => [upload_or('news', $n->attach), $front::tidy($n->title), route('news.single', ['id' => $n->id, 'slug' => $n->slug])]))
        ->concat($slides->map(fn ($s) => [$s->picture, $name, url('/campus-life')]))
        ->filter(fn ($w) => $w[0])->unique(fn ($w) => $w[0])->take(6)->values();
    $facts = collect([
        [\App\Models\Student::where('status', 1)->count(), __('students')], [$programmes->count(), __('programmes')],
        [\App\User::where('status', 1)->count(), __('lecturers and staff')], [$faculties->count(), __('faculties and schools')],
    ])->filter(fn ($f) => $f[0] > 0)->values();
    $faqs = \App\Models\Web\Faq::where('status', 1)->orderBy('id')->take(5)->get();
    $papers = \App\Models\Web\Resource::where('status', 1)->orderBy('sort_order')->take(5)->get();
@endphp

@section('title', $name)
@section('description', $name . ' (' . $code . '), ' . __('a Catholic institution of higher learning in :place. :n programmes in :f faculties and schools.', ['place' => optional($front::contact())->address ?: 'Cameroon', 'n' => $programmes->count(), 'f' => $faculties->count()]))

@section('social_meta_tags')
<meta property="og:title" content="{{ $name }}">
<meta property="og:description" content="{{ $headline }}">
<meta property="og:image" content="{{ optional($slides->first())->picture ?: $crest }}">
<meta property="og:type" content="website">
<meta property="og:url" content="{{ url('/') }}">
@endsection

@section('content')

{{-- 1. Opening --}}
<section class="fw-hero fw-row">
    <div class="fw-frame">
        <h1 class="fw-words {{ mb_strlen($headline) > 38 ? 'is-long' : '' }}">{{ $front::words($headline) }}</h1>
        <p class="fw-lead fw-hero__lead">{{ __(':name is a Catholic institution of higher learning. Learn a profession by practising it, in a community rooted in faith.', ['name' => $name]) }}</p>
        <form class="fw-ask" action="{{ url('/programs') }}" method="get" role="search">
            <div class="fw-ask__box">
                <label class="fw-sr" for="fw-ask">{{ __('What would you like to study?') }}</label>
                <input id="fw-ask" name="q" type="search" list="fw-programmes" autocomplete="off" placeholder="{{ __('What would you like to study?') }}">
                <button class="fw-btn">{{ __('Find a programme') }}</button>
            </div>
            <a class="fw-btn fw-btn--soft" href="{{ $apply }}">{{ $open ? __('Apply now') : __('How to apply') }}</a>
            <datalist id="fw-programmes">@foreach($programmes->pluck('name')->unique() as $p)<option value="{{ $p }}">@endforeach</datalist>
        </form>
        <div class="fw-peek" aria-hidden="true">@if($crest)<img src="{{ $crest }}" alt="">@endif<i></i><i></i><i></i><i></i><i></i></div>
    </div>
    <div class="fw-line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
</section>

{{-- 2. The window --}}
@if($festive || $slides->isNotEmpty())
<section class="fw-row" data-stage aria-roledescription="{{ __('carousel') }}" aria-label="{{ $festive ? __('Season\'s greetings, and the school in pictures') : __('The school in pictures') }}">
    <div class="fw-stage fw-paper">
        <div class="fw-win"><div class="fw-win__in">
            @if($festive)<div class="fw-pane on" data-hold="13">@include('partials.festive.scene', ['size' => 'stage'])</div>@endif
            @foreach($slides as $s)
            <div class="fw-pane {{ !$festive && $loop->first ? 'on' : '' }}">
                {{-- Only the first picture comes with the page; the others when their turn is near. --}}
                <img alt="" @if(!$festive && $loop->first) src="{{ $s->picture }}" fetchpriority="high" @else data-src="{{ $s->picture }}" @endif>
                <div class="fw-pane__say">
                    <h2>{{ $s->title }}</h2>
                    @if($s->sub_title)<p>{{ $s->sub_title }}</p>@endif
                </div>
            </div>
            @endforeach
        </div></div>
    </div>
    @if($slides->count() + ($festive ? 1 : 0) > 1)
    <div class="fw-steps">
        @for($i = 1; $i <= $slides->count() + ($festive ? 1 : 0); $i++)<button type="button" class="fw-dot" aria-label="{{ $festive && $i === 1 ? __('Season\'s greetings') : __('Picture :n', ['n' => $i - ($festive ? 1 : 0)]) }}"></button>@endfor
        <button type="button" class="fw-play" data-stop="{{ __('Stop the pictures') }}" data-go="{{ __('Let the pictures run') }}" aria-label="{{ __('Stop the pictures') }}" aria-pressed="false">
            <svg class="q" viewBox="0 0 12 12" fill="currentColor" aria-hidden="true"><path d="M2 1h3v10H2zM7 1h3v10H7z"/></svg><svg class="p" viewBox="0 0 12 12" fill="currentColor" aria-hidden="true"><path d="M2.5 1l8 5-8 5z"/></svg>
        </button>
    </div>
    @endif
</section>
@endif

{{-- 3. Programmes passing by --}}
@if($programmes->count() >= 6)
<section class="fw-row" aria-label="{{ __('Programmes') }}">
    <div class="fw-tick" style="--t: {{ $programmes->count() * 4 }}s"><div class="fw-tick__move">
        @foreach([false, true] as $again)
            <b class="n" @if($again) aria-hidden="true" @endif>{{ $programmes->count() }}<span>{{ __('programmes') }}</span></b>
            @foreach($programmes as $p)
            <a href="{{ $p->url }}" @if($again) aria-hidden="true" tabindex="-1" @endif>{{ $p->name }}<span>{{ $p->faculty }}</span></a>
            @endforeach
        @endforeach
    </div></div>
</section>
@endif

{{-- 4. Ways in --}}
<section class="fw-row" aria-label="{{ __('Where to go') }}">
    <div class="fw-frame fw-ways">
        @foreach([
            ['c1', __('I want to study here'), [[__('Find a programme'), url('/programs')], [__('How to apply'), url('/admissions')], $open ? [__('Start or continue an application'), $apply] : null]],
            ['c2', __('I am a student'), [[__('Sign in to the student portal'), url('student/login')], [__('Documents and guides'), url('/downloads')], [__('Life on campus'), url('/campus-life')]]],
            ['c3', __('I am a parent or a visitor'), [[__('About the institute'), url('/about')], [__('News'), url('/news')], [__('Pictures'), url('/gallery')]]],
            ['c4', __('I teach or work here'), [[__('Sign in to the staff portal'), url('admin/login')], [__('Research'), url('/projects')], [__('Events'), url('/event')]]],
        ] as [$tone, $title, $links])
        <div class="fw-way" style="--c: var(--{{ $tone }})">
            <h3>{{ $title }}</h3>
            <ul>@foreach(array_filter($links) as [$label, $to])<li><a href="{{ $to }}">{{ $label }}</a></li>@endforeach</ul>
        </div>
        @endforeach
    </div>
</section>
<div class="fw-row"><div class="fw-frame fw-gap"></div></div>

{{-- 5. Faculties --}}
@if($faculties->isNotEmpty())
<section class="fw-row" id="faculties">
    <div class="fw-top">
        <h2 class="fw-h2 fw-words">{{ $front::words(__('Choose your faculty')) }}</h2>
    </div>
    <div class="fw-frame fw-cells {{ $faculties->count() % 3 === 0 ? 'fw-cells--3' : '' }}">
        @foreach($faculties as $f)
        @php $fUrl = $f->slug ? url('/faculties/' . $f->slug) : url('/programs?faculty=' . $f->id); $mine = $programmes->where('faculty_id', $f->id)->values(); @endphp
        <article class="fw-cell" style="--c: var(--c{{ $loop->index % 4 + 1 }})">
            <div class="fw-pic fw-paper"><div class="fw-pic__card">
                <div>{{ __('Programmes') }} <span class="fw-tag">{{ $mine->count() }}</span></div>
                <ul>@foreach($mine->take(4) as $p)<li><a href="{{ $p->url }}">{{ $p->name }}</a>@if($p->level)<span>{{ $p->level }}</span>@endif</li>@endforeach</ul>
            </div></div>
            <div class="fw-cell__say">
                <h3 class="fw-h3">{{ $front::tidy($f->title) }}</h3>
                @if(trim((string) $f->excerpt) !== '')<p>{{ $front::opening($f->excerpt, 190) }}</p>@endif
                <a class="fw-go" href="{{ $fUrl }}" aria-label="{{ __('See :name', ['name' => $front::tidy($f->title)]) }}">{{ __('See the faculty') }} @include('web2.partials.icon', ['name' => 'go'])</a>
            </div>
        </article>
        @endforeach
    </div>
    <div class="fw-line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
</section>
<div class="fw-row"><div class="fw-frame fw-gap"></div></div>
@endif

{{-- 6. The welcome --}}
@if($welcomeMessage && mb_strlen(excerpt($welcomeMessage->message, 1000)) > 40)
@php $portrait = upload_or('welcome-message', $welcomeMessage->image); @endphp
<section class="fw-row" id="welcome">
    <div class="fw-frame fw-hello">
        <div class="fw-hello__pic {{ $portrait ? '' : 'fw-paper' }}">
            @if($portrait)<img class="p" src="{{ $portrait }}" alt="{{ optional($welcomeMessage)->designation ?: $front::tidy($welcomeMessage->title) }}" loading="lazy">
            @elseif($crest)<img class="c" src="{{ $crest }}" alt="" loading="lazy">@endif
        </div>
        <div class="fw-hello__say">
            <h2 class="fw-h2">{{ $front::tidy($welcomeMessage->title) }}</h2>
            <blockquote>{{ $front::opening($welcomeMessage->message, 480) }}</blockquote>
            @if($welcomeMessage->designation)<p>{{ $welcomeMessage->designation }}</p>@endif
            <a class="fw-go" href="{{ url('/about') }}">{{ __('Our story, vision and mission') }} @include('web2.partials.icon', ['name' => 'go'])</a>
        </div>
    </div>
</section>
@endif

{{-- 7. Figures, and what comes with the studies --}}
@if($facts->isNotEmpty())
<section class="fw-row" aria-label="{{ __('The institute in figures') }}">
    <div class="fw-frame fw-facts" style="--n: {{ $facts->count() }}">
        @foreach($facts as [$n, $label])<div class="fw-fact"><b data-count="{{ $n }}">{{ $n }}</b><span>{{ $label }}</span></div>@endforeach
    </div>
</section>
@endif
@if($features->isNotEmpty())
<section class="fw-row" aria-label="{{ __('What comes with your studies') }}">
    <div class="fw-frame fw-three" style="--n: {{ min(3, $features->count()) }}">
        @foreach($features->take(3) as $feature)<div><h3 class="fw-h3">{{ $feature->title }}</h3><p>{{ $front::opening($feature->description, 230) }}</p></div>@endforeach
    </div>
</section>
@endif
<div class="fw-row"><div class="fw-frame fw-gap"></div></div>

{{-- 8. How to join --}}
<section class="fw-row" id="join">
    <div class="fw-top">
        <h2 class="fw-h2 fw-words">{{ $front::words(__('Three steps to your place')) }}</h2>
    </div>
    <div class="fw-frame">
        <div class="fw-line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
        <div class="fw-three">
            <div class="fw-step"><span>{{ __('Step 1') }}</span><h3 class="fw-h3">{{ __('Choose your programme') }}</h3><p>{{ __('Look through the faculties, and read what each programme asks for.') }}</p><a class="fw-go" href="{{ url('/programs') }}">{{ __('See all programmes') }} @include('web2.partials.icon', ['name' => 'go'])</a></div>
            <div class="fw-step"><span>{{ __('Step 2') }}</span><h3 class="fw-h3">{{ __('Send your application') }}</h3><p>{{ __('Fill the form online with your certificates at hand. You can stop, and come back to it later.') }}</p><a class="fw-go" href="{{ $apply }}">{{ $open ? __('Apply now') : __('What you need to apply') }} @include('web2.partials.icon', ['name' => 'go'])</a></div>
            <div class="fw-step"><span>{{ __('Step 3') }}</span><h3 class="fw-h3">{{ __('Register and begin') }}</h3><p>{{ __('Once you are admitted, you register, receive your matricule, and follow everything on the student portal.') }}</p><a class="fw-go" href="{{ url('/admissions') }}">{{ __('Dates and requirements') }} @include('web2.partials.icon', ['name' => 'go'])</a></div>
        </div>
    </div>
</section>
<div class="fw-row"><div class="fw-frame fw-gap"></div></div>

{{-- 9. News --}}
@if($newses->count())
<section class="fw-row" id="news">
    <div class="fw-top"><h2 class="fw-h2 fw-words">{{ $front::words(__('News from the campus')) }}</h2></div>
    <div class="fw-frame">
        <div class="fw-news">
            @php $lead = $newses->first(); $leadPic = upload_or('news', $lead->attach); @endphp
            <a class="fw-lead-news" href="{{ route('news.single', ['id' => $lead->id, 'slug' => $lead->slug]) }}">
                @if($leadPic)<figure><img src="{{ $leadPic }}" alt="" loading="lazy"></figure>@endif
                <time datetime="{{ \Carbon\Carbon::parse($lead->date)->toDateString() }}">{{ \Carbon\Carbon::parse($lead->date)->translatedFormat('j F Y') }}</time>
                <h3>{{ $front::tidy($lead->title) }}</h3>
                <p>{{ $front::opening($lead->description, 220) }}</p>
            </a>
            <div class="fw-news__list">
                @foreach($newses->slice(1, 3) as $n)
                @php $pic = upload_or('news', $n->attach); @endphp
                <a class="fw-news__one" href="{{ route('news.single', ['id' => $n->id, 'slug' => $n->slug]) }}">
                    <figure class="{{ $pic ? '' : 'fw-paper' }}">@if($pic)<img src="{{ $pic }}" alt="" loading="lazy">@endif</figure>
                    <div><time datetime="{{ \Carbon\Carbon::parse($n->date)->toDateString() }}">{{ \Carbon\Carbon::parse($n->date)->translatedFormat('j F Y') }}</time><h3>{{ \Illuminate\Support\Str::limit($front::tidy($n->title), 90) }}</h3></div>
                </a>
                @endforeach
                @foreach($events as $event)
                <div class="fw-next"><p>{{ __('Coming up, :date', ['date' => \Carbon\Carbon::parse($event->date)->translatedFormat('l j F')]) }}</p><a href="{{ route('event.single', ['id' => $event->id, 'slug' => $event->slug]) }}">{{ $front::tidy($event->title) }}</a></div>
                @endforeach
            </div>
        </div>
        <div class="fw-more"><a class="fw-go" href="{{ url('/news') }}">{{ __('All the news') }} @include('web2.partials.icon', ['name' => 'go'])</a></div>
    </div>
</section>
@endif

{{-- 10. The wall of pictures --}}
@if($wall->count() >= 5)
<section class="fw-row" aria-label="{{ __('Life on campus, in pictures') }}">
    <div class="fw-frame fw-wall">
        @php $w = $wall->values(); $n = 0; @endphp
        @foreach(['big', 'p', 'c1', 'p', 'c6', 'c5', 'p', 'c3', 'p'] as $tile)
            @if($tile === 'big' || $tile === 'p')
                @if($one = $w->shift())<a href="{{ $one[2] }}" class="{{ $tile === 'big' ? 'big' : '' }}"><img src="{{ $one[0] }}" alt="{{ $one[1] }}" loading="lazy"><span aria-hidden="true">{{ $one[1] }}</span></a>@else<i style="--c: var(--c4)" aria-hidden="true"></i>@endif
            @else<i style="--c: var(--{{ $tile }}); --n: {{ $n++ }}" aria-hidden="true"></i>@endif
        @endforeach
    </div>
</section>
@endif

{{-- 11. Questions and papers --}}
@if($faqs->isNotEmpty() || $papers->isNotEmpty())
<div class="fw-row"><div class="fw-frame fw-gap"></div></div>
<section class="fw-row">
    @if($faqs->isNotEmpty())
    <div class="fw-frame fw-two">
        <div><h2 class="fw-h2">{{ __('What applicants ask') }}</h2><p class="fw-lead" style="margin-top: 14px">{{ __('Not here?') }} @if(optional($front::contact())->email)<a class="fw-go" href="mailto:{{ $front::contact()->email }}">{{ __('Write to us') }}</a>@endif</p></div>
        <div>@foreach($faqs as $q)<details class="fw-q" @if($loop->first) open @endif><summary>{{ $q->title }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</summary><div>{!! strip_tags((string) $q->description, '<p><br><ul><ol><li><b><strong><i><em>') !!}</div></details>@endforeach</div>
    </div>
    @endif
    @if($papers->isNotEmpty())
    <div class="fw-frame fw-two" @if($faqs->isNotEmpty()) style="border-top: 1px solid var(--line)" @endif>
        <div><h2 class="fw-h2">{{ __('Papers to download') }}</h2></div>
        <div>
            @foreach($papers as $paper)
            <a class="fw-doc" href="{{ route('resource.download', $paper) }}"><i>{{ $paper->file_kind }}</i><div><b>{{ $front::tidy($paper->title) }}</b>@if($paper->formatted_file_size)<span>{{ $paper->formatted_file_size }}</span>@endif</div>@include('web2.partials.icon', ['name' => 'load'])</a>
            @endforeach
        </div>
    </div>
    @endif
</section>
@endif

{{-- 12. The office's own call --}}
@if($callToAction)
<section class="fw-call">
    @if($callPic = upload_or('call-to-action', $callToAction->bg_image))<img src="{{ $callPic }}" alt="" loading="lazy">@endif
    <div class="fw-call__in">
        <h2 class="fw-h2">{{ $callToAction->title }}</h2>
        @if($callToAction->sub_title)<p>{{ $callToAction->sub_title }}</p>@endif
        <div class="fw-btns">
            @if($callToAction->button_text && $callToAction->button_link)<a class="fw-btn fw-btn--gold" href="{{ $callToAction->button_link }}">{{ $front::tidy($callToAction->button_text) }}</a>@endif
            @if($callToAction->video_id)<a class="fw-btn fw-btn--line" href="https://www.youtube.com/watch?v={{ $callToAction->video_id }}" target="_blank" rel="noopener">{{ __('Watch the video') }}</a>@endif
        </div>
    </div>
</section>
@endif

{{-- 13. The last word --}}
<section class="fw-last">
    <h2 class="fw-h2 fw-words">{{ $front::words(__('Your place is waiting')) }}</h2>
    <div class="fw-btns" style="justify-content: center">
        <a class="fw-btn" href="{{ $apply }}">{{ $open ? __('Apply now') : __('How to apply') }}</a>
        <a class="fw-btn fw-btn--soft" href="{{ url('/programs') }}">{{ __('See all programmes') }}</a>
    </div>
    <div class="fw-peek" aria-hidden="true">@if($crest)<img src="{{ $crest }}" alt="" loading="lazy">@endif<i></i><i></i><i></i><i></i><i></i></div>
</section>
@endsection
