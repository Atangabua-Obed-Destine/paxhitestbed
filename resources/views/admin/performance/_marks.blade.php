{{-- The CA, final, result (and what is still needed) cells of one row: $of, $r, $blank --}}
@php
    $n = fn ($v) => $v === null ? '–' : rtrim(rtrim(number_format($v, 2), '0'), '.');
    $x = $of->cells($r);
@endphp
<td class="r" data-v="{{ $x->ca_v }}">{{ $x->ca }}</td>
<td class="r" data-v="{{ $x->final_v }}">{{ $x->final }}</td>
<td class="r" data-v="{{ $x->total ?? -1 }}">@if($x->total === null)–@else<span class="{{ $x->failed ? 'pf-down' : '' }}">{{ $x->said }}</span><small>{{ implode(', ', array_filter([$x->grade, !$r->old && $r->for_classes > 0 ? __('with :n for attendance', ['n' => $n($r->for_classes)]) : null, !$r->old && $r->for_other > 0 ? __('with :n for other work', ['n' => $n($r->for_other)]) : null])) }}</small>@endif</td>
@if($blank)
<td class="r" data-v="{{ $x->need ?? -1 }}">@if($x->need === null)–@elseif($x->need > 100)<span class="pf-down">{{ __('Cannot pass') }}</span>@else{{ $x->need }}%@endif</td>
@endif
