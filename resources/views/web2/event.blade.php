{{--
    ================================================================
    EVENTS LISTING — {{ \App\Support\Front::tidy(institution_name()) }}
    ================================================================
--}}
@extends('web2.layouts.master')

@section('title', 'Events — ' . (institution_code()))
@section('description', 'Discover upcoming and past events at ' . institution_name() . ' — academic conferences, cultural celebrations, community gatherings, and more.')

@section('content')

{{-- HERO --}}
@include('web2.partials.opening', ['title' => __('Events'), 'lead' => __('Academic, cultural and community events on our campus.')])

{{-- EVENTS --}}
<section class="py-16 lg:py-20 bg-white">
    <div class="section-container">
        @if($events->count())
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            @foreach($events as $idx => $event)
            <a href="{{ route('event.single', ['id' => $event->id, 'slug' => $event->slug]) }}"
               class="group bg-white rounded-2xl border border-surface-100 hover:border-primary-200 hover:shadow-xl overflow-hidden transition-all"
               data-aos="fade-up" data-aos-delay="{{ min($idx * 80, 320) }}">
                {{-- Image --}}
                <div class="relative aspect-[16/10] overflow-hidden">
                    @if(upload_or('web-event', $event->attach))
                    <img src="{{ upload_or('web-event', $event->attach) }}" alt="{{ $event->title }}" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-500" loading="lazy">
                    @else
                    <div class="w-full h-full bg-gradient-to-br from-secondary-100 to-secondary-200 flex items-center justify-center"><i class="fas fa-calendar-day text-3xl text-secondary-300"></i></div>
                    @endif
                    {{-- Date badge --}}
                    @if($event->date)
                    <div class="absolute top-4 left-4 bg-white rounded-xl px-3 py-2 shadow-lg text-center leading-none">
                        <span class="block text-xs font-bold text-accent-500 uppercase">{{ \Carbon\Carbon::parse($event->date)->format('M') }}</span>
                        <span class="block text-2xl font-black text-surface-800 -mt-0.5">{{ \Carbon\Carbon::parse($event->date)->format('d') }}</span>
                    </div>
                    @endif
                </div>
                {{-- Content --}}
                <div class="p-5">
                    <h3 class="font-heading font-bold text-surface-800 group-hover:text-primary-500 transition-colors leading-snug mb-3">{{ Str::limit(\App\Support\Front::tidy($event->title), 80) }}</h3>
                    <div class="space-y-1.5 text-sm text-surface-400">
                        @if($event->date)
                        <p class="flex items-center gap-2"><i class="fas fa-calendar-alt text-primary-400 w-4 text-center"></i>{{ \Carbon\Carbon::parse($event->date)->format('l, F j, Y') }}</p>
                        @endif
                        @if($event->time)
                        <p class="flex items-center gap-2"><i class="fas fa-clock text-primary-400 w-4 text-center"></i>{{ $event->time }}</p>
                        @endif
                        @if($event->address)
                        <p class="flex items-center gap-2"><i class="fas fa-map-marker-alt text-primary-400 w-4 text-center"></i>{{ Str::limit($event->address, 50) }}</p>
                        @endif
                    </div>
                    <p class="text-sm text-surface-500 mt-3 line-clamp-2">{{ excerpt($event->description, 120) }}</p>
                    <span class="inline-flex items-center gap-1.5 text-sm font-medium text-primary-500 mt-4 group-hover:gap-2.5 transition-all">View Details <i class="fas fa-arrow-right text-xs"></i></span>
                </div>
            </a>
            @endforeach
        </div>

        @if($events->hasPages())
        <div class="mt-12 flex justify-center" data-aos="fade-up">
            {{ $events->links('pagination::tailwind') }}
        </div>
        @endif

        @else
        <div class="text-center py-20">
            <i class="fas fa-calendar-xmark text-5xl text-surface-200 mb-4"></i>
            <h3 class="text-xl font-heading font-bold text-surface-600 mb-2">No Events Yet</h3>
            <p class="text-surface-400">Check back soon for upcoming events.</p>
        </div>
        @endif
    </div>
</section>

@endsection
