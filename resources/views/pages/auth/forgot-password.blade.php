@extends('layouts.app')

@section('title', 'Forgot Password | Elsewhere')

@section('content')
    <section class="auth-page">
        <div class="auth-page-container">

            <div class="auth-page-header">
                <h1>Forgot your password?</h1>

                <p class="auth-recovery-step">
                    Step 1 of 3
                </p>

                <p>
                    Enter the email address associated with your
                    Elsewhere account. We'll send you a one-time
                    recovery code to reset your password.
                </p>
            </div>

            <div class="auth-page-form">

                @if($errors->has('recovery'))
                    <div class="auth-page-notice" role="alert">
                        {{ $errors->first('recovery') }}
                    </div>
                @endif

                <form
                    class="navbar-login-form"
                    method="POST"
                    action="{{ route('password.email') }}"
                >
                    @csrf

                    <div class="navbar-login-field">
                        <label for="recovery-email">
                            Email address
                        </label>

                        <input
                            id="recovery-email"
                            type="email"
                            name="email"
                            value="{{ old('email', session('password_recovery_email', '')) }}"
                            autocomplete="email"
                            placeholder="you@example.com"
                            maxlength="254"
                            required
                        >

                        @error('email')
                            <p class="auth-field-error" role="alert">
                                {{ $message }}
                            </p>
                        @enderror
                    </div>

                    <button
                        type="submit"
                        class="navbar-login-submit"
                    >
                        Send recovery code
                    </button>
                </form>

                <div class="auth-page-footer">
                    <a href="{{ route('password.reset') }}">
                        Already have a recovery code?
                    </a>
                </div>

                <div class="auth-page-footer">
                    <a href="{{ route('login') }}">
                        Back to sign in
                    </a>
                </div>

            </div>

        </div>
    </section>
@endsection