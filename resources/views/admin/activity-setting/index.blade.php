@extends('admin.layouts.master')
@section('title', $title)
@section('content')

<div class="main-body">
    <div class="page-wrapper">
        <div class="row">
            <div class="col-md-12 col-lg-9">
                <form class="needs-validation" novalidate action="{{ route('admin.activity-setting.update') }}" method="post">
                    @csrf
                    <div class="card">
                        <div class="card-header">
                            <h5>{{ $title }}</h5>
                            <span class="text-muted d-block mt-1" style="font-size:.85rem;">
                                {{ __('The round button on every staff, student and applicant page lists what needs the person now, with one button each. "Ask" answers questions from the person\'s own records only.') }}
                            </span>
                        </div>
                        <div class="card-block">
                            @unless($keySet)
                                <div class="alert alert-warning">{{ __('No AI key is set on the server (GEMINI_API_KEY), so "Ask" stays hidden whatever is chosen here. The list works without it.') }}</div>
                            @endunless

                            <div class="table-responsive">
                                <table class="table table-sm align-middle">
                                    <thead>
                                        <tr>
                                            <th>{{ __('Portal') }}</th>
                                            <th>{{ __('Ask is on') }}</th>
                                            <th style="width:11rem">{{ __('Questions per person per day') }}</th>
                                            <th class="text-end">{{ __('Asked today') }}</th>
                                            <th class="text-end">{{ __('Answered') }}</th>
                                            <th class="text-end">{{ __('People') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach(['staff' => __('Staff'), 'student' => __('Students'), 'applicant' => __('Applicants')] as $portal => $label)
                                            @php $u = $usage[$portal] ?? null; @endphp
                                            <tr>
                                                <td class="fw-bold">{{ $label }}</td>
                                                <td>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" value="1" name="ask_{{ $portal }}" id="ask_{{ $portal }}" {{ old('ask_'.$portal, $row->{'ask_'.$portal}) ? 'checked' : '' }}>
                                                        <label class="form-check-label" for="ask_{{ $portal }}">{{ __('On') }}</label>
                                                    </div>
                                                </td>
                                                <td>
                                                    <input type="number" class="form-control form-control-sm" name="limit_{{ $portal }}" min="1" max="500" required
                                                           value="{{ old('limit_'.$portal, $row->{'limit_'.$portal}) }}" aria-label="{{ __('Questions per person per day') }}: {{ $label }}">
                                                </td>
                                                <td class="text-end">{{ (int) optional($u)->asked }}</td>
                                                <td class="text-end">{{ (int) optional($u)->answered }}</td>
                                                <td class="text-end">{{ (int) optional($u)->people }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <p class="text-muted small mb-0">{{ __('Only the number of questions is kept, to apply the daily limit. What people ask and the answers stay in their own browser tab.') }}</p>
                        </div>
                        @can('activity-setting-edit')
                            <div class="card-footer">
                                <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> {{ __('btn_update') }}</button>
                            </div>
                        @endcan
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@endsection
