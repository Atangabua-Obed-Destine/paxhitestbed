@php $kept = !empty($r['id']); $n = "rows[$i]"; @endphp
<div class="sh-row">
    <span><input type="hidden" name="{{ $n }}[id]" value="{{ $r['id'] ?? '' }}" data-id><input class="eq-input" name="{{ $n }}[size]" value="{{ $r['size'] ?? '' }}" maxlength="30" data-size aria-label="{{ __('Size') }}"></span>
    <span><input class="eq-input" name="{{ $n }}[price]" value="{{ $r['price'] ?? '' }}" inputmode="numeric" maxlength="12" data-price aria-label="{{ __('Price, in FCFA') }}"></span>
    <span class="last">@if($kept)<span>{{ __(':n in the store', ['n' => $r['left'] ?? '']) }}</span><label class="eq-check" style="margin:0"><input type="checkbox" name="{{ $n }}[sell]" value="1" @checked(!empty($r['sell']))> {{ __('sold') }}</label>@else<input class="eq-input" name="{{ $n }}[quantity]" value="{{ $r['quantity'] ?? '' }}" inputmode="numeric" maxlength="7" placeholder="{{ __('How many') }}" aria-label="{{ __('How many are there today') }}"><button class="eq-btn eq-btn-ghost eq-btn-sm" type="button" data-drop>{{ __('Remove') }}</button>@endif</span>
</div>
