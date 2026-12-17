{{--
  Everything the bar does not reach directly.

  A sheet rather than a page, because opening it should not cost a navigation
  and closing it should put the student back exactly where they were.

  Built on Bootstrap's modal rather than something hand-rolled, so it keeps
  focus trapping, Escape, and the backdrop for free — and so it behaves the
  same as every other dialog in the portal. .app-sheet excludes it from the
  generic dialog-to-sheet styling, which it does not need: it is already one.

  Expects $appGroups from the bar.
--}}

<div class="modal fade app-sheet" id="appMore" tabindex="-1"
     aria-labelledby="appMoreLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">

            <div class="app-grab" aria-hidden="true"></div>

            <div class="app-sheet-head">
                <h6 id="appMoreLabel">{{ __('nav_everything') }}</h6>
                <button type="button" class="app-sheet-close" data-bs-dismiss="modal"
                        aria-label="{{ __('nav_close') }}">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>

            <div class="modal-body pt-0 pb-3">
                @php
                    $appMe = Auth::guard('student')->user();
                    $appProgrammes = isset($allEnrollments) && $allEnrollments->count() > 1 ? $allEnrollments : collect();
                    $appPhoto = $appMe && $appMe->photo
                        ? asset('uploads/student/' . $appMe->photo)
                        : asset('dashboard/images/user/avatar-' . (($appMe->gender ?? 0) == 1 ? 2 : 1) . '.jpg');
                @endphp

                <button type="button" class="app-find" data-stu-search>
                    <i class="fas fa-search" aria-hidden="true"></i>{{ __('Search the portal') }}
                </button>

                @if($appMe)
                <div class="app-me">
                    <img src="{{ $appPhoto }}" alt=""
                         onerror="this.onerror=null;this.src='{{ asset('dashboard/images/user/avatar-' . ($appMe->gender == 1 ? 2 : 1) . '.jpg') }}';">
                    <div class="app-me-who">
                        <b>{{ $appMe->first_name }} {{ $appMe->last_name }}</b>
                        <span>{{ $currentEnrollment->matricule ?? $appMe->student_id }}</span>
                    </div>
                    <button type="submit" form="logout-form" class="app-me-out">
                        <i class="fas fa-sign-out-alt" aria-hidden="true"></i>{{ __('Log out') }}
                    </button>
                </div>
                @endif

                {{-- The header's own switcher has no room on a phone. The click
                     is handled by the same script, through the class name. --}}
                @if($appProgrammes->isNotEmpty())
                <div class="app-group">
                    <div class="app-group-head">{{ __('My programmes') }}</div>
                    @foreach($appProgrammes as $programme)
                    <button type="button" class="app-link app-prog program-switch-item" data-enrollment-id="{{ $programme->id }}"
                            @if($programme->id == ($selectedEnrollmentId ?? null)) aria-current="true" @endif>
                        <i class="fas fa-graduation-cap" aria-hidden="true"></i>
                        <span>{{ $programme->program->title ?? '' }}<small>{{ $programme->matricule }}</small></span>
                        @if($programme->id == ($selectedEnrollmentId ?? null))
                        <span class="now">{{ __('Open now') }}</span>
                        @else
                        <i class="fas fa-chevron-right chev" aria-hidden="true"></i>
                        @endif
                    </button>
                    @endforeach
                </div>
                @endif

                {{-- Shown once the page has asked how the student stands. --}}
                <div class="app-group">
                    <button type="button" class="app-link" id="appMoreProgression" hidden>
                        <i class="fas fa-tasks" aria-hidden="true"></i>
                        <span>{{ __('Progression Status') }}</span>
                        <i class="fas fa-chevron-right chev" aria-hidden="true"></i>
                    </button>
                </div>

                @foreach($appGroups as $groupLabel => $items)
                <div class="app-group">
                    <div class="app-group-head">{{ $groupLabel }}</div>

                    @foreach($items as $item)
                    <a href="{{ $item['url'] }}" class="app-link {{ $item['active'] ? 'is-on' : '' }}"
                       @if($item['active']) aria-current="page" @endif>
                        <i class="{{ $item['icon'] }}" aria-hidden="true"></i>
                        <span>{{ $item['label'] }}</span>
                        <i class="fas fa-chevron-right chev" aria-hidden="true"></i>
                    </a>
                    @endforeach
                </div>
                @endforeach

                @if(isset($user_languages) && count($user_languages) > 1)
                <div class="app-group">
                    <div class="app-group-head">{{ trans_choice('module_language', 1) }}</div>
                    <div class="app-langs">
                        @foreach($user_languages as $user_language)
                        <a href="{{ route('version', $user_language->code) }}"
                           class="app-lang {{ ($version->code ?? null) === $user_language->code ? 'is-on' : '' }}">{{ $user_language->name }}</a>
                        @endforeach
                    </div>
                </div>
                @endif
            </div>

        </div>
    </div>
</div>
