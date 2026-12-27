{{--
    The school's greeting for the season: a night sky, a tree of turning lights,
    the crest rising from behind the edge, and the wish itself.

    $size  'stage'  the window on the website's front page
           'card'   the top of a dashboard; it can be closed, and stays closed
           'note'   the sign-in pages
    $who   the person's first name, when there is one
    $place a word of its own for each, when a page holds two

    Nothing at all outside the season (App\Support\Festive). The movement is in
    public/festive/festive.js; without it, or for someone who asked their device
    for less motion, the same picture stands still.
--}}
@php $fx = \App\Support\Festive::class; @endphp
@if ($fx::on())
@php
    $size = $size ?? 'card';
    $who = trim((string) ($who ?? ''));
    $fxYear = $fx::year();
    $fxNew = $fx::isNewYear();
    $fxCrest = \App\Support\AppIcons::url(192);
    $fxId = 'fx-' . $size . ($place ?? '');
@endphp
@once('festive-css')<link rel="stylesheet" href="{{ $fx::asset('festive.css') }}">@endonce
<section class="fx fx--{{ $size }} {{ $fxNew ? 'is-newyear' : 'is-christmas' }}" id="{{ $fxId }}" data-fx
         data-midnight="{{ $fx::newYear()->getTimestampMs() }}" data-now="{{ now()->getTimestampMs() }}" data-key="{{ $fx::key() }}"
         aria-label="{{ __('Season\'s greetings') }}">
    @if ($size === 'card')
    <script>try { if (localStorage.getItem(@json($fx::key()))) document.getElementById(@json($fxId)).hidden = true; } catch (e) {}</script>
    @endif
    <canvas class="fx__sky" aria-hidden="true"></canvas>

    <div class="fx__in">
        <div class="fx__from">
            @if ($fxCrest)<span class="fx__crest"><img src="{{ $fxCrest }}" alt="" width="64" height="64"></span>@endif
            <p>
                <b>{{ institution_name() }}</b>
                <span>{{ $size !== 'card' ? __('wishes everyone') : ($who !== '' ? __('wishes you, :name,', ['name' => $who]) : __('wishes you')) }}{{ $fxNew ? '' : ' ' . __('a') }}</span>
            </p>
        </div>

        @php
            $fxNumber = '<span class="fx__year" role="img" aria-label="' . $fxYear . '"><span aria-hidden="true">' . substr((string) $fxYear, 0, -1)
                . '<span class="fx__roll"><i>' . substr((string) ($fxYear - 1), -1) . '</i><i>' . substr((string) $fxYear, -1) . '</i></span></span></span>';
        @endphp
        <p class="fx__wish">
            @if ($fxNew)
                <span class="fx__little">{{ __('a merry Christmas and a') }}</span>
                <span class="fx__big"><span class="fx__shine">{{ __('Happy New Year') }}</span> {!! $fxNumber !!}</span>
            @else
                <span class="fx__big"><span class="fx__shine">{{ __('Merry Christmas') }}</span></span>
                <span class="fx__little fx__little--after">{{ __('and a happy new year') }} {!! $fxNumber !!}</span>
            @endif
        </p>

        @if ($size !== 'note')
        <p class="fx__say">
            {{ $fxNew
                ? __('May :year bring you health, peace and good work, and may God bless your home.', ['year' => $fxYear])
                : __('Thank you for :last. May the joy of Christmas fill your home, and stay with you all through the new year.', ['last' => $fxYear - 1]) }}
        </p>
        @endif

        <p class="fx__more">
            <span lang="fr">Joyeux Noël et Bonne Année {{ $fxYear }}</span>
            @unless ($fxNew)<span class="fx__count" data-fx-count hidden>{{ __('New year in') }} <b></b></span>@endunless
        </p>
    </div>

    <button type="button" class="fx__tree" data-fx-tree title="{{ __('Press the tree') }}" aria-label="{{ __('Press the tree for confetti') }}"></button>
    @if ($size === 'card')
    <button type="button" class="fx__x" data-fx-close title="{{ __('Close') }}" aria-label="{{ __('Close the greeting') }}">&times;</button>
    @endif
    <span class="fx__line" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
</section>
@once('festive-js')<script src="{{ $fx::asset('festive.js') }}" defer></script>@endonce
@endif
