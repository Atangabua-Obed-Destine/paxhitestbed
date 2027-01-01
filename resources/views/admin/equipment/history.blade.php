@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">@if($subject['kind'] === 'item'){{ __('Everything known about this item.') }}@else{{ trans_choice(':count loan, newest first.|:count loans, newest first.', count($rows), ['count' => count($rows)]) }}@endif</p>
            </div>
            <div class="eq-head-side">
                @if($subject['kind'] === 'item')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.index') }}">{{ __('Property list') }}</a>@endif
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.board') }}">{{ __('Out right now') }}</a>
            </div>
        </div>

        <div class="eq-card" style="margin-bottom:16px">
            @if($subject['kind'] === 'item')
                @php $c = $subject['card']; @endphp
                <div class="eq-ent" style="border:0;padding:0">
                    <span class="eq-av it">{{ \Illuminate\Support\Str::limit($c['code'], 3, '') }}</span>
                    <div>
                        <span class="eq-name">{{ $c['code'] }}, {{ $c['name'] }}</span>
                        <span class="eq-meta">{{ $c['accessories'] ? __('Comes with :list', ['list' => implode(', ', $c['accessories'])]) : __('Nothing else goes with it') }}{{ $c['desk'] ? ' · ' . $c['desk'] : '' }}</span>
                        <div class="eq-pills">
                            <span class="eq-pill">{{ !$c['for_loan'] ? __('Not lent') : ($c['students'] ? __('Students may borrow') : __('Staff may borrow')) }}</span>
                            @if($c['state'] !== 'active')<span class="eq-pill warn">{{ $c['state_label'] }}</span>@endif
                            @if($c['loan'])<span class="eq-pill {{ $c['loan']['status']['tone'] }}">{{ __('Out with :name', ['name' => $c['loan']['borrower']['name']]) }}</span>@elseif($c['state'] === 'active')<span class="eq-pill good">{{ __('In its place') }}</span>@endif
                        </div>
                    </div>
                </div>
                @php $i = $property; $manage = auth('web')->user()->can('equipment-manage'); $keeper = $i->answersFor(); @endphp
                <dl class="eq-facts">
                    <div><dt>{{ __('Room or lab') }}</dt><dd>@if($i->place)<a href="{{ route('admin.equipment.places.show', $i->place_id) }}">{{ $i->place->name }}</a>@else{{ __('No room yet') }}@endif</dd></div>
                    <div><dt>{{ __('Answers for it') }}</dt><dd>{{ $keeper ? $keeper->name : __('Nobody yet') }}@if($keeper && !$i->keeper_id) {{ __('(looks after the room)') }}@endif</dd></div>
                    @foreach(array_filter([
                        __('Kind') => $i->category, __('Brand and model') => $i->brand, __('Serial number') => $i->serial_number,
                        __('Condition') => \App\Models\Equipment\Item::conditionLabels()[$i->condition] ?? null,
                        __('Date bought') => optional($i->bought_on)->format('d/m/Y'), __('Bought from') => $i->supplier,
                        __('Cost') => $manage && $i->cost !== null ? number_format($i->cost) . ' FCFA' : null,
                        __('Warranty until') => $i->warranty_until ? $i->warranty_until->format('d/m/Y') . ($i->warranty_until->isPast() ? ' (' . __('over') . ')' : '') : null,
                        __('Last seen in a room check') => $seen ? $seen->seen_at->format('d/m/Y') . ', ' . $seen->check?->place?->name : null,
                        __('Asset register') => optional($i->fixedAsset)->asset_code, __('Notes') => $i->notes,
                    ]) as $k => $v)<div><dt>{{ $k }}</dt><dd>{{ $v }}</dd></div>@endforeach
                </dl>
                @if($manage)
                <div class="eq-acts">
                    <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.edit', $i->id) }}"><i class="fas fa-pen"></i> {{ __('Edit') }}</a>
                    @if(in_array($i->state, ['active', 'maintenance']))
                    <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.move', ['ids' => $i->id]) }}"><i class="fas fa-exchange-alt"></i> {{ __('Move') }}</a>
                    @if($i->openRepair)<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.repairs.index') }}"><i class="fas fa-tools"></i> {{ __('It is back from repair') }}</a>
                    @elseif(!$i->openLoan)<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.repairs.create', ['item' => $i->id]) }}"><i class="fas fa-tools"></i> {{ __('Send for repair') }}</a>@endif
                    <a class="eq-btn eq-btn-ghost eq-btn-sm" target="_blank" href="{{ route('admin.equipment.items.stickers', ['ids' => $i->id]) }}"><i class="fas fa-print"></i> {{ __('Print sticker') }}</a>
                    @endif
                    @if(!$i->fixed_asset_id)@can('fixed-asset-create')<a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.fixed-assets.create', ['property' => $i->id]) }}"><i class="fas fa-calculator"></i> {{ __('Asset register') }}</a>@endcan @endif
                </div>
                @endif
            @else
                @php $p = $subject['person']; @endphp
                <div class="eq-ent" style="border:0;padding:0">
                    <span class="eq-av">@if($p['photo'])<img src="{{ $p['photo'] }}" alt="">@else{{ $p['initials'] }}@endif</span>
                    <div>
                        <span class="eq-name">{{ $p['name'] }}</span>
                        <span class="eq-meta">{{ $p['role'] }}{{ $p['code'] ? ', ' . $p['code'] : '' }}</span>
                        @unless($p['active'])<div class="eq-pills"><span class="eq-pill bad">{{ __('No longer active') }}</span></div>@endunless
                    </div>
                </div>
            @endif
        </div>

        @if($subject['kind'] === 'item' && $repairs->isNotEmpty())
        <div class="eq-section" style="margin-bottom:22px"><h5>{{ __('Repairs') }}</h5>
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('Problem') }}</th><th>{{ __('With') }}</th><th>{{ __('Went') }}</th><th>{{ __('Came back') }}</th><th>{{ __('Result') }}</th>@if($manage)<th>{{ __('Cost') }}</th>@endif</tr></thead>
                <tbody>@foreach($repairs as $r)<tr><td>{{ $r->problem }}</td><td>{{ $r->sent_to }}</td><td class="nw">{{ $r->sent_on->format('d/m/Y') }}</td><td class="nw">{{ $r->finished_on ? $r->finished_on->format('d/m/Y') : __('Not yet') }}</td>
                    <td>{{ $r->outcome === 'fixed' ? __('Fixed') : ($r->outcome ? __('Could not be repaired') : '') }}@if($r->result_note)<small>{{ $r->result_note }}</small>@endif</td>@if($manage)<td class="nw">{{ $r->cost !== null ? number_format($r->cost) : '' }}</td>@endif</tr>@endforeach</tbody>
            </table></div></div>
        </div>
        @endif
        @if($subject['kind'] === 'item' && $moves->isNotEmpty())
        <div class="eq-section" style="margin-bottom:22px"><h5>{{ __('Moves') }}</h5>
            <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
                <thead><tr><th>{{ __('When') }}</th><th>{{ __('Room') }}</th><th>{{ __('Own person') }}</th><th>{{ __('Why') }}</th><th>{{ __('By') }}</th></tr></thead>
                <tbody>@foreach($moves as $m)<tr><td class="nw">{{ $m->created_at->format('d/m/Y H:i') }}</td>
                    <td>@if($m->from_place_id !== $m->to_place_id){{ __('From :a to :b', ['a' => optional($m->fromPlace)->name ?? __('no room'), 'b' => optional($m->toPlace)->name ?? __('no room')]) }}@else{{ __('Same room') }}@endif</td>
                    <td>@if($m->from_keeper_id !== $m->to_keeper_id){{ __('From :a to :b', ['a' => optional($m->fromKeeper)->name ?? __('nobody'), 'b' => optional($m->toKeeper)->name ?? __('nobody')]) }}@else{{ __('Same') }}@endif</td>
                    <td>{{ $m->reason }}</td><td>{{ optional($m->mover)->name }}</td></tr>@endforeach</tbody>
            </table></div></div>
        </div>
        @endif

        @if($subject['kind'] === 'item')<div class="eq-section"><h5>{{ __('Loans') }}</h5></div>@endif
        <div class="eq-card" style="padding:0">
            <div class="eq-table-wrap">
                <table class="eq-table">
                    <thead><tr>
                        <th>{{ $subject['kind'] === 'item' ? __('Borrowed by') : __('Item') }}</th>
                        <th>{{ __('For') }}</th><th>{{ __('Lent') }}</th><th>{{ __('Due') }}</th><th>{{ __('Back') }}</th><th>{{ __('Condition') }}</th><th>{{ __('Desk staff') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse($rows as $r)
                        @php $l = $r['loan']; @endphp
                        <tr class="{{ $l->status === 'out' && $r['late'] ? 'late' : '' }}">
                            <td>
                                @if($subject['kind'] === 'item')
                                    <a href="{{ route('admin.equipment.history.person', ['type' => $r['borrower']['type'], 'id' => $r['borrower']['id']]) }}">{{ $r['borrower']['name'] }}</a><small>{{ $r['borrower']['role'] }}</small>
                                @else
                                    <a href="{{ route('admin.equipment.history.item', $l->equipment_item_id) }}"><b>{{ $l->item->code }}</b></a><small>{{ $l->item->name }}</small>
                                @endif
                            </td>
                            <td>{{ $r['purpose'] }}</td>
                            <td class="nw">{{ $r['lent'] }}</td>
                            <td class="nw">{{ $r['due'] }}</td>
                            <td class="nw">
                                @if($l->status === 'out')<span class="eq-pill {{ $r['status']['tone'] }}">{{ $r['status']['text'] }}</span>
                                @elseif($l->status === 'lost')<span class="eq-pill bad">{{ __('Lost') }}</span>
                                @else{{ $r['returned'] }}@if($r['late'])<small style="color:var(--eq-bad)">{{ __('late') }}</small>@endif
                                    @if($r['returner'] && $r['returner']['key'] !== $r['borrower']['key'])<small>{{ __('by :name', ['name' => $r['returner']['name']]) }}</small>@endif
                                @endif
                            </td>
                            <td>
                                @if($l->return_condition === 'fine')<span class="eq-pill good">{{ __('Fine') }}</span>
                                @elseif($l->return_condition)<span class="eq-pill {{ $l->return_condition === 'damaged' ? 'bad' : 'warn' }}">{{ $l->return_condition === 'damaged' ? __('Damaged') : __('Something missing') }}</span>@endif
                                @if($r['missing'] && $l->status === 'returned')<small>{{ __('Missing: :list', ['list' => implode(', ', $r['missing'])]) }}</small>@endif
                                @if($l->return_note)<small>{{ $l->return_note }}</small>@endif
                                @if($l->follow_up_cleared_at)<small>{{ __('Settled: :note', ['note' => $l->follow_up_note]) }}</small>@endif
                            </td>
                            <td><small style="margin:0">{{ __('Out: :name', ['name' => trim(optional($l->lender)->first_name . ' ' . optional($l->lender)->last_name)]) }}</small>@if($l->receiver)<small>{{ __('In: :name', ['name' => trim($l->receiver->first_name . ' ' . $l->receiver->last_name)]) }}</small>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><div class="eq-empty">{{ __('Nothing has been lent yet.') }}</div></td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
