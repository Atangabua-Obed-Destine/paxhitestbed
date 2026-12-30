@extends('admin.layouts.master')
@section('title', $title)
@section('content')
<div class="main-body">
    <div class="page-wrapper" style="max-width:760px">
        @include('partials.whatsapp-consent', ['person' => auth('web')->user(), 'action' => route('admin.profile.whatsapp'), 'always' => true])
        @if(!\App\Models\WhatsAppAccount::asks() && !\App\Models\WhatsAppConsent::of(auth('web')->user()))
        <div class="card"><div class="card-body">{{ __('The school does not send WhatsApp messages to staff at the moment.') }}</div></div>
        @endif
    </div>
</div>
@endsection
