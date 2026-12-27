{{-- Every programme, with a search: the name first, then where it is taught and its level. --}}
@extends('web2.layouts.master')
@php $front = \App\Support\Front::class; $asked = is_string(request()->query('q')) ? trim(request()->query('q')) : ''; @endphp

@section('title', __('Programmes') . ' — ' . institution_code())
@section('description', __('The programmes of :name, by faculty and by level.', ['name' => institution_name()]))

@section('content')
@include('web2.partials.opening', [
    'title' => __('Programmes'), 'lead' => __('Everything you can study here. Search by name, or choose a faculty.'),
    'facts' => [trans_choice('{0} No programme found|{1} :n programme|[2,*] :n programmes', $programs->total(), ['n' => $programs->total()])],
])

<section class="sticky z-30 bg-white fw-row">
    <form method="GET" action="{{ url('/programs') }}" class="section-container py-3 fw-seek" role="search">
        <label><span class="fw-sr">{{ __('Search a programme') }}</span>
            <input type="search" name="q" value="{{ $asked }}" placeholder="{{ __('Nursing, accountancy, agriculture…') }}"></label>
        <label><span class="fw-sr">{{ __('Faculty or school') }}</span>
            <select name="faculty" onchange="this.form.submit()">
                <option value="">{{ __('All faculties and schools') }}</option>
                @foreach($faculties as $faculty)
                <option value="{{ $faculty->id }}" @selected(request('faculty') == $faculty->id)>{{ $front::tidy($faculty->title) }}</option>
                @endforeach
            </select></label>
        <button class="fw-btn">{{ __('Search') }}</button>
        @if($asked !== '' || request('faculty'))<a class="fw-btn fw-btn--soft" href="{{ url('/programs') }}">{{ __('See all') }}</a>@endif
    </form>
</section>

<section class="fw-row">
    <div class="fw-frame">
        @forelse($programs as $program)
        @php $one = $front::programme($program); $level = $program->academic_level_name ?: $one['level']; @endphp
        <a class="fw-prog" href="{{ $program->slug ? url('/programs/' . $program->slug) : url('/admissions') }}">
            <span class="fw-prog__name"><b>{{ $one['name'] }}</b>
                @if($program->faculty)<small>{{ $front::tidy($program->faculty->title) }}</small>@endif</span>
            <span class="fw-prog__more">@if($level)<i class="fw-tag">{{ $level }}</i>@endif @if($program->duration)<i>{{ $program->duration }}</i>@endif</span>
            @include('web2.partials.icon', ['name' => 'go'])
        </a>
        @empty
        <div class="fw-none">
            <h2 class="fw-h3">{{ $asked !== '' ? __('No programme matches ":words"', ['words' => \Illuminate\Support\Str::limit($asked, 60)]) : __('No programme here yet') }}</h2>
            <p>{{ __('Try one word, such as "nursing" or "business", or look through them all.') }}</p>
            <a class="fw-btn" href="{{ url('/programs') }}">{{ __('See all programmes') }}</a>
        </div>
        @endforelse
        @if($programs->hasPages())<div class="fw-pages">{{ $programs->withQueryString()->links() }}</div>@endif
    </div>
</section>

<section class="fw-last" style="padding-bottom: 64px">
    <h2 class="fw-h2">{{ __('Found yours?') }}</h2>
    <div class="fw-btns" style="justify-content: center">
        <a class="fw-btn" href="{{ $front::applyUrl() }}">{{ \App\Models\ApplicationSetting::status() ? __('Apply now') : __('How to apply') }}</a>
        <a class="fw-btn fw-btn--soft" href="{{ url('/admissions') }}">{{ __('Requirements and dates') }}</a>
    </div>
</section>
@endsection
