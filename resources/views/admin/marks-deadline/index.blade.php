@extends('admin.layouts.master')
@section('title', $title)

@section('page_css')
<style>
    .mdl-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:.75rem}
    .mdl-card{border:1px solid #dfe5ec;border-radius:8px;padding:.85rem 1rem;background:#fff;display:flex;flex-direction:column;gap:.45rem}
    .mdl-card.is-on{border-color:#15233b;box-shadow:inset 0 0 0 1px #15233b}
    .mdl-card a.mdl-name{font-weight:700;color:#15233b;text-decoration:none}
    .mdl-card a.mdl-name:hover{text-decoration:underline}
    .mdl-bar{height:6px;border-radius:3px;background:#e9edf2;overflow:hidden}
    .mdl-bar span{display:block;height:100%;background:#0f7a3d}
    .mdl-sub{font-size:.8rem;color:#56637a}
    .mdl-who{border:1px solid #dfe5ec;border-radius:8px;margin-bottom:.75rem;background:#fff}
    .mdl-head{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem .9rem;padding:.7rem 1rem}
    .mdl-head b{color:#15233b;font-size:.95rem}
    .mdl-head .mdl-act{margin-left:auto;display:flex;gap:.4rem}
    .mdl-who table{width:100%;font-size:.85rem;table-layout:fixed}
    .mdl-who td{padding:.45rem 1rem;border-top:1px solid #eef1f5;color:#3a475c;vertical-align:middle}
    .mdl-who td.c{white-space:nowrap;font-weight:600;color:#15233b;width:130px}
    .mdl-who td.n{white-space:nowrap;text-align:right;font-variant-numeric:tabular-nums;width:150px}
    .mdl-who td.w{width:190px}
    .mdl-who td.o{width:110px}
    .mdl-tag{display:inline-block;padding:.08rem .5rem;border-radius:4px;font-size:.74rem;font-weight:600;white-space:nowrap;border:1px solid}
    .mdl-done{background:#eaf6ef;color:#0b6230;border-color:#bfe2cd}
    .mdl-part{background:#fdf8ec;color:#7a5406;border-color:#e8d9a8}
    .mdl-draft{background:#eef4fc;color:#1d4f91;border-color:#c6d8f0}
    .mdl-none{background:#fdf0ee;color:#8f2b22;border-color:#f0cdc9}
    .mdl-who td.b{width:330px}
    .mdl-gap{display:inline-block;width:152px}
    .mdl-alert{border-color:#e0b95a;scroll-margin-top:80px}
    .mdl-alert .mdl-head{background:#fdf8ec;border-radius:8px 8px 0 0}
    .mdl-alert tr.more td{border-top:0;padding-top:0}
    .mdl-alert td strong{font-weight:600;color:#15233b;margin-right:.35rem}
    .mdl-alert .mdl-head i,.mdl-warn{color:#8a5a00}
    .mdl-ext{font-size:.8rem;color:#56637a;padding:.45rem 1rem;border-top:1px solid #eef1f5;display:flex;gap:.6rem;align-items:center;flex-wrap:wrap}
    @media (max-width:575px){.mdl-head .mdl-act{margin-left:0;width:100%}
        .mdl-who table,.mdl-who tbody{display:block}
        .mdl-who tr{display:flex;flex-wrap:wrap;align-items:center;gap:.2rem .7rem;padding:.5rem 1rem;border-top:1px solid #eef1f5}
        .mdl-who td,.mdl-who td.c,.mdl-who td.n{border:0;padding:0;width:auto;text-align:left}
        .mdl-who td.t{flex:1 0 60%}
        .mdl-who td.o{margin-left:auto}
        .mdl-gap{display:none}
        .mdl-who td.b{width:100%;display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:.4rem}
    }
</style>
@endsection

@section('content')
@php
    $stateText = [
        'done' => __('Submitted'), 'part' => __('Partly submitted'), 'draft' => __('Draft only'), 'none' => __('Not started'),
    ];
    $deadline = $chosen['deadline'] ?? null;
@endphp
<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header d-flex flex-wrap align-items-center" style="gap:.75rem">
                        <div>
                            <h5 class="mb-0">{{ $title }}</h5>
                            <small class="text-muted">{{ __('By when lecturers submit their marks. A course is in when every student registered for it has a submitted mark.') }}</small>
                        </div>
                        <form method="get" class="ms-auto">
                            <label class="visually-hidden" for="mdlSession">{{ __('field_session') }}</label>
                            <select class="form-control form-control-sm" name="session" id="mdlSession" onchange="this.form.submit()">
                                @foreach($sessions as $s)
                                <option value="{{ $s->id }}" @selected($session && $s->id === $session->id)>{{ $s->title }}{{ $s->current ? ' (' . __('status_current') . ')' : '' }}</option>
                                @endforeach
                            </select>
                        </form>
                    </div>
                    <div class="card-block">
                        @if($cards->isEmpty())
                            <p class="mb-0">{{ __('Set up an academic session and the exam types first.') }}</p>
                        @else
                        <div class="mdl-cards">
                            @foreach($cards as $card)
                            @php $sum = $card['summary']; @endphp
                            <div class="mdl-card {{ $card === $chosen ? 'is-on' : '' }}">
                                <a class="mdl-name" href="{{ route('admin.marks-deadline.index', ['session' => $session->id, 'semester_type' => $card['semester_type'], 'type' => $card['type']->id]) }}"
                                   @if($card === $chosen) aria-current="true" @endif>{{ $card['title'] }}</a>
                                <div>@include('admin.marks-deadline.partials.date', ['semesterType' => $card['semester_type'], 'type' => $card['type'], 'deadline' => $card['deadline']])</div>
                                @if($sum['courses'])
                                <div class="mdl-bar"><span style="width:{{ round($sum['done'] / $sum['courses'] * 100, 1) }}%"></span></div>
                                <div class="mdl-sub">{{ __(':done of :total courses in', ['done' => $sum['done'], 'total' => $sum['courses']]) }}</div>
                                @if($sum['unassigned'])
                                <a class="mdl-sub mdl-warn" href="{{ route('admin.marks-deadline.index', ['session' => $session->id, 'semester_type' => $card['semester_type'], 'type' => $card['type']->id]) }}#no-lecturer"><i class="fas fa-exclamation-triangle"></i> {{ __(':n with no lecturer', ['n' => $sum['unassigned']]) }}</a>
                                @endif
                                @else
                                <div class="mdl-sub">{{ __('No student has registered a course yet.') }}</div>
                                @endif
                            </div>
                            @endforeach
                        </div>
                        @endif
                    </div>
                </div>
            </div>

            @if($cards->isNotEmpty())
            <div class="col-sm-12">
                <div class="d-flex flex-wrap align-items-center mb-2" style="gap:.5rem">
                    <h5 class="mb-0 me-2">{{ $chosen['title'] }}</h5>
                    <div class="btn-group btn-group-sm" role="group" aria-label="{{ __('Show') }}">
                        <button type="button" class="btn btn-outline-secondary active" data-show="all">{{ __('All lecturers') }} ({{ $lecturers->count() }})</button>
                        <button type="button" class="btn btn-outline-secondary" data-show="left">{{ __('Not finished') }} ({{ $lecturers->where('left', '>', 0)->count() }})</button>
                        <button type="button" class="btn btn-outline-secondary" data-show="done">{{ __('Finished') }} ({{ $lecturers->where('left', 0)->count() }})</button>
                    </div>
                    @if($deadline && $lecturers->where('left', '>', 0)->isNotEmpty())
                    <button type="button" class="btn btn-primary btn-sm ms-auto" data-remind="all"><i class="fas fa-paper-plane"></i> {{ __('Remind everyone not finished') }}</button>
                    @endif
                </div>
                @unless($deadline)
                <p class="text-muted small">{{ __('No deadline is set, so marks stay open. Set a date above to send reminders or give extra time.') }}</p>
                @endunless

                @if($noLecturer->isNotEmpty())
                @php $canTimetable = auth()->user()->can('class-routine-create'); $canCourse = auth()->user()->can('subject-edit'); @endphp
                <div class="mdl-who mdl-alert" id="no-lecturer">
                    <div class="mdl-head">
                        <b><i class="fas fa-exclamation-triangle"></i> {{ trans_choice('{1} 1 course has no lecturer|[2,*] :count courses have no lecturer', $noLecturer->count(), ['count' => $noLecturer->count()]) }}</b>
                        <span class="mdl-sub">{{ __('Students are registered, but nobody can enter these marks or be reminded until a lecturer is named. Add the course to the timetable. Only a course marked as taught without a class hour, such as an internship, can be given a lecturer here.') }}</span>
                    </div>
                    <table>
                        @foreach($noLecturer as $c)
                        @foreach($c['classes'] as $class)
                        <tr @class(['more' => !$loop->first])>
                            <td class="t">
                                @if($loop->first)<strong>{{ $c['codes'] }}</strong> {{ $c['title'] }}@endif
                                <div class="mdl-sub">{{ $semesters[$class['semester_id']] ?? '' }}: {{ collect($class['programs'])->map(fn ($id) => $programs[$id] ?? null)->filter()->implode(', ') }}</div>
                            </td>
                            <td class="n">{{ trans_choice('{1} 1 student|[2,*] :count students', $class['students'], ['count' => $class['students']]) }}</td>
                            <td class="n b">
                                @if($canTimetable)
                                <a class="btn btn-link btn-sm" href="{{ route('admin.class-routine.joint', ['subject' => $c['subject_id'], 'session' => $session->id, 'semester' => $class['semester_id'], 'section' => $class['section_id'], 'programs' => $class['programs']]) }}">{{ __('Add to timetable') }}</a>
                                @endif
                                @if($loop->first && $c['no_hour'])
                                <button type="button" class="btn btn-outline-primary btn-sm" data-assign="{{ $c['key'] }}"><i class="fas fa-user-plus"></i> {{ __('Assign a lecturer') }}</button>
                                @elseif($loop->first && $canCourse)
                                <a class="btn btn-link btn-sm text-muted" href="{{ route('admin.subject.edit', $c['subject_id']) }}" title="{{ __('Mark it on the course as taught without a class hour, then assign its lecturer here.') }}">{{ __('No class hour?') }}</a>
                                @else
                                <span class="mdl-gap"></span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                        @endforeach
                    </table>
                </div>
                @endif

                @forelse($lecturers as $lecturer)
                <div class="mdl-who" data-left="{{ $lecturer['left'] }}">
                    <div class="mdl-head">
                        <b>{{ $lecturer['name'] }}</b>
                        <span class="mdl-sub">{{ __(':done of :total courses in', ['done' => $lecturer['done'], 'total' => $lecturer['courses']->count()]) }}</span>
                        @if($lecturer['reminded'])
                        <span class="mdl-sub"><i class="far fa-envelope"></i> {{ __('reminded :ago', ['ago' => \Carbon\Carbon::parse($lecturer['reminded']->last_at)->diffForHumans()]) }}{{ $lecturer['reminded']->n > 1 ? ' (' . $lecturer['reminded']->n . ')' : '' }}</span>
                        @endif
                        @if($deadline && $lecturer['left'] > 0)
                        <div class="mdl-act">
                            <button type="button" class="btn btn-outline-primary btn-sm" data-remind="{{ $lecturer['id'] }}"><i class="far fa-paper-plane"></i> {{ __('Remind') }}</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-extend="{{ $lecturer['id'] }}"><i class="far fa-clock"></i> {{ __('Give extra time') }}</button>
                        </div>
                        @endif
                    </div>
                    <table>
                        @foreach($lecturer['courses'] as $c)
                        <tr>
                            <td class="c">{{ $c['codes'] }}</td>
                            <td class="t">{{ $c['title'] }}
                                @if($c['assigned'])
                                <div class="mdl-sub">{{ __('No class hour') }} &middot; <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-assign="{{ $c['key'] }}">{{ __('Change lecturer') }}</button></div>
                                @endif
                                @unless($c['configured'])
                                <div class="text-danger small"><i class="fas fa-exclamation-triangle"></i> {{ __('Mark distribution not set: the lecturer cannot submit until it is.') }}</div>
                                @endunless
                            </td>
                            <td class="n w">{{ __(':in of :total', ['in' => $c['in'], 'total' => $c['total']]) }}@if($c['draft']) <small class="text-muted">&middot; {{ __(':n in draft', ['n' => $c['draft']]) }}</small>@endif</td>
                            <td class="n"><span class="mdl-tag mdl-{{ $c['state'] }}">{{ $stateText[$c['state']] }}</span></td>
                            <td class="n o">@if($c['url'] && auth()->user()->can('exam-marking'))<a href="{{ $c['url'] }}">{{ __('Open sheet') }}</a>@endif</td>
                        </tr>
                        @endforeach
                    </table>
                    @foreach($lecturer['extensions'] as $e)
                    <div class="mdl-ext">
                        <span><i class="far fa-clock"></i> <strong>{{ $e->subject->code ?? __('All courses') }}</strong>: {{ __('extra time until :when', ['when' => $e->closesAtLabel()]) }} ({{ $e->countdown() }})</span>
                        <span>{{ $e->reason }} &middot; {{ optional($e->granter)->name }}</span>
                        <form method="post" action="{{ route('admin.marks-deadline.end-extension', $e->id) }}" class="ms-auto"
                              onsubmit="return confirm('{{ __('Take this extra time back?') }}');">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-link btn-sm p-0 text-danger">{{ __('Take back') }}</button>
                        </form>
                    </div>
                    @endforeach
                </div>
                @empty
                <div class="mdl-who"><div class="mdl-head mdl-sub">{{ __('No lecturer has a course with registered students on this timetable yet.') }}</div></div>
                @endforelse
            </div>
            @endif
        </div>
    </div>
</div>

@if($cards->isNotEmpty())
@php
    $toAssign = $chosen['courses']->filter(fn ($c) => $c['classes'] && ($c['no_hour'] || $c['assigned']))->unique('key')->map(fn ($c) => [
        'key' => $c['key'], 'id' => $c['subject_id'], 'name' => $c['codes'] . ' ' . $c['title'], 'assigned' => $c['assigned'],
        'seats' => collect($c['classes'])->flatMap(fn ($class) => collect($class['seats'])->map(fn ($s) => [
            'key' => $s['key'], 'now' => $s['teacher_id'], 'students' => $s['students'],
            'title' => ($programs[$s['program_id']] ?? '') . ', ' . ($semesters[$class['semester_id']] ?? ''),
        ]))->values(),
    ])->values();
@endphp
@if($toAssign->isNotEmpty())
<div class="modal fade" id="assignModal" tabindex="-1" aria-hidden="true" aria-labelledby="assignTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" action="{{ route('admin.marks-deadline.assign') }}">
            @csrf
            <input type="hidden" name="session_id" value="{{ $session->id }}">
            <input type="hidden" name="semester_type" value="{{ $chosen['semester_type'] }}">
            <input type="hidden" name="exam_type_id" value="{{ $chosen['type']->id }}">
            <input type="hidden" name="subject_id" id="assignCourse">
            <div class="modal-header">
                <h5 class="modal-title" id="assignTitle">{{ __('Assign a lecturer') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('btn_close') }}"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2"><strong id="assignName"></strong></p>
                <p class="text-muted small">{{ __('For a course with no class hour. It does not appear on the timetable. The lecturer can enter its CA and Final Exam marks, take attendance and be reminded, for this semester only.') }}</p>
                <div class="form-group">
                    <label class="form-label" for="assignAll">{{ __('Lecturer') }}</label>
                    <select class="form-control" id="assignAll"></select>
                </div>
                <div id="assignEach">
                    <div class="small text-muted mb-2">{{ __('If classes have different lecturers, change them here.') }}</div>
                    <div id="assignSeats"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-outline-danger me-auto" name="remove" value="1" id="assignRemove" formnovalidate
                        onclick="return confirm('{{ __('Take the lecturers of this course away? Marks already entered stay.') }}');">{{ __('Remove') }}</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> {{ __('btn_save') }}</button>
            </div>
        </form>
    </div>
</div>
@endif
@endif

@if($deadline)
@php
    $owing = $lecturers->where('left', '>', 0)->map(fn ($l) => [
        'id' => $l['id'], 'name' => $l['name'],
        'courses' => $l['courses']->where('state', '!=', 'done')->map(fn ($c) => [
            'id' => $c['subject_id'], 'code' => $c['codes'], 'title' => $c['title'], 'in' => $c['in'], 'total' => $c['total'],
        ])->values(),
    ])->values();
@endphp
<div class="modal fade" id="remindModal" tabindex="-1" aria-hidden="true" aria-labelledby="remindTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" action="{{ route('admin.marks-deadline.remind', $deadline->id) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="remindTitle">{{ __('Check the reminder before it goes') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('btn_close') }}"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="remindText">{{ __('Message') }}</label>
                <textarea class="form-control mb-1" name="message" id="remindText" rows="5" maxlength="2000" required>{{ old('message', $reminder) }}</textarea>
                <small class="text-muted d-block mb-3">{{ __('Each lecturer gets their own message in the mailbox, with only their own unfinished courses listed under this text, and an email saying it is there.') }}</small>
                <div id="remindTo"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane"></i> <span id="remindGo"></span></button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="extendModal" tabindex="-1" aria-hidden="true" aria-labelledby="extendTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="{{ route('admin.marks-deadline.extend', $deadline->id) }}">
            @csrf
            <input type="hidden" name="user_id" id="extendUser">
            <div class="modal-header">
                <h5 class="modal-title" id="extendTitle">{{ __('Give extra time') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('btn_close') }}"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small">{{ __(':title marks: the deadline is :when. Only this lecturer gets the new date.', ['title' => $chosen['title'], 'when' => $deadline->closesAtLong()]) }}</p>
                <div class="form-group">
                    <label class="form-label" for="extendCourse">{{ __('For') }}</label>
                    <select class="form-control" name="subject_id" id="extendCourse"></select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="extendUntil">{{ __('New date and time') }} <span>*</span></label>
                    <input type="datetime-local" class="form-control" name="closes_at" id="extendUntil" required
                           min="{{ ($deadline->isPast() ? now() : $deadline->closes_at)->format('Y-m-d\TH:i') }}">
                </div>
                <div class="form-group mb-0">
                    <label class="form-label" for="extendWhy">{{ __('Reason') }} <span>*</span></label>
                    <input type="text" class="form-control" name="reason" id="extendWhy" maxlength="191" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">{{ __('btn_close') }}</button>
                <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> {{ __('Give extra time') }}</button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection

@section('page_js')
<script>
(function ($) {
    'use strict';

    $('[data-show]').on('click', function () {
        var show = $(this).data('show');
        $('[data-show]').removeClass('active');
        $(this).addClass('active');
        $('.mdl-who[data-left]').each(function () {
            var left = parseInt(this.getAttribute('data-left'), 10) > 0;
            $(this).toggle(show === 'all' || (show === 'left') === left);
        });
    });

    @if(isset($toAssign) && $toAssign->isNotEmpty())
    var courses = @json($toAssign);
    var staff = @json($staff->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values());

    function people(select, chosen) {
        $('<option value="">').text(@json(__('select'))).appendTo(select.empty());
        staff.forEach(function (u) { $('<option>').val(u.id).text(u.name).appendTo(select); });
        // somebody who is no longer offered shows as not chosen
        select.val(chosen && staff.some(function (u) { return u.id === chosen; }) ? chosen : '');
    }

    $('[data-assign]').on('click', function () {
        var key = String($(this).data('assign'));
        var c = courses.filter(function (x) { return x.key === key; })[0];
        if (!c) { return; }
        var now = c.seats.map(function (s) { return s.now; });
        var same = now.every(function (n) { return n === now[0]; });
        $('#assignCourse').val(c.id);
        $('#assignName').text(c.name);
        $('#assignTitle').text(c.assigned ? @json(__('Change lecturer')) : @json(__('Assign a lecturer')));
        $('#assignRemove').toggle(c.assigned);
        people($('#assignAll').prop('required', c.seats.length === 1), same ? now[0] : null);
        var box = $('#assignSeats').empty();
        c.seats.forEach(function (s, i) {
            var row = $('<div class="form-group mb-2">').appendTo(box);
            $('<label class="form-label small mb-1">').attr('for', 'seat' + i).text(s.title + ' (' + s.students + ')').appendTo(row);
            people($('<select class="form-control form-control-sm" required>').attr({ id: 'seat' + i, name: 'lecturers[' + s.key + ']' }).appendTo(row), s.now);
        });
        $('#assignEach').toggle(c.seats.length > 1);
        $('#assignModal').modal('show');
    });
    $('#assignAll').on('change', function () { $('#assignSeats select').val(this.value); });
    @endif

    @if($deadline)
    var owing = @json($owing);
    var words = { all: @json(__('All their courses')), of: @json(__('of')), send: @json(__('Send to :n')) };

    function count() {
        var n = $('#remindTo input:checked').length;
        $('#remindGo').text(words.send.replace(':n', n)).closest('button').prop('disabled', n === 0);
    }

    $('[data-remind]').on('click', function () {
        var who = String($(this).data('remind'));
        var box = $('#remindTo').empty();
        owing.forEach(function (l) {
            if (who !== 'all' && who !== String(l.id)) { return; }
            var id = 'remind' + l.id;
            var row = $('<div class="form-check mb-2">').appendTo(box);
            $('<input type="checkbox" class="form-check-input" name="users[]" checked>').attr({ id: id, value: l.id }).appendTo(row);
            var label = $('<label class="form-check-label">').attr('for', id).appendTo(row);
            $('<strong>').text(l.name).appendTo(label);
            l.courses.forEach(function (c) {
                $('<div class="small text-muted">').text(c.code + ' ' + c.title + ': ' + c.in + ' ' + words.of + ' ' + c.total).appendTo(label);
            });
        });
        count();
        $('#remindModal').modal('show');
    });
    $('#remindTo').on('change', 'input', count);

    $('[data-extend]').on('click', function () {
        var id = $(this).data('extend');
        var l = owing.filter(function (x) { return x.id === id; })[0];
        if (!l) { return; }
        $('#extendUser').val(id);
        $('#extendTitle').text(@json(__('Give extra time')) + ': ' + l.name);
        var pick = $('#extendCourse').empty();
        $('<option value="">').text(words.all).appendTo(pick);
        l.courses.forEach(function (c) { $('<option>').val(c.id).text(c.code + ' ' + c.title).appendTo(pick); });
        if (l.courses.length === 1) { pick.val(l.courses[0].id); }
        $('#extendModal').modal('show');
    });
    @endif
}(jQuery));
</script>
@endsection
