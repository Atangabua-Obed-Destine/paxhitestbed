@if(in_array((int) $row->status, [1, 2], true) && (float) $row->paid_amount > 0)
@can($access.'-action')
<button type="button" class="btn btn-icon btn-light btn-sm" title="{{ __('Reverse a payment') }}" aria-label="{{ __('Reverse a payment') }}" data-unpay="{{ route($route.'.unpay-form', $row->id) }}">
    <i class="fas fa-undo" aria-hidden="true"></i>
</button>
@endcan
@endif
