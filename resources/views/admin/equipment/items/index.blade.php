@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('Property list') }}</h4>
                <p class="eq-sub">{{ __('Everything the school owns. Each item has its own code and sticker.') }}</p>
            </div>
            <div class="eq-head-side">
                <a class="eq-btn eq-btn-ghost eq-btn-sm" download href="{{ route('admin.equipment.items.export', $filters) }}"><i class="fas fa-file-excel"></i> {{ __('Excel file') }}</a>
                @can('equipment-manage')
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.import') }}"><i class="fas fa-upload"></i> {{ __('Bring in a list') }}</a>
                <a class="eq-btn eq-btn-primary eq-btn-sm" href="{{ route('admin.equipment.items.create') }}"><i class="fas fa-plus"></i> {{ __('Add items') }}</a>
                @endcan
            </div>
        </div>
        @include('admin.equipment._guide', ['topic' => auth('web')->user()->can('equipment-manage') ? 'list' : 'find'])

        <form method="get" class="eq-filters">
            <input class="eq-input" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="{{ __('Code, name, serial or room') }}" aria-label="{{ __('Search') }}">
            <select class="eq-select" name="place" aria-label="{{ __('Room') }}">
                <option value="">{{ __('All rooms') }}</option>
                @foreach($places as $p)<option value="{{ $p->id }}" @selected(($filters['place'] ?? '') == $p->id)>{{ $p->name }}</option>@endforeach
            </select>
            <select class="eq-select" name="kind" aria-label="{{ __('Kind') }}">
                <option value="">{{ __('All kinds') }}</option>
                @foreach($kinds as $k)<option value="{{ $k }}" @selected(($filters['kind'] ?? '') === $k)>{{ $k }}</option>@endforeach
            </select>
            @if($desks->count() > 1)
            <select class="eq-select" name="desk" aria-label="{{ __('Desk') }}">
                <option value="">{{ __('All desks') }}</option>
                @foreach($desks as $d)<option value="{{ $d->id }}" @selected(($filters['desk'] ?? '') == $d->id)>{{ $d->name }}</option>@endforeach
            </select>
            @endif
            <select class="eq-select" name="state" aria-label="{{ __('State') }}">
                <option value="">{{ __('Any state') }}</option>
                @foreach($states as $k => $v)<option value="{{ $k }}" @selected(($filters['state'] ?? '') === $k)>{{ $v }}</option>@endforeach
            </select>
            <select class="eq-select" name="lendable" aria-label="{{ __('Lending') }}">
                <option value="">{{ __('Lent or not') }}</option>
                <option value="1" @selected(($filters['lendable'] ?? '') === '1')>{{ __('Can be lent') }}</option>
                <option value="0" @selected(($filters['lendable'] ?? '') === '0')>{{ __('Not lent') }}</option>
            </select>
            <button class="eq-btn eq-btn-ghost eq-btn-sm" type="submit">{{ __('Show') }}</button>
            @if(array_filter($filters, fn ($v) => $v !== null && $v !== ''))<a href="{{ route('admin.equipment.items.index') }}" style="font-size:14px">{{ __('Clear') }}</a>@endif
        </form>
        @php $only = ['place' => __('Items without a room.'), 'keeper' => __('Items nobody answers for: they have no person of their own, and nobody looks after their room.'), 'warranty' => __('Items whose warranty ends within 60 days.')][$filters['missing'] ?? ''] ?? (!empty($filters['added']) ? __('The items you have just added. Tick the box at the top to choose them all, then print their stickers.') : null); @endphp
        @if($only)<div class="eq-info" style="margin-bottom:12px">{{ $only }}</div>@endif
        <p class="eq-sub" style="margin-bottom:8px">{{ trans_choice(':count item|:count items', $items->total(), ['count' => number_format($items->total())]) }}</p>

        <div class="eq-card" style="padding:0">
            <div class="eq-table-wrap">
                <table class="eq-table">
                    <thead><tr>
                        @can('equipment-manage')<th style="width:36px"><input type="checkbox" id="eq-all" aria-label="{{ __('Choose all on this page') }}"></th>@endcan
                        <th>{{ __('Code') }}</th><th>{{ __('Item') }}</th><th>{{ __('Room') }}</th><th>{{ __('Answers for it') }}</th><th>{{ __('Who may borrow') }}</th><th>{{ __('Now') }}</th>@can('equipment-manage')<th></th>@endcan
                    </tr></thead>
                    <tbody>
                    @forelse($items as $item)
                        <tr>
                            @can('equipment-manage')<td><input type="checkbox" class="eq-pick" value="{{ $item->id }}" aria-label="{{ __('Choose :code', ['code' => $item->code]) }}"></td>@endcan
                            <td class="nw"><a href="{{ route('admin.equipment.history.item', $item->id) }}"><b>{{ $item->code }}</b></a></td>
                            <td>{{ $item->name }}<small>{{ collect([$item->category, $item->serial_number])->filter()->implode(' · ') }}</small></td>
                            <td>{{ optional($item->place)->name ?? __('No room') }}</td>
                            <td>{{ optional($item->answersFor())->name ?? __('Nobody yet') }}</td>
                            <td>{{ !$item->lendable ? __('Not lent') : ($item->students_may_borrow ? __('Staff and students') : __('Staff only')) }}</td>
                            <td>@include('admin.equipment._now')</td>
                            @can('equipment-manage')<td class="nw"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.items.edit', $item->id) }}">{{ __('Edit') }}</a></td>@endcan
                        </tr>
                    @empty
                        <tr><td colspan="8"><div class="eq-empty">{{ $everything ? __('Nothing matches. Clear the filters to see everything.') : __('Nothing yet. Add the school\'s laptops, projectors, furniture and lab equipment, or bring in your Excel list.') }}</div></td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        {{ $items->links() }}

        @can('equipment-manage')
        <div class="eq-pickbar" id="eq-pickbar" hidden>
            <b id="eq-count"></b>
            <button type="button" class="eq-btn eq-btn-ghost eq-btn-sm" data-go="stickers"><i class="fas fa-print"></i> {{ __('Print stickers') }}</button>
            <button type="button" class="eq-btn eq-btn-ghost eq-btn-sm" data-go="move"><i class="fas fa-exchange-alt"></i> {{ __('Move') }}</button>
            @can('fixed-asset-create')<button type="button" class="eq-btn eq-btn-ghost eq-btn-sm" data-go="asset"><i class="fas fa-calculator"></i> {{ __('Asset register') }}</button>@endcan
        </div>
        @endcan
    </div>
</div>
@endsection

@section('page_js')
<script>
{
    const all = document.getElementById('eq-all'), bar = document.getElementById('eq-pickbar');
    const picks = () => [...document.querySelectorAll('.eq-pick')];
    const T = {!! json_encode(['one' => __('1 item chosen'), 'many' => __(':n items chosen')]) !!};
    const go = {!! json_encode(['stickers' => route('admin.equipment.items.stickers', [], false), 'move' => route('admin.equipment.move', [], false), 'asset' => route('admin.fixed-assets.create', [], false)]) !!};
    const base = {!! json_encode(request()->getBaseUrl()) !!};
    const sync = () => {
        const n = picks().filter(p => p.checked).length;
        bar.hidden = !n;
        document.getElementById('eq-count').textContent = n === 1 ? T.one : T.many.replace(':n', n);
        all.checked = n > 0 && n === picks().length;
    };
    if (bar) {
        all.addEventListener('change', () => { picks().forEach(p => { p.checked = all.checked; }); sync(); });
        picks().forEach(p => p.addEventListener('change', sync));
        bar.addEventListener('click', e => {
            const b = e.target.closest('[data-go]');
            if (!b) return;
            const ids = picks().filter(p => p.checked).map(p => p.value).join(',');
            const url = base + go[b.dataset.go] + (b.dataset.go === 'asset' ? '?property=' : '?ids=') + ids;
            b.dataset.go === 'stickers' ? window.open(url, '_blank') : window.location.assign(url);
        });
        sync();
    }
}
</script>
@endsection
