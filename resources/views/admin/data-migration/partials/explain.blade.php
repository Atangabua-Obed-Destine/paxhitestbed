{{-- Explain why a reconciliation line differs; an empty note withdraws the explanation. --}}
<details class="reconciliation-explain">
    <summary class="btn btn-sm btn-link p-0 text-nowrap">{{ $note ? __('Change') : __('Explain') }}</summary>
    <form method="post" action="{{ route('admin.data-migration.reconciliation.explain') }}" class="mt-1" style="min-width:16rem">
        @csrf
        <input type="hidden" name="kind" value="{{ $kind }}">
        <input type="hidden" name="key" value="{{ $key }}">
        <textarea name="note" rows="2" class="form-control form-control-sm mb-1" placeholder="{{ __('Why it differs, and who confirmed it') }}" aria-label="{{ __('Why it differs') }}" maxlength="2000">{{ $note }}</textarea>
        <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Save') }}</button>
        @if($note)<span class="small text-muted ms-1">{{ __('Empty the note to withdraw it.') }}</span>@endif
    </form>
</details>
