{{-- The room's questions and their answers. Sent again when one changes. --}}
@forelse($questions as $q)
<div class="alert-item">
    <div class="alert-item-header">
        <span class="alert-item-title">{{ $q->question }}</span>
        <span class="badge {{ $q->is_answered ? 'badge-success' : 'badge-secondary' }}">{{ ucfirst($q->status) }}</span>
    </div>
    <div class="alert-item-meta">Asked by {{ $q->display_name }} • {{ $q->created_at->format('H:i') }}</div>
    @if($q->answer)
    <div class="mt-2 p-2 bg-light rounded"><strong>Answer:</strong> {{ $q->answer }}</div>
    @endif
</div>
@empty
<p class="text-muted text-center">No questions yet. Be the first to ask!</p>
@endforelse
