@extends('admin.layouts.master')
@section('title', $title)
@section('content')

@php
    $money = fn ($v) => format_amount((float) $v);
    $f = $editing;
    $val = fn ($field) => old($field, $f ? ($field === 'effective_from' ? optional($f->effective_from)->format('Y-m-d') : $f->{$field}) : null);
    $name = fn ($u) => trim($u->first_name . ' ' . $u->last_name) . ($u->staff_id ? ' (' . $u->staff_id . ')' : '');
    $withRates = $rates->where('status', true)->pluck('user_id')->filter()->unique()->all();
    $generalRates = $rates->where('status', true)->whereNull('user_id')->count();
@endphp

<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            {{-- ===== Add or change a rate ===== --}}
            <div class="col-lg-4">
                <form class="needs-validation" novalidate action="{{ $f ? route($route.'.update', $f->id) : route($route.'.store') }}" method="post">
                @csrf
                @if($f) @method('PUT') @endif
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $f ? __('Change a rate') : __('Add a rate') }}</h5>
                    </div>
                    <div class="card-block">
                        <p class="text-muted" style="font-size: 12px;">{{ __('Fill in only the conditions the rate depends on. Leave the others empty to mean "any".') }}</p>

                        <div class="form-group">
                            <label for="rate" class="form-label">{{ __('Rate') }} ({!! $setting->currency_symbol !!}) <span>*</span></label>
                            <input type="text" inputmode="decimal" class="form-control" name="rate" id="rate" value="{{ $val('rate') !== null ? rtrim(rtrim(number_format((float) $val('rate'), 2, '.', ''), '0'), '.') : '' }}" required>
                            <small class="form-text text-muted">{{ __('Per hour; per script for marking; per unit for other duties.') }}</small>
                        </div>
                        <div class="form-group">
                            <label for="user_id" class="form-label">{{ __('Staff member') }}</label>
                            <select class="form-control select2" name="user_id" id="user_id">
                                <option value="">{{ __('Everyone') }}</option>
                                @foreach($staff as $person)
                                <option value="{{ $person->id }}" @selected((string) $val('user_id') === (string) $person->id)>{{ $name($person) }}{{ $person->salary_type == 2 ? ' · '.__('hourly') : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="degree_type_id" class="form-label">{{ __('Level') }}</label>
                            <select class="form-control" name="degree_type_id" id="degree_type_id">
                                <option value="">{{ __('Any level') }}</option>
                                @foreach($degreeTypes as $d)
                                <option value="{{ $d->id }}" @selected((string) $val('degree_type_id') === (string) $d->id)>{{ $d->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="program_id" class="form-label">{{ __('Programme') }}</label>
                            <select class="form-control select2" name="program_id" id="program_id">
                                <option value="">{{ __('Any programme') }}</option>
                                @foreach($programs as $p)
                                <option value="{{ $p->id }}" @selected((string) $val('program_id') === (string) $p->id)>{{ $p->title }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">{{ __('A programme or a level, not both.') }}</small>
                        </div>
                        <div class="row">
                            <div class="form-group col-6">
                                <label for="study_year" class="form-label">{{ __('Year of study') }}</label>
                                <select class="form-control" name="study_year" id="study_year">
                                    <option value="">{{ __('Any year') }}</option>
                                    @for($y = 1; $y <= 6; $y++)
                                    <option value="{{ $y }}" @selected((string) $val('study_year') === (string) $y)>{{ __('Year :y', ['y' => $y]) }}</option>
                                    @endfor
                                </select>
                            </div>
                            <div class="form-group col-6">
                                <label for="activity" class="form-label">{{ __('Activity') }}</label>
                                <select class="form-control" name="activity" id="activity">
                                    <option value="">{{ __('Any activity') }}</option>
                                    @foreach($activities as $key => $a)
                                    <option value="{{ $key }}" @selected($val('activity') === $key)>{{ __($a['label']) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="effective_from" class="form-label">{{ __('Applies from') }}</label>
                            <input type="date" class="form-control" name="effective_from" id="effective_from" value="{{ $val('effective_from') }}">
                            <small class="form-text text-muted">{{ __('Leave empty for "always". For a rise, add a new rate with the date it starts: earlier months keep the old rate.') }}</small>
                        </div>
                        <div class="form-group">
                            <label for="note" class="form-label">{{ __('Note') }}</label>
                            <input type="text" class="form-control" name="note" id="note" maxlength="255" value="{{ $val('note') }}" placeholder="{{ __('e.g. agreed in contract of 1 Oct 2026') }}">
                        </div>
                        <button type="submit" class="btn btn-success btn-block"><i class="fas fa-check"></i> {{ $f ? __('Save changes') : __('Add to the rate card') }}</button>
                        @if($f)
                        <a href="{{ route($route.'.index') }}" class="btn btn-light btn-block">{{ __('Cancel') }}</a>
                        @endif
                    </div>
                </div>
                </form>

                {{-- ===== Which rate applies? ===== --}}
                <form method="get" action="{{ route($route.'.index') }}">
                <div class="card">
                    <div class="card-header"><h5>{{ __('Which rate applies?') }}</h5></div>
                    <div class="card-block">
                        <div class="form-group">
                            <label class="form-label" for="check_staff">{{ __('Staff member') }}</label>
                            <select class="form-control select2" name="check_staff" id="check_staff" required>
                                <option value="">{{ __('select') }}</option>
                                @foreach($staff as $person)
                                <option value="{{ $person->id }}" @selected(request('check_staff') == $person->id)>{{ $name($person) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="check_subject">{{ __('Course') }}</label>
                            <select class="form-control select2" name="check_subject" id="check_subject">
                                <option value="">{{ __('No particular course') }}</option>
                                @foreach($subjects as $s)
                                <option value="{{ $s->id }}" @selected(request('check_subject') == $s->id)>{{ $s->code }} {{ $s->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="check_program">{{ __('Programme') }}</label>
                            <select class="form-control select2" name="check_program" id="check_program">
                                <option value="">{{ __('Not specified') }}</option>
                                @foreach($programs as $p)
                                <option value="{{ $p->id }}" @selected(request('check_program') == $p->id)>{{ $p->title }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row">
                            <div class="form-group col-6">
                                <label class="form-label" for="check_activity">{{ __('Activity') }}</label>
                                <select class="form-control" name="check_activity" id="check_activity">
                                    @foreach($activities as $key => $a)
                                    <option value="{{ $key }}" @selected(request('check_activity', 'lecture') === $key)>{{ __($a['label']) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col-6">
                                <label class="form-label" for="check_month">{{ __('Month') }}</label>
                                <input type="month" class="form-control" name="check_month" id="check_month" value="{{ request('check_month', now()->format('Y-m')) }}">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-outline-primary btn-block"><i class="fas fa-search"></i> {{ __('Check') }}</button>

                        @if($check)
                        <div class="alert {{ $check['rate'] !== null ? 'alert-success' : 'alert-warning' }} mt-3 mb-0" id="rateCheckResult" style="font-size: 13px;">
                            @if($check['rate'] !== null)
                                <strong>{{ $money($check['rate']) }} {!! $setting->currency_symbol !!}</strong>
                                {{ __('for :name in :month.', ['name' => $name($check['user']), 'month' => $check['month']->format('F Y')]) }}
                                <div>{{ $check['label'] }}</div>
                            @else
                                {{ __('No rate applies to :name for this. The payroll will ask for the rate to be typed on the line.', ['name' => $name($check['user'])]) }}
                            @endif
                            @if($check['year'])
                                <div class="text-muted">{{ __('The course is taught in year :y of the programme.', ['y' => $check['year']]) }}</div>
                            @endif
                        </div>
                        @endif
                    </div>
                </div>
                </form>
            </div>

            {{-- ===== The rate card ===== --}}
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $title }}</h5>
                    </div>
                    <div class="card-block">
                        <div class="alert alert-info" style="font-size: 13px;">
                            <strong>{{ __('Which rate a line of hours is paid at') }}</strong>
                            <ol class="mb-1 pl-3">
                                <li>{{ __('A rate typed on the payroll line, when the claim form agrees a different one (it is flagged on the payroll).') }}</li>
                                <li>{{ __('A rate below for that staff member.') }}</li>
                                <li>{{ __('The hourly rate on their staff record, for staff paid by the hour.') }}</li>
                                <li>{{ __('A rate below for everyone.') }}</li>
                            </ol>
                            {{ __('Among the rates that fit, the most specific wins: programme, then level, then year of study, then activity. Between equal ones, the latest start date.') }}
                        </div>

                        <div class="table-responsive">
                            <table class="table table-sm table-hover" id="rateCardTable">
                                <thead>
                                    <tr>
                                        <th>{{ __('Applies to') }}</th>
                                        <th class="text-right">{{ __('Rate') }}</th>
                                        <th>{{ __('From') }}</th>
                                        <th>{{ __('Note') }}</th>
                                        <th>{{ __('Status') }}</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($rates as $r)
                                    <tr class="{{ $r->status ? '' : 'text-muted' }}">
                                        <td>{{ $r->conditionsLabel() }}</td>
                                        <td class="text-right" style="white-space: nowrap;">{{ $money($r->rate) }} {!! $setting->currency_symbol !!}<small class="text-muted"> / {{ __(\App\Models\HourlyRate::UNITS[$r->activity ? \App\Models\HourlyRate::unitOf($r->activity) : 'hour']['one']) }}</small></td>
                                        <td style="white-space: nowrap;">{{ $r->effective_from ? $r->effective_from->format('d M Y') : __('Always') }}</td>
                                        <td style="font-size: 12px;">{{ $r->note }}@if(($used[$r->id] ?? 0) > 0)<div class="text-muted">{{ trans_choice('{1} Used on 1 payroll line|[2,*] Used on :count payroll lines', $used[$r->id], ['count' => $used[$r->id]]) }}</div>@endif</td>
                                        <td>
                                            @if($r->status)
                                            <span class="badge badge-success">{{ __('In use') }}</span>
                                            @else
                                            <span class="badge badge-secondary">{{ __('Off') }}</span>
                                            @endif
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <a href="{{ route($route.'.index', ['edit' => $r->id]) }}" class="btn btn-outline-primary btn-sm" title="{{ __('Change') }}"><i class="fas fa-edit"></i></a>
                                            <form action="{{ route($route.'.toggle', $r->id) }}" method="post" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-outline-secondary btn-sm" title="{{ $r->status ? __('Switch off') : __('Switch on') }}"><i class="fas {{ $r->status ? 'fa-toggle-on' : 'fa-toggle-off' }}"></i></button>
                                            </form>
                                            @if(($used[$r->id] ?? 0) == 0)
                                            <form action="{{ route($route.'.destroy', $r->id) }}" method="post" class="d-inline" onsubmit="return confirm(@json(__('Delete this rate?')));">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-outline-danger btn-sm" title="{{ __('Delete') }}"><i class="fas fa-trash-alt"></i></button>
                                            </form>
                                            @endif
                                        </td>
                                    </tr>
                                    @empty
                                    <tr><td colspan="6" class="text-center text-muted">{{ __('No rates yet. Staff paid by the hour are paid at the rate on their staff record until rates are added here.') }}</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                {{-- ===== Staff paid by the hour ===== --}}
                <div class="card">
                    <div class="card-header">
                        <h5>{{ __('Staff paid by the hour') }}</h5>
                    </div>
                    <div class="card-block">
                        <div class="table-responsive">
                            <table class="table table-sm" id="hourlyStaffTable">
                                <thead>
                                    <tr>
                                        <th>{{ __('Staff member') }}</th>
                                        <th class="text-right">{{ __('Rate on staff record') }}</th>
                                        <th>{{ __('Rates of their own on the card') }}</th>
                                        <th>{{ __('Can be paid?') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($hourlyStaff as $person)
                                    @php
                                        $ownRates = $rates->where('status', true)->where('user_id', $person->id)->count();
                                        $catchAll = fn ($r) => !$r->program_id && !$r->degree_type_id && !$r->study_year && !$r->activity && (!$r->effective_from || $r->effective_from->lte(now()));
                                        $always = (float) $person->basic_salary > 0
                                            || $rates->where('status', true)->filter(fn ($r) => ($r->user_id == $person->id || !$r->user_id) && $catchAll($r))->count() > 0;
                                        $hasRate = $always ? 'yes' : (($ownRates > 0 || $generalRates > 0) ? 'some' : 'no');
                                    @endphp
                                    <tr>
                                        <td>{{ $name($person) }}</td>
                                        <td class="text-right">{{ (float) $person->basic_salary > 0 ? $money($person->basic_salary) : '—' }}</td>
                                        <td>{{ $ownRates ?: '—' }}</td>
                                        <td>
                                            @if($hasRate === 'yes')
                                            <span class="text-success"><i class="fas fa-check"></i> {{ __('Yes') }}</span>
                                            @elseif($hasRate === 'some')
                                            <span class="text-warning"><i class="fas fa-exclamation-circle"></i> {{ __('Only where a rate on the card fits; otherwise the rate is typed on the line') }}</span>
                                            @else
                                            <span class="text-danger"><i class="fas fa-exclamation-triangle"></i> {{ __('No rate: set one on the staff record or add one here') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                    @empty
                                    <tr><td colspan="4" class="text-center text-muted">{{ __('No staff member is set as paid by the hour (Salary type on the staff record).') }}</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@endsection
