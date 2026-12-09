@extends('layouts.app')

@section('title', 'Verify Recovery Code | Elsewhere')

@section('content')
    <section class="auth-page">
        <div class="auth-page-container">

            <div class="auth-page-header">
                <h1>Verify recovery code</h1>

                <p class="auth-recovery-step">
                    Step 2 of 3
                </p>

                <p>
                    Enter the recovery code sent to your email address.
                    Once verified, you can choose a new password.
                </p>
            </div>

            <div class="auth-page-form">

                @if(session('recovery_sent'))
                    <div class="auth-page-notice" role="status">
                        {{ session('recovery_sent') }}
                    </div>
                @endif

                @if($errors->has('recovery'))
                    <div class="auth-page-notice" role="alert">
                        {{ $errors->first('recovery') }}
                    </div>
                @elseif($errors->any())
                    <div class="auth-page-notice" role="alert">
                        Please check the information below
                        and try again.
                    </div>
                @endif

                <form
                    class="navbar-login-form"
                    method="POST"
                    action="{{ route('password.verify') }}"
                >
                    @csrf

                    <div class="navbar-login-field">
                        <label for="reset-email">
                            Email address
                        </label>

                        <input
                            id="reset-email"
                            type="email"
                            name="email"
                            value="{{ old('email', $recoveryEmail) }}"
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

                    <div class="navbar-login-field">
                        <label for="recovery-code">
                            Recovery code
                        </label>

                        <input
                            id="recovery-code"
                            type="text"
                            name="recovery_code"
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            pattern="[0-9]{8}"
                            minlength="8"
                            maxlength="8"
                            spellcheck="false"
                            aria-describedby="recovery-code-help"
                            placeholder="Enter recovery code"
                            required
                        >

                        <p
                            id="recovery-code-help"
                            class="auth-field-help"
                        >
                            Enter the 8-digit code from your recovery email.
                        </p>

                        @error('recovery_code')
                            <p class="auth-field-error" role="alert">
                                {{ $message }}
                            </p>
                        @enderror
                    </div>

                    <button
                        type="submit"
                        class="navbar-login-submit"
                    >
                        Verify recovery code
                    </button>
                </form>

                <div class="auth-page-footer">
                    <a href="{{ route('password.request') }}">
                        Request another recovery code
                    </a>
                </div>

                <form
                    class="auth-page-footer"
                    method="POST"
                    action="{{ route('password.cancel') }}"
                >
                    @csrf

                    <button
                        type="submit"
                        class="auth-recovery-cancel"
                    >
                        Cancel and return to sign in
                    </button>
                </form>

            </div>

        </div>
    </section>
@endsection