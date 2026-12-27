{{--
    ================================================================
    CMS PAGE TEMPLATE — {{ \App\Support\Front::tidy(institution_name()) }}
    Generic page rendered from the Page model (admin CMS)
    ================================================================
--}}
@extends('web2.layouts.master')

@section('title', ($page->meta_title ?? $page->title ?? 'Page') . ' — ' . (institution_code()))
@section('description', $page->meta_description ?? excerpt($page->description ?? '', 160))

@section('content')

{{-- HERO --}}
@include('web2.partials.opening', ['title' => \App\Support\Front::tidy($page->title), 'long' => mb_strlen($page->title) > 40])

{{-- CONTENT --}}
<section class="py-12 lg:py-16 bg-white">
    <div class="section-container">
        <div class="max-w-4xl mx-auto">
            @if(upload_or('pages', $page->attach))
            <img src="{{ upload_or('pages', $page->attach) }}" alt="{{ $page->title }}" class="w-full rounded-2xl mb-8 shadow-sm" loading="lazy" data-aos="fade-up">
            @endif

            <div class="prose prose-lg prose-surface max-w-none [&>p]:mb-5 [&>p]:leading-relaxed [&>h2]:font-heading [&>h2]:text-2xl [&>h2]:mt-10 [&>h2]:mb-4 [&>h3]:font-heading [&>h3]:text-xl [&>ul]:my-4 [&>ol]:my-4 [&>img]:rounded-xl [&>img]:shadow-sm [&>blockquote]:border-l-primary-400 [&>blockquote]:bg-primary-50/50 [&>blockquote]:rounded-r-lg [&>blockquote]:py-2" data-aos="fade-up">
                {!! $page->description !!}
            </div>
        </div>
    </div>
</section>

@endsection
