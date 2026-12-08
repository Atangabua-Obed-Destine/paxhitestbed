{{--
    The activity bubble (App\Services\Activity), on every staff, student and applicant page; replaced the
    chat assistant. Modelled on PosInnova's activity widget:
      - collapsed: a round button floating over the page; the badge counts what needs the person now (red)
        or everything listed (grey); a pulse while something needs them. Drag it to either side: it stays
        there on this device.
      - open: a panel beside it (a sheet from the bottom on a phone), grouped NEEDS YOU NOW / NOT FINISHED /
        IN PROGRESS / REMINDERS, each line with one button; "Later" puts a reminder off until tomorrow.
      - something new that needs them: a chime, the tab title flashing and a short card beside the button.
      - "Ask": questions answered from the person's own records (App\Services\Activity\AskService).
      - quick tasks: a few guided steps inside the panel, ending on a check screen ticked before
        anything is saved (App\Services\Activity\Tasks, public/dashboard/js/activity-tasks.js).
    Usage: @include('components.activity-bubble', ['portal' => 'staff'|'student'|'applicant'])
--}}
@php
    $actGuard = ['staff' => 'web', 'student' => 'student', 'applicant' => 'applicant'][$portal] ?? null;
    $actPerson = $actGuard ? \Illuminate\Support\Facades\Auth::guard($actGuard)->user() : null;
    $actData = null;
    if ($actPerson) {
        try {
            $actData = \App\Services\Activity\Activity::forPage($portal, $actPerson);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Activity bubble failed', ['portal' => $portal, 'error' => $e->getMessage()]);
            $actData = ['items' => [], 'needs' => 0, 'total' => 0, 'poll' => 60];
        }
    }
@endphp
@if($actPerson && $actData !== null)
    @php
        $actRoutes = [
            'staff' => ['admin.activity', 'admin.activity.ask'],
            'student' => ['student.activity', 'student.activity.ask'],
            'applicant' => ['application.activity', 'application.activity.ask'],
        ][$portal];
        $actAsk = \App\Services\Activity\Activity::askOn($portal);
        $actLeft = $actAsk ? app(\App\Services\Activity\AskService::class)->left($portal, $actPerson) : 0;
        $actLinks = \App\Services\Activity\Activity::links($portal, $actPerson);
        // quick tasks (App\Services\Activity\Tasks): only those this person may do
        $actTasks = \App\Services\Activity\Tasks\Tasks::for($portal, $actPerson);
        $actStarters = [
            'staff' => [__('What is waiting for me?'), __('Where do I record a payment?'), __('What do I teach today?')],
            'student' => [__('How much do I still owe?'), __('What is my CGPA?'), __('Which courses do I still owe?'), __('When is my next exam?')],
            'applicant' => [__('Where is my application?'), __('What do I still need to do?'), __('Which programmes can I apply for?')],
        ][$portal];
        $actConfig = [
            'portal' => $portal,
            'list' => route($actRoutes[0]),
            'ask' => $actAsk ? route($actRoutes[1]) : null,
            'data' => $actData,
            'left' => $actLeft,
            'tasks' => $actTasks ?: null,
            'TL' => $actTasks ? \App\Services\Activity\Tasks\Tasks::words() : null,
            'currency' => $actTasks ? \App\Services\Activity\Tasks\Tasks::currency() : null,
            'L' => [
                'title' => __('Your activity'), 'empty' => __('Nothing needs you right now.'),
                'g_now' => __('Needs you now'), 'g_unfinished' => __('Not finished'), 'g_progress' => __('In progress'), 'g_remind' => __('Reminders'),
                'btn' => __('Your activity'), 'btn_needs' => __(':n need you'), 'btn_total' => __(':n listed'),
                'sound_on' => __('Sound on'), 'sound_off' => __('Sound off'), 'flash' => __('(:n) Needs you'),
                'later' => __('Later'), 'later_title' => __('Hide until tomorrow'), 'peek' => __('Needs you'),
                'ask_title' => __('Ask'), 'thinking' => __('Looking at your records…'), 'left' => __(':n questions left today'),
                'network' => __('Ask could not be reached. Check your connection and try again.'),
            ],
        ];
    @endphp
    <link rel="stylesheet" href="{{ asset('dashboard/css/activity-bubble.css') }}?v={{ @filemtime(public_path('dashboard/css/activity-bubble.css')) }}">

    <div class="pax-actw" id="pax_act" hidden>
        <button type="button" class="pax-act-btn" id="pax_act_btn" aria-expanded="false" aria-controls="pax_act_panel" aria-label="{{ __('Your activity') }}">
            <i class="fas fa-clipboard-list" aria-hidden="true"></i><span class="pax-act-badge" id="pax_act_badge" hidden></span>
        </button>
        <div class="pax-act-peek" id="pax_act_peek" hidden role="status" aria-live="assertive"><b></b><span></span></div>
    </div>
    <div class="pax-act-back" id="pax_act_back" hidden></div>
    <section class="pax-act-panel" id="pax_act_panel" hidden role="dialog" aria-labelledby="pax_act_title">
        <div class="pax-act-grab" aria-hidden="true"></div>
        <div class="pax-act-head">
            <h3 id="pax_act_title">{{ __('Your activity') }}</h3>
            <button type="button" class="pax-act-mute" id="pax_act_mute"></button>
            <button type="button" class="pax-act-x" id="pax_act_close" aria-label="{{ __('Close') }}">&times;</button>
        </div>
        @if($actAsk)
            <button type="button" class="pax-ask-open" id="pax_ask_open"><i class="fas fa-comment-dots" aria-hidden="true"></i> {{ __('Ask about your records') }} <i class="fas fa-chevron-right pax-ask-caret" aria-hidden="true"></i></button>
            <div class="pax-ask-view" id="pax_ask_view" hidden>
                <div class="pax-ask-bar">
                    <button type="button" class="pax-ask-back" id="pax_ask_back"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('Back to your activity') }}</button>
                    <button type="button" class="pax-ask-new" id="pax_ask_new">{{ __('New question') }}</button>
                </div>
                <div class="pax-ask-msgs" id="pax_ask_msgs" aria-live="polite">
                    <div class="pax-ask-intro">{{ __('Ask about your own records. Answers come from what the system holds about you, and may be wrong: check the screen it points to before acting on it.') }}</div>
                    <div class="pax-ask-sugg" id="pax_ask_sugg">
                        @foreach($actStarters as $q)
                            <button type="button" class="pax-ask-chip">{{ $q }}</button>
                        @endforeach
                    </div>
                </div>
                <form class="pax-ask-form" id="pax_ask_form">
                    <textarea id="pax_ask_q" rows="1" maxlength="600" placeholder="{{ __('Type your question') }}" aria-label="{{ __('Type your question') }}"></textarea>
                    <button type="submit" id="pax_ask_send" aria-label="{{ __('Send') }}"><i class="fas fa-paper-plane" aria-hidden="true"></i></button>
                </form>
                <div class="pax-ask-foot" id="pax_ask_left"></div>
            </div>
        @endif
        @if(count($actTasks))
            <div class="pax-task-tiles" id="pax_task_tiles" aria-label="{{ __('Do it here') }}">
                @foreach($actTasks as $taskKey => $task)
                    <button type="button" class="pax-task-tile" data-pax-task="{{ $taskKey }}">
                        <span class="pax-act-ic" style="background:{{ $task['color'] }}22;color:{{ $task['color'] }}"><i class="fas {{ $task['icon'] }}" aria-hidden="true"></i></span>
                        <span><b>{{ $task['title'] }}</b><small>{{ $task['sub'] }}</small></span>
                    </button>
                @endforeach
            </div>
            <div class="pax-task-view" id="pax_task_view" hidden>
                <div class="pax-task-bar">
                    <button type="button" class="pax-ask-back" id="pax_task_back0"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('Back to your activity') }}</button>
                    <span class="pax-task-step" id="pax_task_step"></span>
                </div>
                <div class="pax-task-prog" id="pax_task_prog" hidden></div>
                <div class="pax-task-body" id="pax_task_body" aria-live="polite"></div>
                <div class="pax-task-nav" id="pax_task_nav" hidden>
                    <button type="button" class="pax-task-btn" id="pax_task_prev"></button>
                    <button type="button" class="pax-task-btn go" id="pax_task_next"></button>
                </div>
            </div>
        @endif
        <div class="pax-act-list" id="pax_act_list"></div>
        @if(count($actLinks))
            <div class="pax-act-foot">
                @foreach($actLinks as [$href, $icon, $text])
                    <a href="{{ $href }}"><i class="fas {{ $icon }}" aria-hidden="true"></i> {{ $text }}</a>
                @endforeach
            </div>
        @endif
    </section>
    <script>window.PAX_ACT = {!! json_encode($actConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};</script>
    <script src="{{ asset('dashboard/js/activity-bubble.js') }}?v={{ @filemtime(public_path('dashboard/js/activity-bubble.js')) }}" defer></script>
    @if(count($actTasks))
        <script src="{{ asset('dashboard/js/activity-tasks.js') }}?v={{ @filemtime(public_path('dashboard/js/activity-tasks.js')) }}" defer></script>
    @endif
@endif
