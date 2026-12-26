{{-- How the marks are spread: $spread, $heading --}}
@php $most = max(1, $spread->max('total')); @endphp
<section class="eq-card st-card" aria-label="{{ $heading }}">
    <h6>{{ $heading }}</h6>
    <div class="pf-spread">
        @foreach($spread as $g)
        <div title="{{ __('gender_male') }} {{ $g['m'] }}, {{ __('gender_female') }} {{ $g['f'] }}">
            <span>{{ $g['label'] }}@if($g['said']) <small style="color:var(--eq-muted)">{{ $g['said'] }}</small>@endif</span>
            <span class="st-bar" style="width:{{ $g['total'] ? max(1, round($g['total'] / $most * 100)) : 0 }}%">@foreach(['m', 'f', 'u'] as $s)@if($g[$s])<i class="{{ $s }}" style="flex:{{ $g[$s] }} 1 0"></i>@endif @endforeach</span>
            <span class="c">{{ $g['total'] }}</span>
        </div>
        @endforeach
    </div>
    <ul class="st-key" style="padding:0 16px 14px;margin:0">
        <li><i class="m" aria-hidden="true"></i>{{ __('gender_male') }} <b>{{ $spread->sum('m') }}</b></li>
        <li><i class="f" aria-hidden="true"></i>{{ __('gender_female') }} <b>{{ $spread->sum('f') }}</b></li>
    </ul>
</section>
