<div class="eq-line">
    <span><select class="eq-select" name="rows[{{ $i }}][item]" data-item aria-label="{{ __('Supply') }}"><option value="">{{ __('Choose') }}</option>@foreach($supplies as $s)<option value="{{ $s->id }}" @selected((int) ($r['item'] ?? 0) === $s->id)>{{ $s->name }}</option>@endforeach</select><small class="eq-line-note" data-note></small></span>
    <span><input class="eq-input" name="rows[{{ $i }}][quantity]" data-qty inputmode="decimal" autocomplete="off" value="{{ $r['quantity'] ?? '' }}" placeholder="{{ __('How many') }}" aria-label="{{ __('How many') }}"></span>
    @if($dated)<span><input class="eq-input" type="date" name="rows[{{ $i }}][expiry]" data-expiry value="{{ $r['expiry'] ?? '' }}" aria-label="{{ __('Expiry date') }}" title="{{ __('Expiry date, if it has one') }}"></span>@endif
    @if($receive)<span><input class="eq-input" name="rows[{{ $i }}][cost]" data-cost inputmode="decimal" autocomplete="off" value="{{ $r['cost'] ?? '' }}" placeholder="{{ __('Price of one') }}" aria-label="{{ __('Price of one') }}"></span>@endif
    <span><button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" data-drop aria-label="{{ __('Remove this line') }}"><i class="fas fa-times"></i></button></span>
</div>
