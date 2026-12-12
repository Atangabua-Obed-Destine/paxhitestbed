@extends('admin.layouts.master')
@section('title', $title)
@section('content')

@php
    $money = fn ($v) => format_amount((float) $v);
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.') ?: '0';
    $person = fn ($u) => $u ? trim($u->first_name . ' ' . $u->last_name) . ($u->staff_id ? ' (' . $u->staff_id . ')' : '') : '—';
    $query = request()->except('export');
@endphp

<div class="main-body">
    <div class="page-wrapper">
        <div class="card">
            <div class="card-header"><h5>{{ $title }}</h5></div>
            <div class="card-block">
                <form method="get" action="{{ route('admin.payroll-hours-report.index') }}" class="row align-items-end">
                    <div class="form-group col-md-2">
                        <label class="form-label" for="from">{{ __('From') }}</label>
                        <input type="month" class="form-control" name="from" id="from" value="{{ $from->format('Y-m') }}">
                    </div>
                    <div class="form-group col-md-2">
                        <label class="form-label" for="to">{{ __('To') }}</label>
                        <input type="month" class="form-control" name="to" id="to" value="{{ $to->format('Y-m') }}">
                    </div>
                    <div class="form-group col-md-2">
                        <label class="form-label" for="staff">{{ __('Staff member') }}</label>
                        <select class="form-control select2" name="staff" id="staff">
                            <option value="">{{ __('All') }}</option>
                            @foreach($staff as $s)
                            <option value="{{ $s->id }}" @selected(request('staff') == $s->id)>{{ $person($s) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-md-2">
                        <label class="form-label" for="program">{{ __('Programme') }}</label>
                        <select class="form-control select2" name="program" id="program">
                            <option value="">{{ __('All') }}</option>
                            @foreach($programs as $p)
                            <option value="{{ $p->id }}" @selected(request('program') == $p->id)>{{ $p->shortcode ?: $p->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-md-2">
                        <label class="form-label" for="subject">{{ __('Course') }}</label>
                        <select class="form-control select2" name="subject" id="subject">
                            <option value="">{{ __('All') }}</option>
                            @foreach($subjects as $s)
                            <option value="{{ $s->id }}" @selected(request('subject') == $s->id)>{{ $s->code }} {{ $s->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-md-2">
                        <label class="form-label" for="status">{{ __('Payrolls') }}</label>
                        <select class="form-control" name="status" id="status">
                            <option value="all" @selected($status === 'all')>{{ __('All') }}</option>
                            <option value="paid" @selected($status === 'paid')>{{ __('Paid') }}</option>
                            <option value="unpaid" @selected($status === 'unpaid')>{{ __('Not paid yet') }}</option>
                        </select>
                    </div>
                    <div class="form-group col-12 mb-0">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter"></i> {{ __('Show') }}</button>
                        <a href="{{ route('admin.payroll-hours-report.index', $query + ['export' => 'csv']) }}" class="btn btn-outline-success btn-sm"><i class="fas fa-file-csv"></i> {{ __('Download CSV') }}</a>
                    </div>
                </form>
            </div>
        </div>

        @if($lines->isEmpty())
        <div class="alert alert-info">{{ __('No hours were paid through payroll for this selection.') }}</div>
        @else
        <div class="row">
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h5>{{ __('By staff member') }}</h5></div>
                    <div class="card-block table-responsive">
                        <table class="table table-sm" id="hoursByStaff">
                            <thead><tr><th>{{ __('Staff member') }}</th><th class="text-right">{{ __('Hours') }}</th><th class="text-right">{{ __('field_amount') }}</th><th>{{ __('Rates typed') }}</th></tr></thead>
                            <tbody>
                                @foreach($byStaff as $r)
                                <tr><td>{{ $person($r['user']) }}</td><td class="text-right">{{ $qty($r['hours']) }}</td><td class="text-right">{{ $money($r['amount']) }}</td><td>{{ $r['typed'] ?: '—' }}</td></tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><th>{{ __('Total') }}</th><th class="text-right">{{ $qty($byStaff->sum('hours')) }}</th><th class="text-right">{{ $money($byStaff->sum('amount')) }}</th><th></th></tr></tfoot>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h5>{{ __('By course') }}</h5></div>
                    <div class="card-block table-responsive">
                        <table class="table table-sm" id="hoursByCourse">
                            <thead><tr><th>{{ __('Course') }}</th><th>{{ __('Programme') }}</th><th class="text-right">{{ __('Hours') }}</th><th class="text-right">{{ __('field_amount') }}</th></tr></thead>
                            <tbody>
                                @foreach($byCourse as $r)
                                <tr>
                                    <td>{{ $r['subject'] ? trim($r['subject']->code . ' ' . $r['subject']->title) : __('No particular course') }}</td>
                                    <td>{{ $r['program'] ? ($r['program']->shortcode ?: $r['program']->title) : '—' }}</td>
                                    <td class="text-right">{{ $qty($r['hours']) }}</td>
                                    <td class="text-right">{{ $money($r['amount']) }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h5>{{ __('Every line') }}</h5></div>
            <div class="card-block table-responsive">
                <table class="table table-sm table-striped" id="hoursLines" style="font-size: 13px;">
                    <thead>
                        <tr>
                            <th>{{ __('Month') }}</th><th>{{ __('Staff member') }}</th><th>{{ __('Activity') }}</th><th>{{ __('Course') }}</th><th>{{ __('Programme') }}</th>
                            <th class="text-right">{{ __('Quantity') }}</th><th class="text-right">{{ __('Rate') }}</th><th class="text-right">{{ __('field_amount') }}</th><th>{{ __('Rate from') }}</th><th>{{ __('Claim form') }}</th><th>{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($lines as $l)
                        <tr>
                            <td style="white-space: nowrap;">{{ \Carbon\Carbon::parse($l->payroll->salary_month)->format('M Y') }}</td>
                            <td>{{ $person($l->payroll->user) }}</td>
                            <td>{{ \App\Models\HourlyRate::activityLabel($l->activity) }}</td>
                            <td>{{ $l->subject ? trim($l->subject->code . ' ' . $l->subject->title) : '—' }}@if($l->note)<div class="text-muted" style="font-size: 11px;">{{ $l->note }}</div>@endif</td>
                            <td>{{ $l->program ? ($l->program->shortcode ?: $l->program->title) : '—' }}</td>
                            <td class="text-right">{{ $qty($l->quantity) }} {{ __(\App\Models\HourlyRate::UNITS[$l->unit()]['many']) }}</td>
                            <td class="text-right">{{ $money($l->rate) }}</td>
                            <td class="text-right">{{ $money($l->amount) }}</td>
                            <td>
                                {{ __($sources[$l->rate_source] ?? $l->rate_source) }}
                                @if($l->rate_source === 'typed' && $l->card_rate !== null && abs($l->card_rate - $l->rate) >= 0.005)
                                <div class="text-warning" style="font-size: 11px;">{{ __('card: :r', ['r' => $money($l->card_rate)]) }}</div>
                                @endif
                            </td>
                            <td>{{ $l->payroll->claim_reference ?: '—' }}</td>
                            <td>{!! $l->payroll->status == 1 ? '<span class="badge badge-success">'.e(__('Paid')).'</span>' : '<span class="badge badge-secondary">'.e(__('Not paid')).'</span>' !!}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif
    </div>
</div>

@endsection
