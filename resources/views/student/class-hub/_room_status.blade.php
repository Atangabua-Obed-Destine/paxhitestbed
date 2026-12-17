{{-- Has the student been scanned in? Sent again by the room when it changes. --}}
@if($attendance && $attendance->clock_in_time)
    <h5 class="mb-1"><i class="fas fa-check-circle text-success mr-2"></i>You're Clocked In!</h5>
    <p class="mb-0">Clocked in at {{ $attendance->clock_in_time->format('H:i') }}
        @if($attendance->is_late) <span class="badge badge-warning">Late</span> @endif
    </p>
@else
    <h5 class="mb-1"><i class="fas fa-exclamation-triangle text-warning mr-2"></i>Not Clocked In</h5>
    <p class="mb-0">Please scan your QR code at the kiosk to register your attendance!</p>
@endif
