@extends('admin.layouts.master')
@section('title', $role->name ?? __('New role'))

@section('page_css')
<link rel="stylesheet" href="{{ asset('dashboard/css/roles.css') }}?v={{ @filemtime(public_path('dashboard/css/roles.css')) }}">
@endsection

@section('content')
@php
    $columns = \App\Support\RightsCatalogue::COLUMNS;
    $can = $mode !== 'show';
    $have = array_flip($has);
    $working = $people->where('status', 1);
    $mine = $role && $people->contains('id', auth()->id());
    // A refused name comes back with the ticks as they were made, not as saved.
    // Only on the role they were made for: never one role's ticks on another.
    $about = $role->id ?? 'new';
    $again = $can && (string) old('about') === (string) $about;
    $ticked = $again ? (string) old('rights') : implode(',', $has);
    // "checked" when the role has everything the tick stands for.
    $on = fn (array $ids) => count(array_filter($ids, fn ($id) => isset($have[$id]))) === count($ids);
    // A right they do not have themselves cannot be added; one the role already has can still be taken away.
    $mayAdd = $givable === null ? null : array_flip($givable);
    $shut = fn (array $ids) => $mayAdd !== null && !array_filter($ids, fn ($id) => isset($have[$id]) || isset($mayAdd[$id]));
    $why = __('You do not have this right yourself, so only a Super Admin can add it.');
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <form class="rl" id="roleForm" method="post" data-mode="{{ $mode }}" data-has="{{ implode(',', $has) }}" data-name="{{ $role->name ?? '' }}" autocomplete="off"
              action="{{ $mode === 'create' ? route($route.'.store') : ($role ? route($route.'.update', $role->id) : '') }}">
            @csrf
            @if($mode === 'edit') @method('PUT') <input type="hidden" name="seen" value="{{ $seen }}"> @endif
            <input type="hidden" name="about" value="{{ $about }}">
            <input type="hidden" name="rights" value="{{ $ticked }}">

            <div class="rl-top">
                <a class="rl-back" href="{{ route($route.'.index') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i> {{ __('All roles') }}</a>

                @if($can)
                <div class="rl-name">
                    <label for="roleName">{{ __('Name of the role') }}</label>
                    <input class="form-control @error('name') is-invalid @enderror" type="text" name="name" id="roleName" maxlength="100" required
                           value="{{ $again ? old('name') : ($role->name ?? '') }}" @readonly($nameFixed) @if($mode === 'create') autofocus @endif>
                    @error('name')<div class="rl-error" role="alert">{{ $message }}</div>@enderror
                    @if($nameFixed)<small>{{ __('The program looks for this role by its name, so it stays.') }}</small>@endif
                </div>
                @else
                <h5 class="rl-title">{{ $role->name }}</h5>
                @endif

                @if($mode === 'create')
                <div class="rl-name">
                    <label for="roleFrom">{{ __('Start from') }}</label>
                    <select class="form-control" id="roleFrom" data-url="{{ route($route.'.create') }}">
                        <option value="">{{ __('Nothing ticked') }}</option>
                        @foreach($roles as $r)
                        <option value="{{ $r->id }}" @selected($from && $from->id === $r->id)>{{ __('The rights of') }} {{ $r->name }}</option>
                        @endforeach
                    </select>
                </div>
                @else
                <div class="rl-who">
                    @if($people->isEmpty())
                        <span>{{ __('Nobody has this role.') }}</span>
                    @else
                    <details>
                        <summary>{{ trans_choice('{1} 1 person has this role|[2,*] :count people have this role', $people->count(), ['count' => $people->count()]) }}</summary>
                        <ul>
                            @foreach($people as $p)
                            <li>
                                @can('user-view')<a href="{{ route('admin.user.show', $p->id) }}">{{ $p->first_name }} {{ $p->last_name }}</a>@else{{ $p->first_name }} {{ $p->last_name }}@endcan
                                @if($p->status != 1)<small>{{ __('no longer active') }}</small>@endif
                            </li>
                            @endforeach
                        </ul>
                    </details>
                    @endif
                    @if($last)
                    <small>{{ __('Last changed :when by :who', ['when' => $last->created_at->format('d/m/Y H:i'), 'who' => trim(($last->user->first_name ?? '') . ' ' . ($last->user->last_name ?? '')) ?: __('the system')]) }}</small>
                    @endif
                </div>
                @endif

                @if($mode === 'show' && !$all)
                    @if(\App\Support\OwnRecord::holdsRole($role->id))
                    <small class="rl-own"><i class="fas fa-lock" aria-hidden="true"></i> {{ \App\Support\OwnRecord::roleMessage() }}</small>
                    @else
                    @can($access.'-edit')<a class="btn btn-primary btn-sm rl-edit" href="{{ route($route.'.edit', $role->id) }}">{{ __('Change this role') }}</a>@endcan
                    @endif
                @endif
            </div>

            @if($all && $mode === 'show')
            <p class="rl-note"><i class="fas fa-infinity" aria-hidden="true"></i> {{ __('This role always has every right, including new ones. There is nothing to set.') }}</p>
            @endif

            @if($can && $givable !== null)
            <p class="rl-note"><i class="fas fa-lock" aria-hidden="true"></i> {{ __('You can add only the rights you have yourself. The others are greyed out; a Super Admin can add them.') }}
                @if($leftOut) {{ trans_choice('{1} 1 right of :role was left out.|[2,*] :count rights of :role were left out.', $leftOut, ['count' => $leftOut, 'role' => $from->name]) }} @endif</p>
            @endif

            <div class="rl-tools">
                <div class="rl-search">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <input type="search" id="rightSearch" placeholder="{{ __('Find a right, e.g. timetable or approve') }}" aria-label="{{ __('Find a right') }}">
                </div>
                @unless($all)
                <div class="rl-switch" role="group" aria-label="{{ __('Show') }}">
                    <button type="button" data-show="area" class="is-on" aria-pressed="true">{{ __('One area at a time') }}</button>
                    <button type="button" data-show="has" aria-pressed="false">{{ __('Only what is ticked') }} (<span data-total>{{ count($has) }}</span>)</button>
                </div>
                @endunless
            </div>

            <div class="rl-body">
                <nav class="rl-areas" aria-label="{{ __('Areas') }}">
                    @foreach($areas as $area)
                    <button type="button" data-area="{{ $area['key'] }}" class="{{ $loop->first ? 'is-on' : '' }}">
                        <i class="{{ $area['icon'] }}" aria-hidden="true"></i>
                        <span>{{ $area['label'] }}</span>
                        <b data-count></b>
                    </button>
                    @endforeach
                </nav>

                <div class="rl-rights">
                    @foreach($areas as $area)
                    <section data-area="{{ $area['key'] }}" @if(!$loop->first) hidden @endif aria-label="{{ $area['label'] }}">
                        <header>
                            <h6>{{ $area['label'] }}</h6>
                            <span class="rl-count" data-count></span>
                            @if($can)
                            <span class="rl-quick">
                                <button type="button" data-quick="see">{{ __('See only') }}</button>
                                <button type="button" data-quick="all">{{ __('Everything') }}</button>
                                <button type="button" data-quick="none">{{ __('Nothing') }}</button>
                            </span>
                            @endif
                        </header>
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col"><span class="visually-hidden">{{ __('Subject') }}</span></th>
                                    @foreach($columns as $label)<th scope="col" class="t">{{ __($label) }}</th>@endforeach
                                    <th scope="col" class="a">{{ __('Also') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($area['items'] as $item)
                                <tr>
                                    <th scope="row">{{ $item['label'] }}</th>
                                    @foreach($columns as $key => $label)
                                    <td class="t">
                                        @isset($item['cells'][$key])
                                        <label><input type="checkbox" data-ids="{{ implode(',', $item['cells'][$key]) }}" data-col="{{ $key }}"
                                            aria-label="{{ $item['label'] }}: {{ __($label) }}" @checked($all || $on($item['cells'][$key])) @disabled(!$can || $shut($item['cells'][$key])) @if($can && $shut($item['cells'][$key])) title="{{ $why }}" @endif><span>{{ __($label) }}</span></label>
                                        @endisset
                                    </td>
                                    @endforeach
                                    <td class="a">
                                        @foreach($item['also'] as $also)
                                        <label><input type="checkbox" data-ids="{{ implode(',', $also['ids']) }}" @checked($all || $on($also['ids'])) @disabled(!$can || $shut($also['ids'])) @if($can && $shut($also['ids'])) title="{{ $why }}" @endif><span>{{ $also['label'] }}</span></label>
                                        @endforeach
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </section>
                    @endforeach
                    <p class="rl-nothing" hidden></p>
                </div>
            </div>

            @if($can)
            <div class="rl-bar" id="roleBar">
                <span data-state aria-live="polite"></span>
                @if($mode === 'create')
                <button type="submit" class="btn btn-primary">{{ __('Create the role') }}</button>
                @else
                <button type="button" class="btn btn-primary" data-review disabled>{{ __('Review and save') }}</button>
                <button type="button" class="btn btn-light" data-undo disabled>{{ __('Undo changes') }}</button>
                @endif
            </div>
            @endif
        </form>
    </div>
</div>

@if($mode === 'edit')
<dialog class="rl-review" id="roleReview" aria-labelledby="roleReviewTitle">
    <h5 id="roleReviewTitle">{{ __('Save these changes?') }}</h5>
    <p>
        @if($working->isEmpty())
            {{ __('Nobody in service has this role, so nobody is affected for now.') }}
        @else
            {{ trans_choice('{1} This changes what 1 person can do:|[2,*] This changes what :count people can do:', $working->count(), ['count' => $working->count()]) }}
            <b>{{ $working->take(8)->map(fn ($p) => trim($p->first_name . ' ' . $p->last_name))->implode(', ') }}{{ $working->count() > 8 ? ' ' . __('and :n more', ['n' => $working->count() - 8]) : '' }}</b>.
            {{ __('What their other roles give them stays.') }}
        @endif
    </p>
    @if($mine)<p class="rl-mine"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> {{ __('You have this role yourself.') }}</p>@endif
    <div class="rl-changes"></div>
    <div class="rl-review-foot">
        <button type="button" class="btn btn-light" data-close>{{ __('Go back') }}</button>
        <button type="button" class="btn btn-primary" data-save>{{ __('Save') }}</button>
    </div>
</dialog>
@endif
@endsection

@section('page_js')
<script>
    window.ROLE_TEXT = {!! json_encode([
        'of' => __(':n of :of'),
        'none' => __('No changes'),
        'chosen' => __(':n rights ticked'),
        'changed' => __(':added added, :removed removed'),
        'renamed' => __('name changed'),
        'added' => __('Added'),
        'removed' => __('Removed'),
        'name' => __('New name'),
        'nothing' => __('No right is called “:said”. Try another word.'),
        'empty' => __('Nothing is ticked yet.'),
        'leave' => __('The changes to this role are not saved.'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!};
</script>
<script src="{{ asset('dashboard/js/search-match.js') }}?v={{ @filemtime(public_path('dashboard/js/search-match.js')) }}"></script>
<script src="{{ asset('dashboard/js/role-rights.js') }}?v={{ @filemtime(public_path('dashboard/js/role-rights.js')) }}"></script>
@endsection
