{{-- A string of lights along the top or the foot of whatever holds it (that must be positioned).
     $at: 'top' or 'foot'. Nothing at all outside the season. --}}
@if (\App\Support\Festive::on())
@once('festive-css')<link rel="stylesheet" href="{{ \App\Support\Festive::asset('festive.css') }}">@endonce
<div class="fx-lights fx-lights--{{ $at ?? 'foot' }}" aria-hidden="true"></div>
@endif
