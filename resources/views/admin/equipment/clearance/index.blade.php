@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq"><div class="page-wrapper">
    <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('Before somebody leaves: see what they still have, settle it, and give them the paper.') }}</p></div></div>
    @include('admin.equipment._guide', ['topic' => 'clearance'])

    <div class="eq-card" style="margin-bottom:16px">
        <form method="get" action="{{ route('admin.equipment.clearance.index') }}">
            <label class="eq-lbl" for="cl-q" style="margin-top:0">{{ __('Who is leaving?') }}</label>
            <div class="eq-scanform" style="max-width:640px"><input class="eq-input scan" id="cl-q" name="q" value="{{ $q }}" maxlength="100" autocomplete="off" placeholder="{{ __('Scan the card, or type matricule, staff number or name') }}" autofocus><button class="eq-btn eq-btn-primary" type="submit">{{ __('Find') }}</button></div>
        </form>
        @if($q !== '')
            @forelse($people as $m)
                @if($loop->first)<div style="margin-top:12px">@endif
                <a href="{{ route('admin.equipment.clearance.person', $m) }}" style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:4px 12px;padding:11px 2px;border-bottom:1px solid var(--eq-rule)"><span><b>{{ $members->name($m) }}</b> <small style="color:var(--eq-muted)">{{ $members->detail($m) }}</small></span><span class="eq-pill {{ $members->active($m) ? '' : 'muted' }}">{{ $m[0] === 'student' ? __('Student') : __('Staff') }}{{ $members->active($m) ? '' : ', ' . __('no longer active') }}</span></a>
                @if($loop->last)</div>@endif
            @empty
                <div class="eq-stop" role="alert" style="margin-top:12px">{{ __('Nobody found. Scan the card, or type at least 3 letters of the name.') }}</div>
            @endforelse
        @endif
    </div>

    @if($gone)
    <div class="eq-section" style="margin-top:0;margin-bottom:22px"><h5>{{ __('Already gone, and still have something') }}</h5>
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Person') }}</th><th>{{ __('Still has') }}</th></tr></thead>
            <tbody>@foreach($gone as $g)<tr><td><a href="{{ route('admin.equipment.clearance.person', $g['member']) }}"><b>{{ $members->name($g['member']) }}</b></a><small>{{ $members->detail($g['member']) }}</small>@if($g['cleared'])<span class="eq-pill warn">{{ __('Has a clearance') }}</span>@endif</td><td>{{ implode(', ', $g['things']) }}</td></tr>@endforeach</tbody>
        </table></div></div>
        <p class="eq-hint">{{ __('School fees are not in this list. They appear when you open the person.') }}</p>
    </div>
    @endif

    <div class="eq-section" style="margin-top:0"><h5>{{ __('Clearances given') }}</h5>
        <div class="eq-card" style="padding:0"><div class="eq-table-wrap"><table class="eq-table">
            <thead><tr><th>{{ __('Number') }}</th><th>{{ __('Person') }}</th><th>{{ __('Why they leave') }}</th><th>{{ __('Given') }}</th><th></th></tr></thead>
            <tbody>
            @forelse($recent as $c)
                <tr><td class="nw"><b>{{ $c->number() }}</b></td><td><a href="{{ route('admin.equipment.clearance.person', $c->person()) }}">{{ $members->name($c->person()) }}</a><small>{{ $members->detail($c->person()) }}</small></td><td>{{ $c->reasonLabel() }}</td><td>{{ $c->created_at->format('d/m/Y') }}<small>{{ $c->giver?->name }}</small></td>
                    <td>@if($c->undone_at)<span class="eq-pill bad">{{ __('Cancelled') }}</span>@elseif($c->left_open)<span class="eq-pill warn">{{ __('With things open') }}</span>@else<span class="eq-pill good">{{ __('Nothing left') }}</span>@endif</td></tr>
            @empty
                <tr><td colspan="5"><div class="eq-empty">{{ __('No clearance has been given yet.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div></div>
        {{ $recent->links() }}
    </div>
</div></div>
@endsection
