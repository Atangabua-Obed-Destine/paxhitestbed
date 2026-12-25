{{--
    "May the school write to you on WhatsApp?", on the person's own page.

    $person   the student, applicant (an Application) or member of staff
    $action   where the answer goes
    $always   true on the profile page: stays after the answer, to change it
--}}
@php
    $waAsks = \App\Models\WhatsAppAccount::asks();
    $waAnswer = $waAsks || ($always ?? false) ? rescue(fn () => \App\Models\WhatsAppConsent::of($person), null, false) : null;
    $waShow = ($always ?? false) ? ($waAsks || $waAnswer) : ($waAsks && !$waAnswer);
@endphp
@if($waShow)
@php
    $waStaff = $person instanceof \App\User;
    $waNumber = \App\Support\WhatsAppNumber::all($person->phone)[0] ?? null;
    $waParents = $person instanceof \App\Models\Student && \App\Models\WhatsAppAccount::current()->setting('parents');
    $waSchool = trim((string) optional(\App\Models\Setting::first())->title) ?: config('app.name');
    $waYes = optional($waAnswer)->agreed;
@endphp
@once
<style>
.wa-ask{display:flex;gap:12px 16px;align-items:flex-start;margin:0 0 16px;padding:14px 16px;border:1px solid #a9dcbf;border-radius:12px;background:#f1faf4;color:#1f2a44;font-size:14.5px;line-height:1.5}
.wa-ask>.wa-ico{flex:none;color:#0f7a41;font-size:26px;margin-top:2px}
.wa-ask>div{flex:1 1 200px;min-width:0}
.wa-ask h3{margin:0 0 3px;font-size:16px;font-weight:600;color:#12331f}
.wa-ask p{margin:0 0 4px}
.wa-ask small{color:#4d5b72;font-size:13px}
.wa-ask form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}
.wa-ask label{flex:1 1 100%;display:flex;gap:9px;align-items:flex-start;margin:0;font-size:14px;color:#1f2a44;cursor:pointer}
.wa-ask input[type=checkbox]{width:19px;height:19px;flex:none;margin:1px 0 0}
.wa-ask button{min-height:44px;padding:8px 18px;border-radius:9px;border:1px solid #c5cedb;background:#fff;color:#1f2a44;font-size:15px;font-weight:600;cursor:pointer}
.wa-ask button.yes{background:#0f7a41;border-color:#0f7a41;color:#fff}
.wa-ask :focus-visible{outline:3px solid #7db7ff;outline-offset:1px}
@media print{.wa-ask{display:none}}
</style>
@endonce
@include('partials.whatsapp-symbol')
<section class="wa-ask" id="whatsapp" aria-labelledby="waAskTitle">
    @include('partials.whatsapp-icon')
    <div>
        <h3 id="waAskTitle">
            @if($waAnswer)
                {{ $waYes ? __('We may write to you on WhatsApp') : __('We do not write to you on WhatsApp') }}
            @else
                {{ __('May :school write to you on WhatsApp?', ['school' => $waSchool]) }}
            @endif
        </h3>
        <p>
            @if($waStaff)
                {{ __('Only short reminders when a marks deadline is near.') }}
            @elseif($person instanceof \App\Models\Application)
                {{ __('Short messages about your application and, once you are admitted, your fees, payments and results. Never your marks or your password.') }}
            @else
                {{ __('Short messages about your fees, your payments and when your results are out. Never your marks or your password.') }}
            @endif
        </p>
        @if($waNumber)
            <small>{{ __('To :number. If that is not your WhatsApp number, tell the office first.', ['number' => \App\Support\WhatsAppNumber::show($waNumber)]) }}
            {{ __('You can change your answer at any time, or reply STOP.') }}</small>
        @else
            <small>{{ __('We have no mobile number for you that works with WhatsApp. Give your number to the office, then answer here.') }}</small>
        @endif

        @if($waNumber || $waYes)
        <form method="post" action="{{ $action }}">
            @csrf
            @if($waParents && $waNumber)
            <label><input type="checkbox" name="parent" value="1" @checked(optional($waAnswer)->parent_agreed)> <span>{{ __('You may also write to my parent or guardian, about my fees only.') }}</span></label>
            @endif
            @if($waNumber && (!$waYes || $waParents))
            <button class="yes" name="answer" value="yes">{{ $waYes ? __('Save') : __('Yes, you may') }}</button>
            @endif
            @if(!$waAnswer || $waYes)
            <button name="answer" value="no">{{ $waYes ? __('Stop the messages') : __('No, thank you') }}</button>
            @endif
        </form>
        @endif
    </div>
</section>
@endif
