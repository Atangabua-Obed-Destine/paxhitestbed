{{-- One class on the kiosk's list, however many programmes sit in it.
     $room: the session of each programme. $extra: an extra class. --}}
@php
    $room = collect($room);
    $class = $room->first();
    $isJoint = $room->count() > 1;
    // A joint class can be half started, when one programme failed to start.
    $status = collect(['in_progress', 'pending', 'completed', 'cancelled'])
        ->first(fn ($s) => $room->contains('status', $s));
    $waiting = $room->where('status', 'pending');
    $registered = $room->sum('registered');
    $isOpen = $active_session && $room->contains('id', $active_session->id);
    $needsTopic = $status === 'completed' && ($settings['require_logbook_completion'] ?? true)
        && !optional($class->logbook)->is_completed;
@endphp
<div class="session-card {{ $status }} {{ $isJoint ? 'joint-class' : '' }}" data-session-id="{{ $class->id }}">
    @if($isJoint || $extra)
    <div class="joint-class-badge mb-2">
        @if($isJoint)
        <span class="badge badge-info"><i class="fas fa-users mr-1"></i> Joint Class</span>
        <small class="text-muted ml-2">{{ $room->count() }} programs</small>
        @endif
        @if($extra)
        <span class="badge badge-primary">Extra Class</span>
        @endif
    </div>
    @endif
    <div class="session-main">
        <div class="session-info">
            <h6 class="mb-1">{{ $class->subject->code ?? 'N/A' }} - {{ $class->subject->title ?? 'Unknown' }}</h6>
            @if($isJoint)
            <div class="program-chips">
                @foreach($room->pluck('program')->filter()->unique('id') as $prog)
                <span class="program-chip" title="{{ $prog->title }}">{{ $prog->shortcode ?? $prog->title }}</span>
                @endforeach
            </div>
            @else
            <small class="text-muted">
                {{ $class->program->shortcode ?? $class->program->title ?? 'N/A' }} |
                {{ $class->semester->title ?? 'N/A' }}
                @if($class->section)
                | {{ $class->section->title }}
                @endif
            </small>
            @endif
            <div class="session-meta">
                <span class="badge badge-info">{{ $class->scheduled_start_time->format('H:i') }} - {{ $class->scheduled_end_time->format('H:i') }}</span>
                @if($status == 'pending')
                <span class="badge badge-warning">Pending</span>
                @elseif($status == 'in_progress')
                <span class="badge badge-success">In Progress</span>
                @elseif($status == 'completed')
                <span class="badge badge-secondary">Completed</span>
                @else
                <span class="badge badge-danger">Not held</span>
                @endif
                @if($needsTopic)
                <span class="badge badge-danger">Logbook has no topic</span>
                @endif
            </div>
            <small class="session-registered {{ $registered ? 'text-muted' : 'text-danger' }}">
                {{ $registered ? trans_choice('{1} :count student registered|[2,*] :count students registered', $registered, ['count' => $registered]) : 'No student is registered for this course' }}
            </small>
        </div>
        <div class="session-action">
            @if($status == 'in_progress')
                @if($isOpen)
                <button type="button" class="btn btn-primary btn-sm" data-go-scanner>
                    <i class="fas fa-qrcode mr-1"></i> Scan
                </button>
                @else
                <a class="btn btn-primary btn-sm" href="{{ route('admin.class-session.kiosk', ['class' => $class->id]) }}">
                    <i class="fas fa-qrcode mr-1"></i> Scan
                </a>
                @endif
                @if($waiting->isNotEmpty())
                <button type="button" class="btn btn-success btn-sm mt-2" data-start="{{ $waiting->pluck('id')->implode(',') }}">
                    Start the other {{ $waiting->count() }}
                </button>
                @endif
            @elseif($status == 'pending')
                <button type="button" class="btn btn-success btn-sm" data-start="{{ $waiting->pluck('id')->implode(',') }}">
                    <i class="fas fa-play mr-1"></i> {{ $isJoint ? 'Start All' : 'Start' }}
                </button>
                <button type="button" class="btn btn-link btn-sm session-aside" data-not-held="{{ $class->id }}">Not held</button>
            @elseif($status == 'completed')
                <button type="button" class="btn btn-secondary btn-sm manage-completed-btn" data-id="{{ $class->id }}">
                    <i class="fas fa-edit mr-1"></i> Manage
                </button>
            @else
                <button type="button" class="btn btn-outline-secondary btn-sm" data-reopen="{{ $class->id }}">Reopen</button>
            @endif
        </div>
    </div>
</div>
