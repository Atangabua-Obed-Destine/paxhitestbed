{{-- A small line icon: $name. --}}
@php
    $shapes = [
        'go' => 'M4 12h15M13 6l6 6-6 6', 'down' => 'M5 9l7 7 7-7', 'find' => 'M20 20l-4.2-4.2M18 11a7 7 0 1 1-14 0 7 7 0 0 1 14 0z', 'menu' => 'M4 7h16M4 12h16M4 17h16',
        'shut' => 'M6 6l12 12M18 6L6 18', 'up' => 'M12 19V5M6 11l6-6 6 6', 'load' => 'M12 4v11M7 11l5 5 5-5M5 20h14',
    ];
@endphp
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="{{ $weight ?? 2 }}" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $shapes[$name] }}"/></svg>
