{{--
    Every page of the public website.

    The look is public/front/front.css (loaded after the built Tailwind sheet, so
    it wins) and the colours are the school's own: App\Support\Front::palette().
    Pages fill: title, description (or meta_description), social_meta_tags,
    structured_data, head, content, scripts.
--}}
@php
    $front = \App\Support\Front::class;
    $contact = $front::contact();
    $social = \App\Models\Web\SocialSetting::first();
    $about_school = trim((string) ($setting->meta_description ?? '')) ?: institution_name() . ' (' . institution_code() . ')' . (site_subtitle() ? ', ' . site_subtitle() : '') . '. ' . __('A Catholic institution of higher learning in Cameroon.');
    $page_says = trim($__env->yieldContent('description')) ?: trim($__env->yieldContent('meta_description')) ?: e($about_school);
    $who = array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'CollegeOrUniversity',
        'name' => institution_name(),
        'alternateName' => institution_code(),
        'url' => url('/'),
        'logo' => $front::crest(),
        'description' => $about_school,
        'address' => array_filter(['@type' => 'PostalAddress', 'streetAddress' => optional($contact)->address, 'addressCountry' => 'CM']),
        'telephone' => optional($contact)->phone,
        'email' => optional($contact)->email,
        'sameAs' => array_values(array_filter([optional($social)->facebook, optional($social)->instagram, optional($social)->twitter, optional($social)->youtube, optional($social)->linkedin], fn ($u) => str_starts_with((string) $u, 'http'))),
    ]);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    {{-- Nothing waits for a script to be seen unless scripts run. --}}
    <script>document.documentElement.classList.add('js')</script>

    <title>@yield('title', $setting->meta_title ?? institution_name())</title>
    <meta name="description" content="{{ \Illuminate\Support\Str::limit(html_entity_decode($page_says, ENT_QUOTES), 300, '') }}">
    <meta name="keywords" content="@yield('meta_keywords', $setting->meta_keywords ?? (institution_code() . ', ' . institution_name() . ', Catholic University, Cameroon'))">
    <meta name="author" content="{{ institution_name() }}">
    <meta name="robots" content="index, follow">
    <meta name="theme-color" content="{{ $front::palette() === 'sahik' ? '#101a38' : '#0a1f3a' }}">
    <meta name="base-url" content="{{ url('/') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @if($setting->favicon_path && is_file('uploads/setting/'.$setting->favicon_path))
        <link rel="icon" href="{{ asset('uploads/setting/'.$setting->favicon_path) }}" type="image/x-icon">
        <link rel="shortcut icon" href="{{ asset('uploads/setting/'.$setting->favicon_path) }}">
    @endif
    <link rel="canonical" href="{{ url()->current() }}">

    @yield('social_meta_tags')
    <script type="application/ld+json">{!! json_encode($who, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @yield('structured_data')

    @foreach(\App\Models\Language::where('status', 1)->get() as $lang)
        <link rel="alternate" hreflang="{{ $lang->code }}" href="{{ url()->current() }}?lang={{ $lang->code }}">
    @endforeach
    <link rel="sitemap" type="application/xml" title="Sitemap" href="{{ route('sitemap') }}">

    <link rel="preload" href="{{ asset('front/fonts/mona-sans.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('front/fonts/newsreader.woff2') }}" as="font" type="font/woff2" crossorigin>
    @vite(['resources/css/web/app.css', 'resources/js/web/app.js'])

    {{-- Font Awesome 6: the icons of the inner pages --}}
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
          integrity="sha512-DTOQO9RWCH3ppGqcWaEA1BIZOC6xxalwEsw9c2QQeAIftl+Vegovlnee1c9QX4TctnWMn13TZye+giMm8e2LwA=="
          crossorigin="anonymous" referrerpolicy="no-referrer" />

    <link rel="stylesheet" href="{{ $front::asset('front.css') }}">
    <script src="{{ $front::asset('front.js') }}" defer></script>
    @yield('head')
</head>

<body class="fw fw--{{ $front::palette() }} antialiased bg-white overflow-x-hidden" x-data>
    <a class="fw-skip" href="#main-content">{{ __('Skip to the page') }}</a>

    @include('web2.partials.announcement-ticker')
    @include('web2.partials.header')

    <main id="main-content">
        @yield('content')
    </main>

    @include('web2.partials.footer')

    <button type="button" class="fw-up" aria-label="{{ __('Back to the top') }}">@include('web2.partials.icon', ['name' => 'up'])</button>

    {{-- The office's own notice, when there is one --}}
    @if(View::exists('components.dynamic-popup'))
        @include('components.dynamic-popup', ['area' => 'front_web'])
    @endif

    @yield('scripts')
</body>
</html>
