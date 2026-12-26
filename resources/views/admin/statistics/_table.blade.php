{{-- One table of figures: $table, $total, $of, $by, $to; $note to say more. --}}
@php
    $others = $total['u'] > 0;
    $largest = max(1, $table['rows']->max('total'));
    $cell = fn ($n, $is, $sex) => $n
        ? '<a href="' . e($to(['of' => $of, 'by' => $by, 'is' => $is, 'sex' => $sex])) . '">' . number_format($n) . '</a>'
        : '<span class="z">0</span>';
@endphp
<section class="eq-card st-card" aria-label="{{ $table['title'] }}">
    <h6>{{ $table['title'] }}</h6>
    @if($note)<p>{{ $note }}</p>@endif
    <table class="st-table">
        <thead>
            <tr>
                <th scope="col"><span class="sr-only">{{ $table['title'] }}</span></th>
                <th scope="col">{{ __('gender_male') }}</th>
                <th scope="col">{{ __('gender_female') }}</th>
                @if($others)<th scope="col">{{ __('Not filled in') }}</th>@endif
                <th scope="col">{{ __('Total') }}</th>
                <th scope="col">%</th>
            </tr>
        </thead>
        <tbody>
        @foreach($table['rows'] as $r)
            <tr>
                <th scope="row">{{ $r['label'] }}
                    <span class="st-bar" aria-hidden="true" style="width:{{ max(2, round($r['total'] / $largest * 100)) }}%">
                        @foreach(['m', 'f', 'u'] as $s)@if($r[$s])<i class="{{ $s }}" style="flex:{{ $r[$s] }} 1 0"></i>@endif @endforeach
                    </span>
                </th>
                <td>{!! $cell($r['m'], $r['key'], 1) !!}</td>
                <td>{!! $cell($r['f'], $r['key'], 2) !!}</td>
                @if($others)<td>{!! $cell($r['u'], $r['key'], 0) !!}</td>@endif
                <td>{!! $cell($r['total'], $r['key'], null) !!}</td>
                <td>{{ round($r['total'] / max(1, $total['total']) * 100) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th scope="row">{{ __('Total') }}</th>
                <td>{{ number_format($total['m']) }}</td>
                <td>{{ number_format($total['f']) }}</td>
                @if($others)<td>{{ number_format($total['u']) }}</td>@endif
                <td>{{ number_format($total['total']) }}</td>
                <td>100</td>
            </tr>
        </tfoot>
    </table>
</section>
