{{--
  Find a screen by its name, or by what a student would call it.

  A native dialog: it sits above the tab bar, the activity bubble and any open
  sheet without a z-index of its own, keeps the focus inside and closes on
  Escape. The screens are in the page, so they are found at once and with no
  connection; courses, notices and books are asked for after a short pause.
--}}
@php
    $appFind = \App\Support\StudentNav::searchable();
    $appFindGroups = collect($appFind)->groupBy('group');
@endphp
<dialog id="stuSearch" class="stu-find" aria-label="{{ __('Search') }}" data-url="{{ route('student.search') }}">
    <form class="stu-find-bar" method="dialog" role="search">
        <i class="fas fa-search" aria-hidden="true"></i>
        <input type="text" inputmode="search" enterkeyhint="go" autocomplete="off" autocorrect="off" spellcheck="false" maxlength="60"
               placeholder="{{ __('Search: marks, receipt, timetable…') }}" aria-label="{{ __('Search the portal') }}" aria-controls="stuSearchList">
        <button type="button" class="stu-find-close">{{ __('nav_close') }}</button>
    </form>

    <div class="stu-find-list" id="stuSearchList">
        <p class="stu-find-none" hidden>{{ __('Nothing found for') }} “<b></b>”. {{ __('Try another word, for example fees, results or timetable.') }}</p>

        @foreach($appFindGroups as $group => $items)
        <section data-screens>
            <h6>{{ $group }}</h6>
            @foreach($items as $item)
            <a href="{{ $item['url'] }}" data-words="{{ $item['words'] }}">
                <i class="{{ $item['icon'] }}" aria-hidden="true"></i>
                <span>{{ $item['label'] }}</span>
            </a>
            @endforeach
        </section>
        @endforeach

        <div class="stu-find-more" aria-live="polite"></div>
    </div>
</dialog>
<script src="{{ asset('dashboard/js/search-match.js') }}?v={{ @filemtime(public_path('dashboard/js/search-match.js')) }}"></script>
<script src="{{ asset('dashboard/js/student-search.js') }}?v={{ @filemtime(public_path('dashboard/js/student-search.js')) }}"></script>
