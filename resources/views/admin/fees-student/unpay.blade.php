{{-- Reversing a payment on one fee (loaded into #unpayModal from the fees list).
     The review dialog then shows what it would do before anything is saved. --}}
@php
    $setting = $setting ?? \App\Models\Setting::where('status', '1')->first();
    $money = fn ($v) => number_format((float) $v, $setting->decimal_place ?? 0) . ' ' . ($setting->currency_symbol ?? '');
    $student = optional($fee->studentEnroll)->student;
    $one = $payments->count() === 1;
@endphp
<form action="{{ route($route.'.unpay', $fee->id) }}" method="post"
      data-review="{{ __('I have checked the payment and the amount, and confirm taking it back.') }}"
      data-review-label="{{ __('Reverse the payment') }}" data-review-class="btn-danger">
    @csrf
    <div class="modal-header">
        <h5 class="modal-title" id="unpayTitle">{{ __('Reverse a payment') }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
    </div>
    <div class="modal-body">
        <p class="mb-2">
            <strong>{{ trim(($student->first_name ?? '') . ' ' . ($student->last_name ?? '')) }}</strong>
            &middot; {{ $fee->category->title ?? __('Fee') }}
            &middot; {{ __(':paid paid of :due', ['paid' => $money($fee->paid_amount), 'due' => $money($fee->total_amount)]) }}
        </p>

        @if($refusal)
        <div class="alert alert-warning mb-0" role="alert">{{ $refusal }}</div>
        @else
        <p class="text-muted">{{ __('For a payment recorded by mistake. It comes off the fee, the cash box and the accounts, and the receipt is kept, marked reversed. To give money back to a student, use a refund instead.') }}</p>

        <fieldset>
            <legend class="form-label" style="font-size:1rem">{{ $one ? __('The payment') : __('Which payment was wrong?') }} <span>*</span></legend>
            @foreach($payments as $p)
            <label class="d-flex align-items-start mb-2" style="gap:.6rem">
                <input type="checkbox" name="payments[]" value="{{ $p['key'] }}" class="mt-1" @checked($one)>
                <span>
                    <strong>{{ $money($p['amount']) }}</strong>
                    &middot; {{ $p['date'] ? $p['date']->format($setting->date_format ?? 'd/m/Y') : __('no date') }}
                    @if($p['method']) &middot; {{ $p['method'] }} @endif
                    <br><small class="text-muted">{{ $p['number'] ?? __('Recorded without a receipt') }}@if($p['others']) &middot; {{ trans_choice('{1} part of one payment that also covered 1 other fee; that part stays|[2,*] part of one payment that also covered :count other fees; those parts stay', $p['others'], ['count' => $p['others']]) }}@endif</small>
                </span>
            </label>
            @endforeach
        </fieldset>

        <label for="unpayReason" class="form-label mt-2">{{ __('Why is it taken back?') }} <span>*</span></label>
        <textarea class="form-control" name="reason" id="unpayReason" rows="2" minlength="5" maxlength="500" required
                  placeholder="{{ __('For example: recorded on the wrong student') }}"></textarea>
        @endif
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
        @unless($refusal)
        <button type="submit" class="btn btn-danger">{{ __('Review') }}</button>
        @endunless
    </div>
</form>
