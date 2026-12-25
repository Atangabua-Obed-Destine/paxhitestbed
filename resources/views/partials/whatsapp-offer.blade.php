{{--
    After money was taken or a receipt decided, on the page that follows: "tell
    the student on WhatsApp?" One press opens the window; leaving it alone
    sends nothing. Set with ->with('wa_offer', ['kind' =>, 'id' =>]).
--}}
@php
    $waOffer = session('wa_offer');
    $waAsk = null;
    if (is_array($waOffer) && \App\Services\WhatsApp\MessageWriter::allowed(auth('web')->user(), $waOffer['kind'])) {
        $waAsk = app(\App\Services\WhatsApp\MessageWriter::class)->offer($waOffer['kind'], (int) $waOffer['id']);
    }
@endphp
@if($waAsk)
<div class="wa-offer" role="status">
    <span>{{ $waAsk }}</span>
    @include('partials.whatsapp-button', ['kind' => $waOffer['kind'], 'id' => $waOffer['id'], 'waAllowed' => true, 'waClass' => 'wa-b go'])
    <button type="button" class="wa-x" data-wa-dismiss aria-label="{{ __('Close') }}">&times;</button>
</div>
@endif
