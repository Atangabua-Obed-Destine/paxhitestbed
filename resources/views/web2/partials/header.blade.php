{{--
    The website's header, on every public page.

    1. A thin bar for those who already belong here: the two portals, the
       library and the documents (laptops; on a phone they are in the menu).
    2. The crest and the name, the menu, the search and one button.
    3. The phone's menu, over the whole screen.

    "Study" opens on the faculties themselves, read from the system, so a new
    faculty is in the menu the day the office adds it.
--}}
@php
    $front = \App\Support\Front::class;
    $contact = $front::contact();
    $crest = $front::crest();
    $open = \App\Models\ApplicationSetting::status();
    $menuFaculties = $front::faculties();
    $here = fn (string ...$paths) => request()->is(...$paths);
    $study = [
        [url('/programs'), __('Programmes'), __('Everything you can study here')],
        [url('/faculties'), __('Faculties and schools'), __('Where each programme is taught')],
        [url('/admissions'), __('How to apply'), __('Requirements, dates and forms')],
        [url('/faq'), __('Questions and answers'), __('What applicants ask most')],
    ];
    $campus = [[url('/campus-life'), __('Life on campus')], [url('/gallery'), __('Pictures')], [url('/event'), __('Events')]];
    $plain = [[url('/projects'), __('Research'), 'projects*'], [url('/news'), __('News'), 'news*'], [url('/about'), __('About'), 'about']];
    $quick = array_filter([
        [url('student/login'), __('Student portal')], [url('admin/login'), __('Staff portal')],
        Route::has('student.e-library.index') ? [route('student.e-library.index'), __('E-library')] : null, [url('/downloads'), __('Documents')],
    ]);
@endphp

<div class="fw-util">
    <div class="fw-util__in">
        @if(optional($contact)->phone)<a href="tel:{{ preg_replace('/[^+\d]/', '', explode('/', $contact->phone)[0]) }}">{{ $contact->phone }}</a>@endif
        @if(optional($contact)->email)<a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a>@endif
        <nav aria-label="{{ __('For students and staff') }}">
            @foreach($quick as [$to, $label])<a href="{{ $to }}">{{ $label }}</a>@endforeach
        </nav>
    </div>
</div>

<header class="fw-head" id="main-header" x-data="{ open: null }" @keydown.escape.window="open = null; $store.nav.closeSearch()" @click.outside="open = null">
    <div class="fw-head__in">
        <a href="{{ url('/') }}" class="fw-brand">
            @if($crest)<img src="{{ $crest }}" alt="" width="46" height="46">@endif
            <span>
                <b>{{ $front::tidy(institution_name()) }}</b>
                @if(site_subtitle() !== '')<small>{{ site_subtitle() }}</small>@endif
            </span>
        </a>

        <nav class="fw-menu" aria-label="{{ __('Main menu') }}">
            <button type="button" class="fw-menu__top" @click="open = open === 'study' ? null : 'study'" :aria-expanded="open === 'study' ? 'true' : 'false'" aria-expanded="false" aria-controls="fw-study"
                @if($here('programs*', 'faculties*', 'faq')) aria-current="true" @endif>{{ __('Study') }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</button>
            <a class="fw-menu__top" href="{{ url('/admissions') }}" @if($here('admissions')) aria-current="page" @endif>{{ __('Admissions') }}</a>
            <div class="fw-drop">
                <button type="button" class="fw-menu__top" @click="open = open === 'campus' ? null : 'campus'" :aria-expanded="open === 'campus' ? 'true' : 'false'" aria-expanded="false" aria-controls="fw-campus"
                    @if($here('campus-life', 'gallery', 'event*')) aria-current="true" @endif>{{ __('Campus') }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</button>
                <div class="fw-drop__in" id="fw-campus" x-show="open === 'campus'" x-cloak x-transition.opacity.duration.150ms>
                    @foreach($campus as [$to, $label])<a href="{{ $to }}">{{ $label }}</a>@endforeach
                </div>
            </div>
            @foreach($plain as [$to, $label, $path])
            <a class="fw-menu__top" href="{{ $to }}" @if($here($path)) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        <div class="fw-side">
            <button type="button" class="fw-look" @click="open = null; $store.nav.toggleSearch()" aria-label="{{ __('Search the website') }}">@include('web2.partials.icon', ['name' => 'find'])</button>
            <a class="fw-btn fw-btn--s" href="{{ $front::applyUrl() }}">{{ $open ? __('Apply now') : __('How to apply') }}</a>
        </div>

        <div class="fw-mob">
            <button type="button" @click="$store.nav.toggleSearch()" aria-label="{{ __('Search the website') }}">@include('web2.partials.icon', ['name' => 'find'])</button>
            <button type="button" @click="$store.nav.toggle()" aria-label="{{ __('Menu') }}" :aria-expanded="$store.nav.open ? 'true' : 'false'">@include('web2.partials.icon', ['name' => 'menu'])</button>
        </div>
    </div>

    <div class="fw-mega" id="fw-study" x-show="open === 'study'" x-cloak x-transition.opacity.duration.150ms>
        <div class="fw-mega__in">
            <div class="fw-mega__a">
                @foreach($study as [$to, $label, $say])<a href="{{ $to }}"><b>{{ $label }}</b><span>{{ $say }}</span></a>@endforeach
            </div>
            <div class="fw-mega__b">
                <p>{{ __('Faculties and schools') }}</p>
                <ul>
                    @foreach($menuFaculties as $f)
                    <li><a href="{{ $f->slug ? url('/faculties/' . $f->slug) : url('/programs?faculty=' . $f->id) }}">{{ $front::tidy($f->title) }}
                        <span>{{ trans_choice('{1} :n programme|[2,*] :n programmes', $f->programs->count(), ['n' => $f->programs->count()]) }}</span></a></li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>

    <div class="fw-find" x-show="$store.nav.searchOpen" x-cloak x-transition.opacity.duration.150ms>
        <div class="fw-find__in" x-data="liveSearch" @click.outside="$store.nav.closeSearch()">
            <label class="fw-sr" for="fw-find">{{ __('Search the website') }}</label>
            <input id="fw-find" type="search" x-model="query" @input="search()" autocomplete="off" placeholder="{{ __('Search programmes, faculties, news…') }}"
                   x-effect="if ($store.nav.searchOpen) $nextTick(() => $el.focus())">
            <div aria-live="polite">
                <p x-show="loading" x-cloak>{{ __('Searching…') }}</p>
                <p x-show="!loading && showResults && query.length >= 2 && results.length === 0" x-cloak>{{ __('Nothing found. Try one word, such as "nursing" or "admission".') }}</p>
                <ul x-show="!loading && results.length">
                    <template x-for="result in results" :key="result.url + result.title"><li><a :href="result.url"><span x-text="result.type"></span><b x-text="result.title"></b></a></li></template>
                </ul>
            </div>
        </div>
    </div>
    @include('partials.festive.lights', ['at' => 'foot'])
</header>

<div class="fw-drawer" x-show="$store.nav.open" x-cloak x-effect="document.documentElement.style.overflow = $store.nav.open ? 'hidden' : ''"
     @keydown.escape.window="$store.nav.close()" role="dialog" aria-modal="true" aria-label="{{ __('Menu') }}">
    <div class="fw-drawer__top">
        <a href="{{ url('/') }}" class="fw-brand">@if($crest)<img src="{{ $crest }}" alt="" width="46" height="46">@endif<b>{{ $front::tidy(institution_name()) }}</b></a>
        <button type="button" @click="$store.nav.close()" aria-label="{{ __('Close the menu') }}">@include('web2.partials.icon', ['name' => 'shut'])</button>
    </div>
    <div class="fw-drawer__in">
        <details open>
            <summary>{{ __('Study') }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</summary>
            <div>@foreach($study as [$to, $label])<a href="{{ $to }}">{{ $label }}</a>@endforeach</div>
        </details>
        <details>
            <summary>{{ __('Faculties and schools') }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</summary>
            <div>@foreach($menuFaculties as $f)<a href="{{ $f->slug ? url('/faculties/' . $f->slug) : url('/programs?faculty=' . $f->id) }}">{{ $front::tidy($f->title) }}</a>@endforeach</div>
        </details>
        <details>
            <summary>{{ __('Campus') }} @include('web2.partials.icon', ['name' => 'down', 'weight' => 3])</summary>
            <div>@foreach($campus as [$to, $label])<a href="{{ $to }}">{{ $label }}</a>@endforeach</div>
        </details>
        @foreach($plain as [$to, $label])<a class="fw-drawer__one" href="{{ $to }}">{{ $label }}</a>@endforeach
        <div class="fw-drawer__btns">
            <a class="fw-btn" href="{{ $front::applyUrl() }}">{{ $open ? __('Apply now') : __('How to apply') }}</a>
            <div class="fw-drawer__two">@foreach($quick as [$to, $label])<a class="fw-btn fw-btn--soft fw-btn--s" href="{{ $to }}">{{ $label }}</a>@endforeach</div>
        </div>
        @if($contact)
        <div class="fw-drawer__call">
            @if($contact->phone)<a href="tel:{{ preg_replace('/[^+\d]/', '', explode('/', $contact->phone)[0]) }}">{{ $contact->phone }}</a>@endif
            @if($contact->email)<a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a>@endif
            @if($contact->address)<span>{{ $contact->address }}</span>@endif
        </div>
        @endif
    </div>
</div>
