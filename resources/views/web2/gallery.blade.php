{{--
    ================================================================
    GALLERY — {{ \App\Support\Front::tidy(institution_name()) }}
    Masonry-style lightbox gallery with Alpine.js
    ================================================================
--}}
@extends('web2.layouts.master')

@section('title', 'Gallery — ' . (institution_code()))
@section('description', 'Explore our photo gallery — campus life, academic events, ceremonies, and community moments at ' . institution_name() . '.')

@section('content')

{{-- HERO --}}
@include('web2.partials.opening', ['title' => __('Pictures'), 'lead' => __('Learning, faith and community at the institute, in photographs.')])

{{-- GALLERY GRID --}}
@php
    /*
     * Filtered ONCE, here, and both loops below read the filtered list.
     *
     * The lightbox array and the visible grid are two passes over the same
     * collection, and the grid passes its loop index into open($idx) to say
     * which picture to show. Filter one and not the other and every click
     * after the first missing file opens the wrong photo -- so the list has
     * to be narrowed before either of them runs, not inside them.
     *
     * 28 of this install's 28 gallery rows name a file that is not on disk,
     * which is what made this page a wall of broken images.
     */
    $galleries = collect($galleries)
        ->map(fn ($g) => tap($g, fn ($row) => $row->resolved_url = upload_or('gallery', $row->attach)))
        ->filter(fn ($g) => $g->resolved_url !== null)
        ->values();
@endphp
<section class="py-16 lg:py-20 bg-white"
    x-data="{
        lightbox: false,
        current: 0,
        images: [
            @foreach($galleries as $g)
            { src: '{{ $g->resolved_url }}', title: '{{ addslashes($g->title) }}' },
            @endforeach
        ],
        open(idx) { this.current = idx; this.lightbox = true; document.body.style.overflow = 'hidden'; },
        close() { this.lightbox = false; document.body.style.overflow = ''; },
        prev() { this.current = this.current > 0 ? this.current - 1 : this.images.length - 1; },
        next() { this.current = this.current < this.images.length - 1 ? this.current + 1 : 0; }
    }"
    @keydown.escape.window="close()"
    @keydown.left.window="if(lightbox) prev()"
    @keydown.right.window="if(lightbox) next()"
>
    <div class="section-container">
        @if($galleries->count())

        {{-- Counter --}}
        <p class="text-surface-400 text-sm mb-6" data-aos="fade-up">{{ $galleries->count() }} photo{{ $galleries->count() != 1 ? 's' : '' }}</p>

        {{-- Masonry-ish grid --}}
        <div class="columns-1 sm:columns-2 lg:columns-3 xl:columns-4 gap-4 space-y-4">
            @foreach($galleries as $idx => $gallery)
            <div class="break-inside-avoid cursor-pointer group" @click="open({{ $idx }})" data-aos="fade-up" data-aos-delay="{{ min($idx * 50, 300) }}">
                <div class="relative rounded-xl overflow-hidden">
                    <img src="{{ $gallery->resolved_url }}" alt="{{ $gallery->title }}"
                         class="w-full object-cover group-hover:scale-105 transition-transform duration-500" loading="lazy">
                    <div class="absolute inset-0 bg-gradient-to-t from-black/60 via-transparent to-transparent opacity-0 group-hover:opacity-100 transition-opacity duration-300 flex items-end p-4">
                        <div>
                            <p class="text-white font-semibold text-sm leading-snug">{{ $gallery->title }}</p>
                            <span class="text-white/70 text-xs flex items-center gap-1 mt-1"><i class="fas fa-expand-alt"></i> Click to enlarge</span>
                        </div>
                    </div>
                </div>
            </div>
            @endforeach
        </div>

        {{-- Lightbox --}}
        <div x-show="lightbox" x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/90 backdrop-blur-sm p-4" style="display:none;">
            {{-- Close --}}
            <button @click="close()" class="absolute top-4 right-4 z-10 w-10 h-10 rounded-full bg-white/10 text-white flex items-center justify-center hover:bg-white/20 transition-colors text-xl">
                <i class="fas fa-times"></i>
            </button>
            {{-- Prev --}}
            <button @click="prev()" class="absolute left-4 top-1/2 -translate-y-1/2 z-10 w-12 h-12 rounded-full bg-white/10 text-white flex items-center justify-center hover:bg-white/20 transition-colors">
                <i class="fas fa-chevron-left"></i>
            </button>
            {{-- Next --}}
            <button @click="next()" class="absolute right-4 top-1/2 -translate-y-1/2 z-10 w-12 h-12 rounded-full bg-white/10 text-white flex items-center justify-center hover:bg-white/20 transition-colors">
                <i class="fas fa-chevron-right"></i>
            </button>
            {{-- Image --}}
            <div class="max-w-5xl max-h-[85vh] flex flex-col items-center" @click.outside="close()">
                <img :src="images[current]?.src" :alt="images[current]?.title" class="max-w-full max-h-[75vh] object-contain rounded-lg shadow-2xl">
                <p class="text-white/80 text-sm mt-4 text-center" x-text="images[current]?.title"></p>
                <p class="text-white/40 text-xs mt-1" x-text="(current + 1) + ' / ' + images.length"></p>
            </div>
        </div>

        @else
        <div class="text-center py-20">
            <i class="fas fa-images text-5xl text-surface-200 mb-4"></i>
            <h3 class="text-xl font-heading font-bold text-surface-600 mb-2">No Photos Yet</h3>
            <p class="text-surface-400">Check back soon for new gallery additions.</p>
        </div>
        @endif
    </div>
</section>

@endsection
