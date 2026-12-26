{{-- Starting a follow-up: who does it, by when, and a message if wanted. Opened by [data-act]. --}}
@php
    use App\Models\PerformanceFollowUp;
    $out = $of->marked()->isNotEmpty() && $of->marked()->min('step') === 4;
    $period = __(\App\Services\Academic\Performance::PERIODS[$of->period]) . ' ' . $of->session?->title;
    // No mark is ever written into a message: the person writing decides what to say.
    $texts = [
        'student' => [
            'meet' => [__('Please come and see me'), __("Good day,\n\nI would like to speak with you about your studies (:period). Please come and see me at the school this week, or answer here to say when you can come.", ['period' => $period])],
            'tutor' => [__('Extra help with your courses'), __("Good day,\n\nWe would like to help you with some of your courses. Please answer here to say when you are free, so that we can arrange extra classes.")],
            'counsel' => [__('Please see the counsellor'), __("Good day,\n\nPlease go and see the school counsellor this week. It is a private talk, to help you with your studies.")],
            'resit' => [__('About your courses'), __("Good day,\n\nPlease come and see me so that we can plan the courses you still have to pass, and the resit.")],
            'praise' => [__('Congratulations'), __("Good day,\n\nWe are pleased with your work this semester (:period). Congratulations, and keep it up.", ['period' => $period])],
        ],
        'course' => [
            'meet' => [__('About your course'), __("Good day,\n\nI would like to speak with you about your course (:period). Please say when you are free.", ['period' => $period])],
            'scripts' => [__('Exam scripts'), __("Good day,\n\nPlease bring a sample of the marked scripts of your course to my office (:period).", ['period' => $period])],
            'praise' => [__('Thank you'), __("Good day,\n\nThank you for your work on this course (:period). The students did well.", ['period' => $period])],
        ],
    ];
    $texts['lecturer'] = [
        'meet' => $texts['course']['meet'], 'scripts' => $texts['course']['scripts'], 'praise' => $texts['course']['praise'],
        'visit' => [__('A visit to your class'), __("Good day,\n\nI would like to visit one of your classes. Please tell me which day suits you.")],
    ];
    $me = (int) Auth::guard('web')->id();
@endphp
<dialog class="pf-dialog" id="pfAct" aria-labelledby="pfActTitle">
    <form method="post" action="{{ route('admin.performance.follow') }}" class="eq-form">
        @csrf
        @foreach($of->link() as $k => $v)<input type="hidden" name="of[{{ $k }}]" value="{{ $v }}">@endforeach
        <input type="hidden" name="about" value="">
        <div data-ids hidden></div>
        <div>
            <h5 id="pfActTitle">{{ __('Take action') }}</h5>
            <p class="eq-hint" style="margin:0" data-who></p>
        </div>
        <div>
            <label class="t" for="pfDo">{{ __('What should be done') }}</label>
            <select class="eq-select" id="pfDo" name="action" required></select>
        </div>
        <div style="display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
            <div>
                <label class="t" for="pfWho">{{ __('Who does it') }}</label>
                <select class="eq-select" id="pfWho" name="assigned_to" required>
                    @foreach($staff as $u)<option value="{{ $u->id }}" @selected((int) $u->id === $me)>{{ trim($u->first_name . ' ' . $u->last_name) }}{{ (int) $u->id === $me ? ' (' . __('you') . ')' : '' }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="t" for="pfDue">{{ __('By when') }}</label>
                <input class="eq-input" type="date" id="pfDue" name="due_on" min="{{ today()->format('Y-m-d') }}" value="{{ today()->addWeek()->format('Y-m-d') }}">
            </div>
        </div>
        <div>
            <label class="t" for="pfNote">{{ __('Note for the staff') }} <span style="font-weight:400">({{ __('optional, the student or lecturer does not see it') }})</span></label>
            <textarea class="eq-textarea" id="pfNote" name="note" rows="2" maxlength="2000"></textarea>
        </div>
        <label style="display:flex;gap:9px;align-items:center;margin:0;font-weight:600"><input type="checkbox" name="tell" value="1" style="width:18px;height:18px"> <span data-tell></span></label>
        <div class="pf-say" data-say hidden>
            @if(!$out)<div class="eq-warn">{{ __('These results are not all published yet. Do not write any marks here.') }}</div>@endif
            <div><label class="t" for="pfSubject">{{ __('Subject') }}</label><input class="eq-input" id="pfSubject" name="subject" maxlength="190"></div>
            <div><label class="t" for="pfBody">{{ __('Message') }}</label><textarea class="eq-textarea" id="pfBody" name="body" rows="6" maxlength="5000"></textarea>
                <span class="help">{{ __('Each person gets their own message in the school mailbox. Nobody sees who else got it.') }}</span></div>
        </div>
        <div class="eq-inline" style="gap:10px">
            <button class="eq-btn eq-btn-primary" data-go>{{ __('Start the follow-up') }}</button>
            <button type="button" class="eq-btn eq-btn-ghost" data-close>{{ __('Cancel') }}</button>
        </div>
    </form>
</dialog>
<script type="application/json" id="pfActData">{!! json_encode([
    'actions' => collect(PerformanceFollowUp::ACTIONS)->map(fn ($a) => collect($a)->map(fn ($l) => __($l))),
    'texts' => $texts,
    'tell' => ['student' => __('Also send them a message'), 'course' => __('Also send the lecturer a message'), 'lecturer' => __('Also send them a message')],
    'go' => [__('Start the follow-up'), __('Start the follow-up and send the message')],
    'more' => __('and :n more'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
