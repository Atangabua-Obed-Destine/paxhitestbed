@extends('admin.layouts.master')
@section('title', trans_choice('module_role', 2))

@section('page_css')
<link rel="stylesheet" href="{{ asset('dashboard/css/roles.css') }}?v={{ @filemtime(public_path('dashboard/css/roles.css')) }}">
@endsection

@section('content')
<div class="main-body">
    <div class="page-wrapper">
        <div class="card rl-list" id="roleList">
            <div class="card-header">
                <div>
                    <h5 class="mb-0">{{ trans_choice('module_role', 2) }}</h5>
                    <p>{{ __('A role is a set of rights. Somebody with several roles has the rights of all of them. Roles are given on the staff record.') }}</p>
                </div>
                @can($access.'-create')
                <a href="{{ route($route.'.create') }}" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> {{ __('New role') }}</a>
                @endcan
            </div>
            <div class="card-block">
                <div class="rl-tools">
                    <div class="rl-switch" role="group" aria-label="{{ __('Show') }}">
                        <button type="button" data-show="roles" class="is-on" aria-pressed="true">{{ trans_choice('{1} 1 role|[2,*] :count roles', $roles->count(), ['count' => $roles->count()]) }}</button>
                        <button type="button" data-show="can" aria-pressed="false">{{ __('Who can do what') }}</button>
                    </div>
                    <div class="rl-search">
                        <i class="fas fa-search" aria-hidden="true"></i>
                        <input type="search" id="roleSearch" autocomplete="off" data-roles="{{ __('Find a role or a person') }}" data-can="{{ __('What do they do? e.g. delete student, approve payroll') }}"
                               placeholder="{{ __('Find a role or a person') }}" aria-label="{{ __('Search') }}">
                    </div>
                </div>

                <div data-part="roles">
                    <table class="rl-roles">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('field_role') }}</th>
                                <th scope="col">{{ __('Who has it') }}</th>
                                <th scope="col">{{ __('Rights') }}</th>
                                <th scope="col">{{ __('Mostly for') }}</th>
                                <th scope="col"><span class="visually-hidden">{{ __('field_action') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($roles as $row)
                            @php
                                $editable = !$row->all && auth()->user()->can($access.'-edit') && !\App\Support\OwnRecord::holdsRole($row->id);
                                $url = $editable ? route($route.'.edit', $row->id) : route($route.'.show', $row->id);
                                $names = $row->people->map(fn ($p) => trim($p->first_name . ' ' . $p->last_name));
                            @endphp
                            <tr data-find="{{ $row->name }} {{ $names->implode(' ') }}">
                                <td><a class="rl-role" href="{{ $url }}">{{ $row->name }}</a></td>
                                <td class="w">
                                    @if($names->isEmpty())
                                        <small>{{ __('Nobody') }}</small>
                                    @else
                                        {{ $names->take(3)->implode(', ') }}@if($names->count() > 3) <small>{{ __('and :n more', ['n' => $names->count() - 3]) }}</small>@endif
                                    @endif
                                </td>
                                <td class="n">
                                    @if($row->all)
                                        {{ __('Always every right') }}
                                    @elseif(!$row->rights)
                                        @if($names->isNotEmpty())<span class="warn">{{ __('None: it gives them nothing') }}</span>@else<small>{{ __('None') }}</small>@endif
                                    @else
                                        {{ __(':n of :of', ['n' => $row->rights, 'of' => $total]) }}
                                        <span class="rl-bar-of" aria-hidden="true"><span style="width:{{ max(2, round($row->rights / $total * 100)) }}%"></span></span>
                                    @endif
                                </td>
                                <td>
                                    @if($row->rights && !$row->all)
                                        @if($row->rights / $total > .9)
                                            <span class="warn">{{ __('Nearly everything') }}</span>
                                        @else
                                            {{ $row->covers->take(3)->pluck('label')->implode(', ') }}@if($row->covers->count() > 3) <small>{{ __('and :n more', ['n' => $row->covers->count() - 3]) }}</small>@endif
                                        @endif
                                    @endif
                                </td>
                                <td class="do">
                                    <a class="rl-do" href="{{ $url }}">{{ $editable ? __('btn_edit') : __('btn_view') }}</a>
                                    @can($access.'-create')
                                    @unless($row->all)<a class="rl-do" href="{{ route($route.'.create', ['from' => $row->id]) }}" title="{{ __('A new role that starts with the same rights') }}">{{ __('Copy') }}</a>@endunless
                                    @endcan
                                    @can($access.'-delete')
                                    @if($row->deletable)
                                    <button type="button" class="rl-do is-del" data-bs-toggle="modal" data-bs-target="#deleteModal-{{ $row->id }}">{{ __('btn_delete') }}</button>
                                    @include('admin.layouts.inc.delete')
                                    @endif
                                    @endcan
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="rl-hint" data-none hidden>{{ __('No role or person is called that.') }}</p>
                </div>

                <div data-part="can" hidden>
                    <p class="rl-hint" data-ask>{{ __('Type what you want to know about. You will see which roles can do it, and how many people have them.') }}</p>
                    <ul class="rl-can"></ul>
                    <p class="rl-hint" data-none hidden>{{ __('No right is called that. Try another word.') }}</p>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('page_js')
<script src="{{ asset('dashboard/js/search-match.js') }}?v={{ @filemtime(public_path('dashboard/js/search-match.js')) }}"></script>
<script>
(function () {
    var rights = {!! json_encode($rights, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!},
        roles = {!! json_encode($roles->mapWithKeys(fn ($r) => [$r->id => ['name' => $r->name, 'n' => $r->people->count()]]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!},
        base = {!! json_encode(route($route.'.show', '__ID__')) !!}, nobody = {!! json_encode(__('No role can do this, except Super Admin.')) !!};
    var root = document.getElementById('roleList'), search = document.getElementById('roleSearch'), M = window.PaxMatch, show = 'roles';
    var parts = { roles: root.querySelector('[data-part=roles]'), can: root.querySelector('[data-part=can]') }, list = root.querySelector('.rl-can');

    rights.forEach(function (r) { r.e = { name: M.plain(r.item), words: M.plain(r.what + ' ' + r.item), far: M.plain(r.area) }; });

    function look() {
        var said = search.value.trim(), typed = M.words(said);
        if (show === 'roles') {
            var any = false;
            parts.roles.querySelectorAll('tbody tr').forEach(function (tr) {
                var words = M.plain(tr.dataset.find), ok = !said || M.plain(said).split(' ').every(function (w) { return (' ' + words).indexOf(' ' + w) >= 0; });
                tr.hidden = !ok; any = any || ok;
            });
            parts.roles.querySelector('[data-none]').hidden = any;
            return;
        }
        // "delete students" and "student" name the same thing.
        typed = typed.map(function (w) { return w.length > 4 ? w.replace(/s$/, '') : w; });
        var found = !said ? [] : rights.map(function (r) { return { r: r, s: M.score(r.e, typed), near: typed.some(function (w) { return r.e.far.indexOf(w) === 0; }) }; }).filter(function (x) { return x.s; })
            .sort(function (a, b) { return b.s - a.s || b.near - a.near || a.r.item.length - b.r.item.length; }).slice(0, 25);
        list.textContent = '';
        found.forEach(function (x) {
            var li = document.createElement('li'), l = document.createElement('div'), b = document.createElement('b'), s = document.createElement('small'), d = document.createElement('div');
            b.textContent = x.r.item + ': ' + x.r.what; s.textContent = x.r.area; l.append(b, s);
            x.r.roles.forEach(function (id, i) {
                var a = document.createElement('a'); a.href = base.replace('__ID__', id); a.textContent = roles[id].name;
                if (i) { d.append(', '); } d.append(a, ' (' + roles[id].n + ')');
            });
            if (x.r.roles.length < 2) { d.className = 'none'; d.textContent = nobody; }
            li.append(l, d); list.appendChild(li);
        });
        parts.can.querySelector('[data-ask]').hidden = !!said;
        parts.can.querySelector('[data-none]').hidden = !said || !!found.length;
    }
    root.querySelectorAll('[data-show]').forEach(function (b) {
        b.addEventListener('click', function () {
            show = b.dataset.show;
            root.querySelectorAll('[data-show]').forEach(function (x) { x.classList.toggle('is-on', x === b); x.setAttribute('aria-pressed', x === b); });
            parts.roles.hidden = show !== 'roles'; parts.can.hidden = show !== 'can';
            search.placeholder = search.dataset[show]; search.value = ''; look(); search.focus();
        });
    });
    search.addEventListener('input', look);
})();
</script>
@endsection
