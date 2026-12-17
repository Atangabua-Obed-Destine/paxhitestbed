{{-- The room's alerts. Sent again when one changes. --}}
@forelse($alerts as $alert)
<div class="alert-item {{ $alert->alert_type }}">
    <div class="alert-item-header">
        <div>
            <span class="alert-item-title">
                <i class="{{ $alert->type_info['icon'] }} mr-1"></i>
                {{ $alert->title }}
            </span>
            @if($alert->is_verified_by_lecturer)
            <span class="alert-verified"><i class="fas fa-check"></i> Verified</span>
            @endif
        </div>
        <button class="alert-upvote-btn {{ in_array($alert->id, $upvoted) ? 'upvoted' : '' }}" data-alert-id="{{ $alert->id }}">
            <i class="fas fa-thumbs-up"></i> {{ $alert->upvotes }}
        </button>
    </div>
    @if($alert->content)
    <p class="mb-1 small">{{ $alert->content }}</p>
    @endif
    <div class="alert-item-meta">
        @if($alert->due_date)
        <span class="text-danger"><i class="fas fa-calendar mr-1"></i>Due: {{ $alert->due_date->format('d/m/Y') }}</span>
        @endif
        <span class="ml-2">by {{ $alert->student->first_name ?? 'Unknown' }}</span>
    </div>
</div>
@empty
<p class="text-muted text-center small">No alerts yet. Add one if the lecturer mentions something important!</p>
@endforelse
