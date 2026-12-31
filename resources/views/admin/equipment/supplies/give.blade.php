@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head"><div><h4 class="eq-title">{{ $title }}</h4><p class="eq-sub">{{ __('To a department, a member of staff or a student. The stock goes down at once.') }}</p></div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.supplies.requests.index', ['state' => 'approved']) }}">{{ __('Approved requests to give') }}</a></div></div>
        @include('admin.equipment._guide', ['topic' => 'supply-give'])
        <div class="eq-card">
            <form method="post" action="{{ route('admin.equipment.supplies.give.store') }}" class="eq-form" id="eq-give">
                @csrf <input type="hidden" name="once" value="{{ Str::uuid() }}">
                @php $to = old('to', 'department'); @endphp
                <div>@include('admin.equipment.supplies._place', ['label' => __('Taken from')])</div>
                <div>
                    <span class="t" style="display:block;margin-bottom:5px;font-size:13px;font-weight:600;color:var(--eq-ink)">{{ __('Given to') }}</span>
                    <div class="eq-inline" role="radiogroup" aria-label="{{ __('Given to') }}" style="gap:18px;margin-bottom:8px">@foreach(['department' => __('A department'), 'staff' => __('A member of staff'), 'student' => __('A student')] as $k => $l)<label class="eq-check" style="margin:0"><input type="radio" name="to" value="{{ $k }}" @checked($to === $k)> {{ $l }}</label>@endforeach</div>
                    <div data-to="department"><select class="eq-select select2" name="department_id" aria-label="{{ __('Department') }}"><option value="">{{ __('Choose the department') }}</option>@foreach($departments as $d)<option value="{{ $d->id }}" @selected(old('department_id') == $d->id)>{{ $d->title }}</option>@endforeach</select></div>
                    <div data-to="staff"><select class="eq-select select2" name="staff_id" aria-label="{{ __('Member of staff') }}"><option value="">{{ __('Choose the person') }}</option>@foreach($staff as $u)<option value="{{ $u->id }}" @selected(old('staff_id') == $u->id)>{{ $u->name }}{{ $u->staff_id ? ' (' . $u->staff_id . ')' : '' }}</option>@endforeach</select></div>
                    <div data-to="student"><input class="eq-input" id="eq-student" name="student" value="{{ old('student') }}" autocomplete="off" placeholder="{{ __('Scan the ID card, or type the matricule') }}" aria-label="{{ __('Matricule') }}"><div class="eq-flash" id="eq-who" role="status"></div></div>
                    @error('student')<span class="err">{{ $message }}</span>@enderror
                </div>
                @include('admin.equipment.supplies._lines', ['mode' => 'give'])
                <div class="eq-grid2">
                    <div data-to="department"><label class="t" for="collected_by">{{ __('Collected by') }}</label><input class="eq-input" id="collected_by" name="collected_by" value="{{ old('collected_by') }}" maxlength="150" placeholder="{{ __('Name of the person who takes it') }}"></div>
                    <div><label class="t" for="reason">{{ __('What for') }}</label><input class="eq-input" id="reason" name="reason" value="{{ old('reason') }}" maxlength="250" placeholder="{{ __('First semester exams') }}"></div>
                </div>
                <div><button class="eq-btn eq-btn-primary" type="submit">{{ __('Give out') }}</button></div>
            </form>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', () => {
            const f = document.getElementById('eq-give'), radios = [...f.querySelectorAll('[name="to"]')], box = document.getElementById('eq-student'), who = document.getElementById('eq-who');
            const pick = () => { const v = radios.find(r => r.checked).value; f.querySelectorAll('[data-to]').forEach(d => d.hidden = d.dataset.to !== v); };
            radios.forEach(r => r.addEventListener('change', pick)); pick();
            let asked = '';
            const look = async () => {
                const code = box.value.trim(); if (!code || code === asked) return; asked = code;
                try { const r = await fetch(@json(route('admin.equipment.supplies.who', [], false)) + '?code=' + encodeURIComponent(code), { headers: { Accept: 'application/json' } }), j = await r.json();
                    if (box.value.trim() !== code) return;
                    who.className = 'eq-flash ' + (j.ok ? 'ok' : 'no'); who.textContent = j.ok ? j.name + (j.detail ? ' · ' + j.detail : '') : j.message; } catch (e) { asked = ''; }
            };
            box.addEventListener('change', look); box.addEventListener('input', () => { who.className = 'eq-flash'; });
            // A handheld scanner presses Enter: show who it is instead of sending the form.
            box.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); look(); } });
            if (box.value) look();
        });
        </script>
    </div>
</div>
@endsection
