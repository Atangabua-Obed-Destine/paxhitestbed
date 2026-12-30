{{-- Male and female side by side: $heading, $first, $groups, $note --}}
@php $p = fn ($v) => $v === null ? '–' : $v . '%'; @endphp
<section class="eq-card st-card" aria-label="{{ $heading }}">
    <h6>{{ $heading }}</h6>
    @isset($note)<p>{{ $note }}</p>@endisset
    <div class="pf-wrap">
    <table class="st-table">
        <thead>
            <tr><th scope="col" rowspan="2">{{ $first }}</th><th scope="colgroup" colspan="2">{{ __('gender_male') }}</th><th scope="colgroup" colspan="2">{{ __('gender_female') }}</th><th scope="colgroup" colspan="2">{{ __('All') }}</th></tr>
            <tr>@for($i = 0; $i < 3; $i++)<th scope="col">{{ __('Average') }}</th><th scope="col">{{ __('Passed') }}</th>@endfor</tr>
        </thead>
        <tbody>
        @foreach($groups as $g)
        <tr>
            <th scope="row">@if(isset($g['link']))<a href="{{ route('admin.performance.index', $g['link'] + ['tab' => 'sex']) }}">{{ $g['label'] }}</a>@else{{ $g['label'] }}@endif</th>
            @foreach([$g['m'], $g['f'], $g] as $side)<td>{{ $p($side['avg']) }}</td><td>{{ $p($side['rate']) }}</td>@endforeach
        </tr>
        @endforeach
        </tbody>
    </table>
    </div>
</section>
