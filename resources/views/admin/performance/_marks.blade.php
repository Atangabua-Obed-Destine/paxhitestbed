{{-- The CA, final, result (and what is still needed) cells of one row: $of, $r, $blank --}}
@php
    use App\Services\Academic\Performance;
    $n = fn ($v) => $v === null ? '–' : rtrim(rtrim(number_format($v, 2), '0'), '.');
    // a part that is not published is shown only to whoever checks the results
    $ca = $of->early || $r->ca_step === 4;
    $final = $of->early || $r->final_step === 4;
    $total = ($of->early || $r->result_step === 4) && ($r->old || $r->final_mark !== null || $r->final->absent || $r->result_step === 4) ? $r->total : null;
    $grade = Performance::grade($total);
@endphp
<td class="r" data-v="{{ $ca ? $r->ca->percent ?? -1 : -1 }}">{{ $ca && $r->ca_mark !== null ? $n($r->ca_mark) . '/' . $n($r->ca_out_of) : '–' }}</td>
<td class="r" data-v="{{ $final ? $r->final->percent ?? -1 : -1 }}">{{ !$final ? '–' : ($r->final->absent ? __('Absent') : ($r->final_mark !== null ? $n($r->final_mark) . '/' . $n($r->final_out_of) : '–')) }}</td>
<td class="r" data-v="{{ $total ?? -1 }}">@if($total === null)–@else<span class="{{ round($total) < $r->pass_at ? 'pf-down' : '' }}">{{ $n($total) }}%</span><small>{{ implode(', ', array_filter([$grade?->title, !$r->old && $r->for_classes > 0 ? __('with :n for attendance', ['n' => $n($r->for_classes)]) : null, !$r->old && $r->for_other > 0 ? __('with :n for other work', ['n' => $n($r->for_other)]) : null])) }}</small>@endif</td>
@if($blank)
<td class="r" data-v="{{ $ca && $r->need !== null ? $r->need : -1 }}">@if(!$ca || $r->need === null)–@elseif($r->need > 100)<span class="pf-down">{{ __('Cannot pass') }}</span>@else{{ $r->need }}%@endif</td>
@endif
