{{--
    "Send on WhatsApp": opens the window in partials/whatsapp-send with the
    message ready to read (App\Services\WhatsApp\MessageWriter).

    Expects: kind (receipt | reminder | answer-fee | answer-installment |
             answer-multi), id
    Takes:   waLabel, waClass, waIcon (true: the picture alone, for a table row),
             waAllowed (when the page already asked, as a long list should).
             Named so that a $label or $class of the page around it is not taken.
--}}
@if($waAllowed ?? \App\Services\WhatsApp\MessageWriter::allowed(auth('web')->user(), $kind))
@php $waText = $waLabel ?? __('Send on WhatsApp'); @endphp
<button type="button" class="{{ $waClass ?? 'btn btn-success btn-sm' }}" data-wa="{{ $kind }}" data-wa-id="{{ $id }}"
        @if(!empty($waIcon)) title="{{ $waText }}" aria-label="{{ $waText }}" @endif>@include('partials.whatsapp-icon')@if(empty($waIcon)) {{ $waText }}@endif</button>
@endif
