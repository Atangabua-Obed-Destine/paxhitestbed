{{--
    ================================================================
    FACULTIES LISTING — {{ \App\Support\Front::tidy(institution_name()) }}
    ================================================================
--}}
@extends('web2.layouts.master')

@section('title', 'Faculties — ' . (institution_code()))
@section('description', 'Explore the faculties at ' . institution_name() . ' — each committed to academic excellence and moral formation.')

@section('content')

{{-- PAGE HERO --}}
@include('web2.partials.opening', ['title' => __('Faculties and schools'), 'lead' => __('Each brings together the teachers and the programmes of one field.'), 'facts' => [trans_choice('{1} :n faculty|[2,*] :n faculties and schools', $faculties->count(), ['n' => $faculties->count()])]])

{{-- FACULTIES GRID --}}
<section class="py-16 lg:py-24 bg-surface-50">
    <div class="section-container">
        @if($faculties->count() > 0)
        <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
            @foreach($faculties as $faculty)
            <a href="{{ url('/faculties/'.$faculty->slug) }}"
               class="group relative bg-white rounded-2xl shadow-sm border border-surface-100 overflow-hidden hover:shadow-xl hover:-translate-y-1 transition-all duration-300"
               data-aos="fade-up" data-aos-delay="{{ ($loop->index % 2) * 100 }}">

                {{-- Banner Image --}}
                <div class="relative h-52 overflow-hidden">
                    @if(upload_or('faculties', $faculty->featured_image))
                    <img src="{{ upload_or('faculties', $faculty->featured_image) }}"
                         alt="{{ $faculty->title }}"
                         class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-700"
                         loading="lazy">
                    @else
                    <div class="w-full h-full bg-gradient-to-br from-primary-400 to-primary-600"></div>
                    @endif
                    <div class="absolute inset-0 bg-gradient-to-t from-primary-900/80 via-primary-900/20 to-transparent"></div>

                    {{-- Program count badge --}}
                    @if($faculty->programs_count)<div class="absolute top-4 right-4">
                        <span class="badge badge-accent text-xs flex items-center gap-1">
                            <i class="fas fa-book"></i>
                            {{ trans_choice('{1} :n programme|[2,*] :n programmes', $faculty->programs_count, ['n' => $faculty->programs_count]) }}
</span>
                    </div>@endif

                    {{-- Title on image --}}
                    <div class="absolute bottom-0 left-0 right-0 p-6">
                        <h3 class="text-xl lg:text-2xl font-heading font-bold text-white leading-tight">{{ \App\Support\Front::tidy($faculty->title) }}</h3>
                    </div>
                </div>

                {{-- Content --}}
                <div class="p-6">
                    @if($faculty->excerpt)
                    <p class="text-surface-500 text-sm leading-relaxed mb-4 line-clamp-3">{{ $faculty->excerpt }}</p>
                    @elseif($faculty->description)
                    <p class="text-surface-500 text-sm leading-relaxed mb-4 line-clamp-3">{{ excerpt($faculty->description, 150) }}</p>
                    @endif

                    {{-- Dean info --}}
                    @if($faculty->dean_name)
                    <div class="flex items-center gap-3 pt-4 border-t border-surface-100">
                        @if(upload_or('faculties/deans', $faculty->dean_photo))
                        <img src="{{ upload_or('faculties/deans', $faculty->dean_photo) }}" alt="{{ $faculty->dean_name }}" class="w-10 h-10 rounded-full object-cover ring-2 ring-primary-100">
                        @else
                        <div class="w-10 h-10 rounded-full bg-primary-50 flex items-center justify-center"><i class="fas fa-user text-primary-300"></i></div>
                        @endif
                        <div>
                            <div class="text-sm font-semibold text-surface-700">{{ $faculty->dean_name }}</div>
                            <div class="text-xs text-surface-400">Dean of Faculty</div>
                        </div>
                        <i class="fas fa-arrow-right text-primary-400 ml-auto group-hover:translate-x-1 group-hover:text-accent-500 transition-all"></i>
                    </div>
                    @else
                    <div class="flex items-center justify-end">
                        <span class="text-sm font-semibold text-primary-500 group-hover:text-accent-500 transition-colors inline-flex items-center gap-1">
                            Explore <i class="fas fa-arrow-right text-xs group-hover:translate-x-1 transition-transform"></i>
                        </span>
                    </div>
                    @endif
                </div>
            </a>
            @endforeach
        </div>
        @else
        <div class="text-center py-20">
            <i class="fas fa-university text-5xl text-surface-200 mb-4"></i>
            <h3 class="text-xl font-heading font-bold text-surface-700 mb-2">No Faculties Available</h3>
            <p class="text-surface-400">Check back soon for updates.</p>
        </div>
        @endif
    </div>
</section>

@endsection
