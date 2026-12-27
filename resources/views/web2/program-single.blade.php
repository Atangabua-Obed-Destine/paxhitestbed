{{--
    ================================================================
    PROGRAM DETAIL — {{ \App\Support\Front::tidy(institution_name()) }}
    ================================================================
--}}
@extends('web2.layouts.master')

@section('title', \App\Support\Front::programme($program)['name'] . ' — ' . institution_code())
@section('description', excerpt($program->excerpt ?? $program->description, 160))

@section('social_meta_tags')
<meta property="og:title" content="{{ \App\Support\Front::programme($program)['name'] }} — {{ institution_code() }}">
<meta property="og:description" content="{{ excerpt($program->excerpt ?? $program->description, 160) }}">
@if(upload_or('programs', $program->featured_image))
<meta property="og:image" content="{{ upload_or('programs', $program->featured_image) }}">
@endif
@endsection

@section('content')

{{-- HERO BANNER --}}
@include('web2.partials.opening', [
    'title' => \App\Support\Front::programme($program)['name'], 'crumbs' => array_values(array_filter([[__('Programmes'), url('/programs')], $program->faculty && $program->faculty->slug ? [\App\Support\Front::tidy($program->faculty->title), url('/faculties/' . $program->faculty->slug)] : null])),
    'lead' => \App\Support\Front::opening($program->excerpt, 200),
    'picture' => upload_or('programs', $program->banner_image) ?: upload_or('programs', $program->featured_image),
    'facts' => [$program->academic_level_name ?: \App\Support\Front::programme($program)['level'], $program->duration, $program->credit ? __(':n credits', ['n' => $program->credit]) : null],
])


{{-- MAIN CONTENT --}}
<section class="py-16 lg:py-20 bg-white">
    <div class="section-container">
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-10 lg:gap-14">

            {{-- LEFT: Main Content --}}
            <div class="lg:col-span-2 space-y-10">
                {{-- Featured Image --}}
                @if(upload_or('programs', $program->banner_image) && upload_or('programs', $program->featured_image))
                <div class="rounded-2xl overflow-hidden shadow-md" data-aos="fade-up">
                    <img src="{{ upload_or('programs', $program->featured_image) }}" alt="{{ $program->title }}" class="w-full h-auto object-cover">
                </div>
                @endif

                {{-- Nothing written about it yet: say what the system knows, and where to ask --}}
                @if(!$program->description && !$program->requirements && !$program->career_prospects)
                @php
                    $front = \App\Support\Front::class; $named = $front::programme($program);
                    $near = $program->faculty ? \App\Models\Program::where('status', 1)->where('faculty_id', $program->faculty_id)->where('id', '!=', $program->id)->whereNotNull('slug')->orderBy('title')->take(6)->get() : collect();
                @endphp
                <div>
                    <h2 class="fw-h3">{{ __('About this programme') }}</h2>
                    <p class="fw-lead" style="margin-top: 14px">{{ $program->faculty
                        ? __(':programme is taught in the :faculty of :school.', ['programme' => $named['name'], 'faculty' => $front::tidy($program->faculty->title), 'school' => $front::tidy(institution_name())])
                        : __(':programme is taught at :school.', ['programme' => $named['name'], 'school' => $front::tidy(institution_name())]) }}
                        {{ __('For its courses, its entry requirements and its fees, ask the admissions office.') }}</p>
                    <div class="fw-btns" style="margin-top: 22px">
                        @if(optional($front::contact())->email)<a class="fw-btn" href="mailto:{{ $front::contact()->email }}?subject={{ rawurlencode($named['name']) }}">{{ __('Ask the admissions office') }}</a>@endif
                        <a class="fw-btn fw-btn--soft" href="{{ url('/admissions') }}">{{ __('How to apply') }}</a>
                    </div>
                </div>
                @if($near->isNotEmpty())
                <div>
                    <h2 class="fw-h3" style="margin-bottom: 16px">{{ __('In the same faculty') }}</h2>
                    <div class="fw-list">
                        @foreach($near as $other)
                        @php $o = $front::programme($other); @endphp
                        <a class="fw-prog" href="{{ url('/programs/' . $other->slug) }}"><span class="fw-prog__name"><b>{{ $o['name'] }}</b></span><span class="fw-prog__more">@if($o['level'])<i class="fw-tag">{{ $o['level'] }}</i>@endif</span>@include('web2.partials.icon', ['name' => 'go'])</a>
                        @endforeach
                    </div>
                </div>
                @endif
                @endif

                {{-- Description --}}
                @if($program->description)
                <div data-aos="fade-up">
                    <h2 class="text-2xl font-heading font-bold text-surface-800 mb-5 flex items-center gap-3">
                        <span class="w-1 h-7 bg-primary-500 rounded-full"></span>Programme Overview
                    </h2>
                    <div class="prose prose-surface max-w-none text-surface-600 leading-relaxed [&>p]:mb-4 [&>ul]:list-disc [&>ul]:pl-5 [&>ol]:list-decimal [&>ol]:pl-5 [&>h3]:font-heading [&>h3]:font-bold [&>h3]:text-surface-800 [&>h3]:mt-6 [&>h3]:mb-3">
                        {!! $program->description !!}
                    </div>
                </div>
                @endif

                {{-- Requirements --}}
                @if($program->requirements)
                <div data-aos="fade-up">
                    <h2 class="text-2xl font-heading font-bold text-surface-800 mb-5 flex items-center gap-3">
                        <span class="w-1 h-7 bg-accent-500 rounded-full"></span>Admission Requirements
                    </h2>
                    <div class="bg-accent-50/50 rounded-2xl p-6 border border-accent-100">
                        <div class="prose prose-surface max-w-none text-surface-600 [&>ul]:list-disc [&>ul]:pl-5 [&>li]:mb-2">
                            {!! $program->requirements !!}
                        </div>
                    </div>
                </div>
                @endif

                {{-- Career Prospects --}}
                @if($program->career_prospects)
                <div data-aos="fade-up">
                    <h2 class="text-2xl font-heading font-bold text-surface-800 mb-5 flex items-center gap-3">
                        <span class="w-1 h-7 bg-secondary-500 rounded-full"></span>Career Prospects
                    </h2>
                    <div class="prose prose-surface max-w-none text-surface-600 [&>ul]:list-disc [&>ul]:pl-5 [&>li]:mb-2">
                        {!! $program->career_prospects !!}
                    </div>
                </div>
                @endif
            </div>

            {{-- RIGHT: Sidebar --}}
            <div class="space-y-6">
                {{-- Apply CTA Card --}}
                <div class="bg-gradient-to-br from-primary-500 to-primary-700 rounded-2xl p-6 text-white" data-aos="fade-left">
                    <h3 class="font-heading font-bold text-lg mb-2 text-white">Interested in this Programme?</h3>
                    <p class="text-white/70 text-sm mb-5">{{ \App\Models\ApplicationSetting::status() ? __('Applications are open. Take the first step now.') : __('See the dates and what you need to bring.') }}</p>
                    <a href="{{ \App\Support\Front::applyUrl() }}" class="btn-accent w-full justify-center text-sm">
                        {{ \App\Models\ApplicationSetting::status() ? __('Apply now') : __('How to apply') }} <i class="fas fa-arrow-right ml-2"></i>
                    </a>
                    <a href="{{ url('/admissions') }}" class="block text-center mt-3 text-white/60 text-sm hover:text-white/80 transition-colors">
                        View Admission Requirements
                    </a>
                </div>

                {{-- Program Details Card --}}
                <div class="bg-white rounded-2xl border border-surface-100 shadow-sm overflow-hidden" data-aos="fade-left" data-aos-delay="100">
                    <div class="bg-surface-50 px-6 py-4 border-b border-surface-100">
                        <h3 class="font-heading font-bold text-surface-800 text-base">Programme Details</h3>
                    </div>
                    <div class="divide-y divide-surface-100">
                        @if($program->academic_level_name)
                        <div class="px-6 py-3 flex justify-between text-sm">
                            <span class="text-surface-500">Level</span>
                            <span class="font-semibold text-surface-800">{{ $program->academic_level_name }}</span>
                        </div>
                        @endif
                        @if($program->duration)
                        <div class="px-6 py-3 flex justify-between text-sm">
                            <span class="text-surface-500">Duration</span>
                            <span class="font-semibold text-surface-800">{{ $program->duration }}</span>
                        </div>
                        @endif
                        @if($program->credit)
                        <div class="px-6 py-3 flex justify-between text-sm">
                            <span class="text-surface-500">Credits</span>
                            <span class="font-semibold text-surface-800">{{ $program->credit }}</span>
                        </div>
                        @endif
                        @if($program->faculty)
                        <div class="px-6 py-3 flex justify-between text-sm">
                            <span class="text-surface-500">Faculty</span>
                            <a href="{{ url('/faculties/'.$program->faculty->slug) }}" class="font-semibold text-primary-500 hover:text-accent-500 transition-colors">{{ \App\Support\Front::tidy($program->faculty->title) }}</a>
                        </div>
                        @endif
                        @if($program->shortcode)
                        <div class="px-6 py-3 flex justify-between text-sm">
                            <span class="text-surface-500">Code</span>
                            <span class="font-semibold text-surface-800">{{ $program->shortcode }}</span>
                        </div>
                        @endif
                    </div>
                </div>

                {{-- Contact Card --}}
                <div class="bg-surface-50 rounded-2xl p-6 border border-surface-100" data-aos="fade-left" data-aos-delay="150">
                    <h3 class="font-heading font-bold text-surface-800 text-base mb-3">Need More Information?</h3>
                    <p class="text-sm text-surface-500 mb-4">Our admissions office is ready to help you with any questions.</p>
                    @if($topbarSetting && $topbarSetting->phone)
                    <a href="tel:{{ $topbarSetting->phone }}" class="flex items-center gap-3 text-sm text-surface-600 hover:text-primary-500 transition-colors mb-2">
                        <i class="fas fa-phone-alt text-accent-500 w-4"></i>{{ $topbarSetting->phone }}
                    </a>
                    @endif
                    @if($topbarSetting && $topbarSetting->email)
                    <a href="mailto:{{ $topbarSetting->email }}" class="flex items-center gap-3 text-sm text-surface-600 hover:text-primary-500 transition-colors">
                        <i class="fas fa-envelope text-accent-500 w-4"></i>{{ $topbarSetting->email }}
                    </a>
                    @endif
                </div>

                {{-- Share --}}
                <div class="bg-white rounded-2xl p-6 border border-surface-100">
                    <h3 class="font-heading font-bold text-surface-800 text-sm mb-3">Share This Programme</h3>
                    <div class="flex gap-2">
                        <a href="https://www.facebook.com/sharer/sharer.php?u={{ urlencode(url()->current()) }}" target="_blank" rel="noopener"
                           class="w-9 h-9 rounded-lg bg-surface-100 hover:bg-blue-500 hover:text-white flex items-center justify-center text-surface-500 transition-all">
                            <i class="fab fa-facebook-f text-sm"></i>
                        </a>
                        <a href="https://twitter.com/intent/tweet?url={{ urlencode(url()->current()) }}&text={{ urlencode($program->title) }}" target="_blank" rel="noopener"
                           class="w-9 h-9 rounded-lg bg-surface-100 hover:bg-black hover:text-white flex items-center justify-center text-surface-500 transition-all">
                            <i class="fab fa-x-twitter text-sm"></i>
                        </a>
                        <a href="https://wa.me/?text={{ urlencode($program->title . ' — ' . url()->current()) }}" target="_blank" rel="noopener"
                           class="w-9 h-9 rounded-lg bg-surface-100 hover:bg-green-500 hover:text-white flex items-center justify-center text-surface-500 transition-all">
                            <i class="fab fa-whatsapp text-sm"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

@endsection
