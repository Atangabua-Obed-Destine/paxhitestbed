{{--
    The opening of an inner page: the way back, the title, one sentence, facts.

    $title    the page's name
    $lead     one sentence under it (optional)
    $crumbs   [[label, address], …] between Home and this page (optional)
    $picture  a photograph (optional; the crest on graph paper when there is none)
    $facts    short facts as text, or [label, address] (optional)
    $long     true for titles written by the office (news, events): smaller letters
--}}
@php $front = \App\Support\Front::class; $picture = $picture ?? null; $crest = $front::crest(); @endphp
<section class="fw-open fw-row">
    <div class="fw-frame fw-open__in">
        <div class="fw-open__say">
            <nav class="fw-crumbs" aria-label="{{ __('You are here') }}">
                <a href="{{ url('/') }}">{{ __('Home') }}</a>
                @foreach($crumbs ?? [] as [$label, $to])<a href="{{ $to }}">{{ \Illuminate\Support\Str::limit($label, 48) }}</a>@endforeach
            </nav>
            <h1 class="fw-words {{ !empty($long) ? 'is-long' : '' }}">{{ $front::words($title) }}</h1>
            @if(trim((string) ($lead ?? '')) !== '')<p class="fw-lead">{{ $lead }}</p>@endif
            @if($shown = array_filter($facts ?? []))
            <ul class="fw-open__facts">
                @foreach($shown as $fact)<li>@if(is_array($fact))<a href="{{ $fact[1] }}">{{ $fact[0] }}</a>@else{{ $fact }}@endif</li>@endforeach
            </ul>
            @endif
        </div>
        <div class="fw-open__pic {{ $picture ? '' : 'fw-paper' }}">
            @if($picture)<img class="p" src="{{ $picture }}" alt="" fetchpriority="high">
            @else<div class="fw-peek" aria-hidden="true">@if($crest)<img src="{{ $crest }}" alt="">@endif<i></i><i></i><i></i><i></i><i></i></div>@endif
        </div>
    </div>
    <div class="fw-line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></div>
</section>
