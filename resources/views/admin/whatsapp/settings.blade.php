@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.whatsapp._style')
@php
    use App\Models\WhatsAppAccount;
    use App\Services\WhatsApp\Texts;
    $training = WhatsAppAccount::training();
    $connected = $account->connected();
    $days = $account->setting('days_before');
    $deadline = $account->setting('deadline_days');
    $modeWords = [WhatsAppAccount::OFF => __('Not sent'), WhatsAppAccount::CHECK => __('I check the list first'), WhatsAppAccount::AUTO => __('Sent by itself')];
    $approval = function (string $kind) use ($account) {
        $t = $account->template($kind);
        return match ($t['status']) {
            'APPROVED' => ['good', __('Approved by Meta')],
            'PENDING', 'IN_APPEAL' => ['acc', __('Meta is looking at it')],
            'REJECTED' => ['bad', __('Refused by Meta')],
            'PAUSED', 'DISABLED', 'FLAGGED' => ['bad', __('Stopped by Meta')],
            null => ['muted', __('Not sent to Meta yet')],
            default => ['warn', $t['status']],
        };
    };
    $callback = rtrim(config('app.url'), '/') . '/whatsapp/webhook';
    $quality = ['GREEN' => __('Good'), 'YELLOW' => __('Some people complained'), 'RED' => __('Many people complained')];
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('WhatsApp settings') }}</h4>
                <p class="eq-sub">{{ __('Messages the system sends by itself, from the school\'s own number, to people who said yes.') }}</p>
            </div>
            @can('whatsapp-view')<div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.whatsapp-office.index') }}">{{ __('Messages') }}</a></div>@endcan
        </div>

        <div class="wo-stack">
            @if($errors->any())
            <div class="eq-stop" role="alert" style="margin:0">{{ __('Not saved:') }} {{ $errors->first() }}</div>
            @endif
            @if($account->problem && !$training)
            <div class="eq-stop" role="alert" style="margin:0"><b>{{ __('Sending has stopped.') }}</b> {{ $account->problem }} {{ __('When it is put right, press "Check the connection".') }}</div>
            @endif
            @if($training)
            <div class="eq-info">{{ __('This is the training copy. Everything can be tried, and nothing is ever really sent.') }}</div>
            @endif

            {{-- What, when and to whom --}}
            <form class="eq-card" method="post" action="{{ route('admin.whatsapp-office.save') }}">
                @csrf
                <input type="hidden" name="form" value="what">
                <label class="eq-check" style="font-weight:600"><input type="checkbox" name="enabled" value="1" @checked(old('form') === 'what' ? old('enabled') : $account->enabled) @disabled(!$connected && !$training)> {{ __('The system may send WhatsApp messages') }}</label>
                @if(!$connected && !$training)<p class="eq-hint">{{ __('This can be ticked once the school\'s number is connected, further down.') }}</p>@endif

                <h5 class="wo-h" style="margin-top:20px">{{ __('Which messages') }}</h5>
                @foreach(Texts::kinds() as $kind)
                @php [$tone, $said] = $approval($kind); $mode = old("modes.{$kind}", $account->mode($kind)); @endphp
                <div class="wo-kind">
                    <div>
                        <b id="k-{{ $kind }}">{{ Texts::label($kind) }}</b>
                        <div class="wo-small">{{ Texts::who($kind) }}
                            @unless($training)<span class="eq-pill {{ $tone }}" style="margin-left:6px">{{ $said }}</span>@endunless
                        </div>
                    </div>
                    <select class="eq-select" name="modes[{{ $kind }}]" aria-labelledby="k-{{ $kind }}">
                        @foreach(Texts::modes($kind) as $m)<option value="{{ $m }}" @selected($mode === $m)>{{ $modeWords[$m] }}</option>@endforeach
                    </select>
                    <details class="wo-more"><summary>{{ __('Read the message') }}</summary>
                        <div class="wo-bubble">{{ Texts::fill($kind, Texts::example($kind)) }}</div>
                        @if($account->template($kind)['reason'])<p class="eq-hint" style="color:var(--eq-bad)">{{ __('Meta said: :why', ['why' => $account->template($kind)['reason']]) }}</p>@endif
                    </details>
                </div>
                @endforeach

                <h5 class="wo-h" style="margin-top:22px">{{ __('When') }}</h5>
                <div class="eq-form" style="max-width:none">
                    <div class="eq-grid2">
                        <div>
                            <label class="t" for="days_before_1">{{ __('Remind of a fee before its date') }}</label>
                            <div class="eq-inline">
                                <input class="eq-input" type="number" min="0" max="60" id="days_before_1" name="days_before_1" value="{{ old('days_before_1', $days[0] ?? 7) }}" required style="max-width:84px"> {{ __('days before, and again') }}
                                <input class="eq-input" type="number" min="0" max="60" name="days_before_2" value="{{ old('days_before_2', $days[1] ?? '') }}" style="max-width:84px" aria-label="{{ __('Second reminder, days before') }}"> {{ __('days before') }}
                            </div>
                        </div>
                        <div>
                            <label class="t" for="late_every">{{ __('Remind of a late fee') }}</label>
                            <div class="eq-inline">{{ __('every') }}
                                <input class="eq-input" type="number" min="3" max="90" id="late_every" name="late_every" value="{{ old('late_every', $account->setting('late_every')) }}" required style="max-width:84px"> {{ __('days, at most') }}
                                <input class="eq-input" type="number" min="1" max="12" name="late_times" value="{{ old('late_times', $account->setting('late_times')) }}" required style="max-width:84px" aria-label="{{ __('At most this many times') }}"> {{ __('times') }}
                            </div>
                        </div>
                        <div>
                            <label class="t" for="deadline_1">{{ __('Remind lecturers before marks close') }}</label>
                            <div class="eq-inline">
                                <input class="eq-input" type="number" min="0" max="30" id="deadline_1" name="deadline_1" value="{{ old('deadline_1', $deadline[0] ?? 3) }}" required style="max-width:84px"> {{ __('days before, and again') }}
                                <input class="eq-input" type="number" min="0" max="30" name="deadline_2" value="{{ old('deadline_2', $deadline[1] ?? '') }}" style="max-width:84px" aria-label="{{ __('Second reminder, days before') }}"> {{ __('days before') }}
                            </div>
                        </div>
                        <div>
                            <label class="t" for="from">{{ __('Messages leave only between') }}</label>
                            <div class="eq-inline">
                                <input class="eq-input" type="time" id="from" name="from" value="{{ old('from', $account->setting('from')) }}" required style="max-width:130px"> {{ __('and') }}
                                <input class="eq-input" type="time" name="until" value="{{ old('until', $account->setting('until')) }}" required style="max-width:130px" aria-label="{{ __('Until') }}">
                            </div>
                            <label class="eq-check" style="margin-top:8px"><input type="checkbox" name="sunday" value="1" @checked(old('form') === 'what' ? old('sunday') : $account->setting('sunday'))> {{ __('Also on Sundays') }}</label>
                        </div>
                    </div>
                </div>

                <h5 class="wo-h" style="margin-top:22px">{{ __('To whom') }}</h5>
                <p class="eq-hint" style="margin:0 0 10px">{{ __('WhatsApp requires that people agree first. Nobody is written to before they said yes, and STOP ends it at once.') }}</p>
                <label class="eq-check"><input type="checkbox" name="ask" value="1" @checked(old('form') === 'what' ? old('ask') : $account->setting('ask'))> {{ __('Ask students, applicants and lecturers on their own page whether the school may write to them') }}</label>
                <label class="eq-check" style="margin-top:8px"><input type="checkbox" name="parents" value="1" @checked(old('form') === 'what' ? old('parents') : $account->setting('parents'))> {{ __('Also write to the parent about fees, when the student agrees to it') }}</label>
                <div style="margin-top:18px"><button class="eq-btn eq-btn-primary">{{ __('Save') }}</button></div>
            </form>

            {{-- The connection --}}
            <section class="eq-card" id="connection">
                <h5 class="wo-h">{{ __('The school\'s number') }}</h5>
                @if($connected)
                <dl class="wo-state" style="margin:10px 0 14px">
                    <div><dt>{{ __('Number') }}</dt><dd>{{ $account->display_number ?: '—' }}</dd></div>
                    <div><dt>{{ __('Name people see') }}</dt><dd>{{ $account->verified_name ?: '—' }}</dd></div>
                    <div><dt>{{ __('People in 24 hours') }}</dt><dd>{{ $account->dailyLimit() === PHP_INT_MAX ? __('No limit') : number_format($account->dailyLimit()) }}</dd></div>
                    <div><dt>{{ __('How people take it') }}</dt><dd>{{ $quality[$account->quality] ?? __('Not known yet') }}</dd></div>
                    <div><dt>{{ __('Last checked') }}</dt><dd>{{ $account->checked_at ? $account->checked_at->format('d M Y H:i') : __('Never') }}</dd></div>
                    <div><dt>{{ __('Meta reports back') }}</dt><dd>{{ $account->last_webhook_at ? __('Yes, last :when', ['when' => $account->last_webhook_at->diffForHumans()]) : ($account->webhook_verified_at ? __('Address accepted, no news yet') : __('Not set up (step 7)')) }}</dd></div>
                </dl>
                <div class="eq-inline">
                    <form method="post" action="{{ route('admin.whatsapp-office.check') }}">@csrf<button class="eq-btn eq-btn-ghost">{{ __('Check the connection') }}</button></form>
                    <form method="post" action="{{ route('admin.whatsapp-office.texts') }}">@csrf<button class="eq-btn eq-btn-ghost">{{ __('Ask Meta to approve the messages') }}</button></form>
                </div>
                <form method="post" action="{{ route('admin.whatsapp-office.test') }}" class="eq-inline" style="margin-top:12px">
                    @csrf
                    <label for="wo-test" class="wo-small" style="margin:0">{{ __('Send an example to your own phone:') }}</label>
                    <input class="eq-input" id="wo-test" name="number" inputmode="tel" placeholder="677 00 00 00" required style="max-width:190px;flex:0 1 190px">
                    <button class="eq-btn eq-btn-ghost eq-btn-sm">{{ __('Send example') }}</button>
                </form>
                @else
                <p class="eq-sub" style="margin:0">{{ __('Not connected. Follow the steps, then fill in the four boxes.') }}</p>
                @endif

                <details class="wo-more" style="margin-top:14px" @if(!$connected) open @endif><summary>{{ __('How to connect the number, step by step') }}</summary>
                    <ol class="wo-steps">
                        <li><b>{{ __('Have these ready.') }}</b> {{ __('A SIM card that has never been on WhatsApp (or whose WhatsApp was deleted), a bank card, the school\'s registration papers, and a Facebook account for the person who will look after it.') }}</li>
                        <li><b>{{ __('Open a business account.') }}</b> {{ __('At business.facebook.com, create a business portfolio in the school\'s own name.') }}</li>
                        <li><b>{{ __('Create the app.') }}</b> {{ __('At developers.facebook.com, choose My Apps, Create App, and the use case "Connect with customers through WhatsApp". Link it to the school\'s business portfolio.') }}</li>
                        <li><b>{{ __('Add the SIM\'s number.') }}</b> {{ __('In WhatsApp Manager, choose Phone numbers, Add phone number. The name people see must be the school\'s real name. Meta sends a code to the SIM; type it in.') }}</li>
                        <li><b>{{ __('Make the access token.') }}</b> {{ __('In Business Settings, choose Users, System users, and add one as Admin. Assign it the app and the WhatsApp account with full control. Then press Generate token, choose the longest life offered, and tick business_management, whatsapp_business_management and whatsapp_business_messaging. It is shown only once: paste it below straight away.') }}</li>
                        <li><b>{{ __('Fill in the four boxes below and save.') }}</b> {{ __('The two IDs are on the app\'s page under WhatsApp, API Setup. The app secret is under App settings, Basic. Then press "Register the number".') }}</li>
                        <li><b>{{ __('Let Meta report back.') }}</b> {{ __('On the app\'s page, under WhatsApp, Configuration, paste this address and this word, then subscribe to "messages", "message_template_status_update" and "template_category_update". Switch the app to Live.') }}
                            <div class="wo-copy"><code id="wo-url">{{ $callback }}</code><button type="button" class="eq-btn eq-btn-ghost eq-btn-sm" data-copy="wo-url">{{ __('Copy the address') }}</button></div>
                            <div class="wo-copy"><code id="wo-word">{{ $account->verify_token }}</code><button type="button" class="eq-btn eq-btn-ghost eq-btn-sm" data-copy="wo-word">{{ __('Copy the word') }}</button></div>
                        </li>
                        <li><b>{{ __('Add the bank card.') }}</b> {{ __('In Business Settings, Billing, add a payment method to the WhatsApp account. Meta takes a small amount for each message the school starts, and sends nothing without a card. Choose the currency with care: it cannot be changed later.') }}</li>
                        <li><b>{{ __('Have the messages approved.') }}</b> {{ __('Press "Ask Meta to approve the messages" above. It usually takes less than a day.') }}</li>
                        <li><b>{{ __('Have the school verified.') }}</b> {{ __('In Business Settings, Security Centre, send the registration papers. Until then the school may write to 250 different people in 24 hours; afterwards to 2,000 and more.') }}</li>
                    </ol>
                </details>

                <h5 class="wo-h" style="margin-top:20px">{{ $connected ? __('Change the connection') : __('The four boxes') }}</h5>
                <form method="post" action="{{ route('admin.whatsapp-office.connect') }}" class="eq-form" autocomplete="off">
                    @csrf
                    <div class="eq-grid2">
                        <div><label class="t" for="phone_number_id">{{ __('Phone number ID') }}</label><input class="eq-input" id="phone_number_id" name="phone_number_id" inputmode="numeric" value="{{ old('phone_number_id', $account->phone_number_id) }}" required><span class="help">{{ __('A long number, not the phone number itself.') }}</span>@error('phone_number_id')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="waba_id">{{ __('WhatsApp Business Account ID') }}</label><input class="eq-input" id="waba_id" name="waba_id" inputmode="numeric" value="{{ old('waba_id', $account->waba_id) }}" required>@error('waba_id')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="access_token">{{ __('Access token') }}</label><input class="eq-input" type="password" id="access_token" name="access_token" autocomplete="new-password" @if($account->token()) placeholder="{{ __('Saved. Leave empty to keep it.') }}" @else required @endif><span class="help">{{ __('Kept locked away; nobody can read it here again.') }}</span>@error('access_token')<span class="err">{{ $message }}</span>@enderror</div>
                        <div><label class="t" for="app_secret">{{ __('App secret') }}</label><input class="eq-input" type="password" id="app_secret" name="app_secret" autocomplete="new-password" @if($account->appSecret()) placeholder="{{ __('Saved. Leave empty to keep it.') }}" @else required @endif>@error('app_secret')<span class="err">{{ $message }}</span>@enderror</div>
                    </div>
                    <div><button class="eq-btn eq-btn-primary">{{ __('Save and check') }}</button></div>
                </form>

                @if($connected)
                <h5 class="wo-h" style="margin-top:20px">{{ __('Register the number') }}</h5>
                <p class="eq-hint" style="margin:0 0 8px">{{ __('Once, before the first message. Choose six digits and write them down with the school\'s papers: Meta asks for them if the number is ever moved.') }}</p>
                <form method="post" action="{{ route('admin.whatsapp-office.register') }}" class="eq-inline" autocomplete="off">
                    @csrf
                    <input class="eq-input" name="pin" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required aria-label="{{ __('Six digits') }}" placeholder="{{ __('Six digits') }}" style="max-width:140px;flex:0 1 140px">
                    <button class="eq-btn eq-btn-ghost eq-btn-sm">{{ __('Register the number') }}</button>
                </form>
                @error('pin')<p class="eq-hint" style="color:var(--eq-bad)">{{ $message }}</p>@enderror

                <form method="post" action="{{ route('admin.whatsapp-office.disconnect') }}" style="margin-top:22px" onsubmit="return confirm({{ json_encode(__('Disconnect the school\'s number? No message goes any more, and the keys have to be pasted again to start.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }})">
                    @csrf
                    <button class="eq-btn eq-btn-bad eq-btn-sm">{{ __('Disconnect the number') }}</button>
                </form>
                @endif
            </section>
        </div>
    </div>
</div>
<script>
[].forEach.call(document.querySelectorAll('[data-copy]'), function (b) {
    b.addEventListener('click', function () {
        var box = document.getElementById(b.getAttribute('data-copy')), was = b.textContent;
        var said = function () { b.textContent = {!! json_encode(__('Copied'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}; setTimeout(function () { b.textContent = was; }, 1800); };
        var pick = function () { var r = document.createRange(); r.selectNodeContents(box); var s = getSelection(); s.removeAllRanges(); s.addRange(r); try { document.execCommand('copy') && said(); } catch (e) {} };
        if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(box.textContent).then(said, pick); } else { pick(); }
    });
});
</script>
@endsection
