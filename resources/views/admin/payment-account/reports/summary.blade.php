@extends('admin.layouts.master')
@section('title', $title)
@section('content')

@php $cur = $setting->currency_symbol; @endphp

<!-- Start Content-->
<div class="main-body">
    <div class="page-wrapper">
        <!-- [ Main Content ] start -->
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $title }}</h5>
                    </div>
                    <div class="card-block">

                        <form method="GET" action="{{ route($route.'.summary') }}">
                            <div class="row">
                                <div class="form-group col-md-3">
                                    <label for="date_from">{{ __('field_date_from') }}</label>
                                    <input type="date" class="form-control" name="date_from" id="date_from" value="{{ $date_from }}">
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="date_to">{{ __('field_date_to') }}</label>
                                    <input type="date" class="form-control" name="date_to" id="date_to" value="{{ $date_to }}">
                                </div>
                                <div class="form-group col-md-2 d-flex align-items-end">
                                    <button type="submit" class="btn btn-primary btn-block">
                                        <i class="fas fa-filter"></i> {{ __('btn_filter') }}
                                    </button>
                                </div>
                            </div>
                        </form>

                        <div class="table-responsive">
                            <table class="table table-bordered table-hover">
                                <thead>
                                    <tr>
                                        <th>{{ __('field_payment_account') }}</th>
                                        <th class="text-right">{{ __('transactions') }}</th>
                                        <th class="text-right">{{ __('money_in') }}</th>
                                        <th class="text-right">{{ __('money_out') }}</th>
                                        <th class="text-right">{{ __('net_flow') }}</th>
                                        <th class="text-right">{{ __('Balance today') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($accounts_summary as $row)
                                    <tr>
                                        <td>
                                            @can('payment-account-book')
                                            <a href="{{ route('admin.payment-account.account-book', ['id' => $row['account']->id, 'date_from' => $date_from, 'date_to' => $date_to]) }}">{{ $row['account']->title }}</a>
                                            @else
                                            {{ $row['account']->title }}
                                            @endcan
                                        </td>
                                        <td class="text-right">{{ $row['transaction_count'] }}</td>
                                        <td class="text-right text-success">{!! $cur !!}{{ format_amount($row['credit']) }}</td>
                                        <td class="text-right text-danger">{!! $cur !!}{{ format_amount($row['debit']) }}</td>
                                        <td class="text-right">{!! $cur !!}{{ format_amount($row['net_flow']) }}</td>
                                        <td class="text-right"><strong>{!! $cur !!}{{ format_amount($row['current_balance']) }}</strong></td>
                                    </tr>
                                    @empty
                                    <tr>
                                        <td colspan="6" class="text-center">{{ __('No payment accounts have been set up yet.') }}</td>
                                    </tr>
                                    @endforelse
                                </tbody>
                                @if($accounts_summary->isNotEmpty())
                                <tfoot>
                                    <tr>
                                        <th>{{ __('Total') }}</th>
                                        <th class="text-right">{{ $grand_total['transaction_count'] }}</th>
                                        <th class="text-right">{!! $cur !!}{{ format_amount($grand_total['credit']) }}</th>
                                        <th class="text-right">{!! $cur !!}{{ format_amount($grand_total['debit']) }}</th>
                                        <th class="text-right">{!! $cur !!}{{ format_amount($grand_total['net_flow']) }}</th>
                                        <th class="text-right">{!! $cur !!}{{ format_amount($grand_total['current_balance']) }}</th>
                                    </tr>
                                </tfoot>
                                @endif
                            </table>
                        </div>

                    </div>
                </div>
            </div>
        </div>
        <!-- [ Main Content ] end -->
    </div>
</div>
<!-- End Content-->

@endsection
