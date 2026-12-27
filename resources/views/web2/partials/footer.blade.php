{{-- The website's footer, on every public page. --}}
@php
    $front = \App\Support\Front::class;
    $contact = $front::contact();
    $social = \App\Models\Web\SocialSetting::first();
    $papers = \App\Models\Web\Resource::where('status', 1)->orderBy('sort_order')->take(4)->get();
    $crest = $front::crest();
    $places = [
        __('Study') => [[__('Programmes'), '/programs'], [__('Faculties and schools'), '/faculties'], [__('How to apply'), '/admissions'], [__('Questions and answers'), '/faq']],
        __('The institute') => [[__('About'), '/about'], [__('Research'), '/projects'], [__('Life on campus'), '/campus-life'], [__('News'), '/news'], [__('Events'), '/event']],
    ];
@endphp
<footer class="fw-foot">
    <div class="fw-line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
    <div class="fw-foot__in">
        <div class="fw-foot__who">
            @if($crest)<img src="{{ $crest }}" alt="" width="68" height="68" loading="lazy">@endif
            <b>{{ $front::tidy(institution_name()) }}</b>
            @if(site_subtitle() !== '')<p>{{ site_subtitle() }}</p>@endif
            <p>{{ __('A Catholic institution of higher learning, forming men and women for the service of Church and society.') }}</p>
            @if($social)
            <div class="fw-social">
                @foreach(['facebook' => ['Facebook', 'fa-facebook-f'], 'instagram' => ['Instagram', 'fa-instagram'], 'twitter' => ['X', 'fa-x-twitter'], 'youtube' => ['YouTube', 'fa-youtube'], 'linkedin' => ['LinkedIn', 'fa-linkedin-in'], 'tiktok' => ['TikTok', 'fa-tiktok']] as $key => [$label, $icon])
                @if(!empty($social->$key))<a href="{{ $social->$key }}" target="_blank" rel="noopener" aria-label="{{ $label }}"><i class="fab {{ $icon }}" aria-hidden="true"></i></a>@endif
                @endforeach
            </div>
            @endif
        </div>
        <div class="fw-foot__cols">
            @foreach($places as $title => $links)
            <nav aria-label="{{ $title }}">
                <h3>{{ $title }}</h3>
                <ul>@foreach($links as [$label, $to])<li><a href="{{ url($to) }}">{{ $label }}</a></li>@endforeach</ul>
            </nav>
            @endforeach
            <nav aria-label="{{ __('Students and staff') }}">
                <h3>{{ __('Students and staff') }}</h3>
                <ul>
                    <li><a href="{{ url('student/login') }}">{{ __('Student portal') }}</a></li>
                    <li><a href="{{ url('admin/login') }}">{{ __('Staff portal') }}</a></li>
                    <li><a href="{{ url('/downloads') }}">{{ __('Documents') }}</a></li>
                    @foreach($papers->take(2) as $paper)<li><a href="{{ route('resource.download', $paper) }}">{{ $front::tidy($paper->title) }}</a></li>@endforeach
                </ul>
            </nav>
            @if($contact)
            <div>
                <h3>{{ __('Reach us') }}</h3>
                <ul>
                    @if($contact->address)<li><span>{{ $contact->address }}</span></li>@endif
                    @if($contact->phone)<li><a href="tel:{{ preg_replace('/[^+\d]/', '', explode('/', $contact->phone)[0]) }}">{{ $contact->phone }}</a></li>@endif
                    @if($contact->email)<li><a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a></li>@endif
                    @if(!empty($contact->working_hour))<li><span>{{ $contact->working_hour }}</span></li>@endif
                </ul>
            </div>
            @endif
        </div>
    </div>
    <div class="fw-foot__legal">
        <div>
            <span>&copy; {{ date('Y') }} {{ $front::tidy(institution_name()) }}</span>
            <nav aria-label="{{ __('More') }}">
                @foreach($footer_pages ?? [] as $page)<a href="{{ url('/page/' . $page->slug) }}">{{ $page->title }}</a>@endforeach
                <a href="{{ url('/sitemap.xml') }}">{{ __('Sitemap') }}</a>
            </nav>
        </div>
    </div>
</footer>
