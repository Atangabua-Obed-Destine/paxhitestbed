{{-- Lines of the store's book. $moves; $one when it is about a single supply. --}}
<div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
    <thead><tr><th>{{ __('When') }}</th>@unless($one ?? false)<th>{{ __('Supply') }}</th>@endunless<th>{{ __('What happened') }}</th><th class="eq-num">{{ __('Quantity') }}</th><th class="eq-num">{{ __('Left in the room') }}</th><th>{{ __('Who and why') }}</th></tr></thead>
    <tbody>
    @forelse($moves as $m)
        <tr>
            <td class="nw">{{ $m->created_at->format('d/m/Y') }}<small>{{ $m->created_at->format('H:i') }}</small></td>
            @unless($one ?? false)<td><a href="{{ route('admin.equipment.supplies.show', $m->supply_item_id) }}"><b>{{ $m->supply?->name }}</b></a></td>@endunless
            <td>{{ $m->kindLabel() }}<small>{{ $m->place?->name }}{{ $m->lot !== 'none' ? ' · ' . __('expires :date', ['date' => \App\Models\Supply\Stock::lotDate($m->lot)]) : '' }}</small></td>
            <td class="eq-num" style="color:var({{ $m->change < 0 ? '--eq-bad' : '--eq-good' }})"><b>{{ $m->change > 0 ? '+' : '' }}{{ \App\Models\Supply\Supply::number($m->change) }}</b></td>
            <td class="eq-num">{{ \App\Models\Supply\Supply::number($m->remaining) }}</td>
            <td class="wide">@if($m->toName())<b>{{ $m->toName() }}</b>@endif {{ $m->reason }}<small>{{ collect([$m->collected_by ? __('collected by :name', ['name' => $m->collected_by]) : null, $m->doer ? __('by :name', ['name' => $m->doer->name]) : null])->filter()->implode(' · ') }}</small>
                @if($m->kind === 'issue')
                <span class="eq-inline"><a href="{{ route('admin.equipment.supplies.slip', $m->slip) }}" style="font-size:13px">{{ __('Paper') }}</a>
                @can('supply-store')@if(($back = $m->stillOut()) > 0)<details class="eq-act"><summary>{{ __('Brought back') }}</summary>
                    <form method="post" action="{{ route('admin.equipment.supplies.bring-back', $m->id) }}" class="eq-inline">@csrf <input type="hidden" name="once" value="{{ Str::uuid() }}"><input class="eq-input" style="flex:0 1 90px" name="quantity" value="{{ $back }}" inputmode="decimal" required aria-label="{{ __('How many') }}"><button class="eq-btn eq-btn-good eq-btn-sm" type="submit">{{ __('Put back in stock') }}</button></form></details>@endif @endcan</span>
                @endif</td>
        </tr>
    @empty
        <tr><td colspan="6"><div class="eq-empty">{{ __('Nothing has happened yet.') }}</div></td></tr>
    @endforelse
    </tbody>
</table></div></div>
{{ $moves->links() }}
