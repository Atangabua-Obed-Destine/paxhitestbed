@extends('student.layouts.master')
@section('title', $title)
@section('content')

<!-- Start Content-->
<div class="main-body">
    <div class="page-wrapper">
        <!-- [ Main Content ] start -->
        <div class="row">
            <!-- [ Card ] start -->
            <div class="col-sm-12">
                @include('partials.whatsapp-consent', ['person' => $row, 'action' => route('student.profile.whatsapp'), 'always' => true])
                <div class="card">
                    <div class="card-header">
                        <h5>{{ $title }}</h5>
                    </div>
                    <div class="card-body">
                        <ul class="nav nav-pills mb-3" id="pills-tab" role="tablist">
                            <li class="nav-item">
                                <a class="nav-link active" id="pills-info-tab" data-bs-toggle="pill" href="#pills-info" role="tab" aria-controls="pills-info" aria-selected="true">{{ __('tab_profile_info') }}</a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="pills-account-tab" data-bs-toggle="pill" href="#pills-account" role="tab" aria-controls="pills-account" aria-selected="false">{{ __('tab_account_update') }}</a>
                            </li>
                        </ul>
                        @php
                            // Guarded, for the reason the sidebar gives about
                            // panel(): a function declared in a view is declared
                            // globally, so rendering this page a second time in
                            // one process — a job, a test, or the view included
                            // twice — fataled with "Cannot redeclare field()".
                            //
                            // Sixteen other views still declare this same
                            // function unguarded; they are outside this change.
                            if (!function_exists('field')) {
                                function field($slug){
                                    return \App\Models\Field::field($slug);
                                }
                            }
                        @endphp
                        <div class="tab-content" id="pills-tabContent">
                            <div class="tab-pane fade show active" id="pills-info" role="tabpanel" aria-labelledby="pills-info-tab">
                                @include('student.profile.show')
                            </div>
                            <div class="tab-pane fade" id="pills-account" role="tabpanel" aria-labelledby="pills-account-tab">
                                @include('student.profile.account')
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <!-- [ Card ] end -->
        </div>
        <!-- [ Main Content ] end -->
    </div>
</div>
<!-- End Content-->

@endsection