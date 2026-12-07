@extends('auth.layouts.student-master')
@section('title', __('Choose your password'))
@section('content')
<div class="student-login-wrapper first-password-page">
    <div class="container-fluid">
        <div class="row min-vh-100 justify-content-center">
            <div class="col-lg-6 login-form-panel">
                <div class="form-container">
                    <div class="login-header">
                        <div class="icon-wrapper mb-4">
                            <i class="fas fa-key"></i>
                        </div>
                        <h2 class="login-title">{{ __('Welcome, :name', ['name' => $student->first_name]) }}</h2>
                        <p class="login-subtitle">{{ __('You signed in with the temporary password on your slip. Choose your own password now; the slip stops working once you do.') }}</p>
                    </div>

                    <form method="POST" action="{{ route('student.first-password.store') }}" class="login-form first-password-form">
                        @csrf

                        <div class="form-group-custom">
                            <label class="form-label"><i class="fas fa-id-card"></i> {{ __('Your matricule') }}</label>
                            <input type="text" class="form-control-custom" value="{{ $student->student_id }}" readonly autocomplete="username">
                        </div>

                        <div class="form-group-custom">
                            <label for="password" class="form-label"><i class="fas fa-lock"></i> {{ __('New password') }}</label>
                            <input id="password" type="password" name="password" class="form-control-custom @error('password') is-invalid @enderror" required minlength="8" autocomplete="new-password" placeholder="{{ __('At least 8 characters') }}" autofocus>
                            @error('password')
                                <span class="invalid-feedback-custom" role="alert"><i class="fas fa-exclamation-circle"></i> <strong>{{ $message }}</strong></span>
                            @enderror
                        </div>

                        <div class="form-group-custom">
                            <label for="password_confirmation" class="form-label"><i class="fas fa-lock"></i> {{ __('Type it again') }}</label>
                            <input id="password_confirmation" type="password" name="password_confirmation" class="form-control-custom" required minlength="8" autocomplete="new-password">
                        </div>

                        @if(empty($student->email))
                        <div class="form-group-custom">
                            <label for="email" class="form-label"><i class="fas fa-envelope"></i> {{ __('Your email address (optional)') }}</label>
                            <input id="email" type="email" name="email" value="{{ old('email') }}" class="form-control-custom @error('email') is-invalid @enderror" autocomplete="email" placeholder="{{ __('e.g. name@gmail.com') }}">
                            <small class="text-muted d-block mt-1">{{ __('With an email you can reset a forgotten password yourself and sign in with it as well as your matricule. Without one, ask the Registry.') }}</small>
                            @error('email')
                                <span class="invalid-feedback-custom" role="alert"><i class="fas fa-exclamation-circle"></i> <strong>{{ $message }}</strong></span>
                            @enderror
                        </div>
                        @endif

                        <button type="submit" class="btn-login">
                            <span>{{ __('Save my password') }}</span>
                            <i class="fas fa-arrow-right"></i>
                        </button>
                    </form>

                    <form method="POST" action="{{ route('student.logout') }}" class="text-center mt-3">
                        @csrf
                        <button type="submit" class="btn btn-link">{{ __('Not you? Sign out') }}</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
