@extends('layouts.app')

@section('title', 'Choose New Password | Elsewhere')

@section('content')
    <section class="auth-page">
        <div class="auth-page-container">

            <div class="auth-page-header">
                <h1>Choose a new password</h1>

                <p class="auth-recovery-step">
                    Step 3 of 3
                </p>

                <p>
                    Choose a new password for your Elsewhere
                    account and its connected applications.
                </p>
            </div>

            <div class="auth-page-form">

                <div class="auth-page-notice" role="status">
                    Recovery code verified.

                    <p class="auth-recovery-email">
                        {{ $recoveryEmail }}
                    </p>
                </div>

                @if($errors->has('recovery'))
                    <div class="auth-page-notice" role="alert">
                        {{ $errors->first('recovery') }}
                    </div>
                @endif

                <form
                    class="navbar-login-form"
                    method="POST"
                    action="{{ route('password.update') }}"
                    data-password-confirmation
                >
                    @csrf

                    <x-auth.password-field
                        id="new-password"
                        name="password"
                        label="New password"
                        autocomplete="new-password"
                        placeholder="Enter new password"
                        minlength="8"
                        maxlength="128"
                        aria-describedby="new-password-help"
                        required
                    >
                        <p
                            id="new-password-help"
                            class="auth-field-help"
                        >
                            Minimum 8 characters. Maximum 128 characters.
                            Must be different from your current password.
                        </p>
                    </x-auth.password-field>

                    <x-auth.password-field
                        id="new-password-confirmation"
                        name="password_confirmation"
                        label="Confirm new password"
                        autocomplete="new-password"
                        placeholder="Confirm new password"
                        minlength="8"
                        maxlength="128"
                        aria-describedby="password-match-feedback"
                        required
                    />

                    <p
                        id="password-match-feedback"
                        class="auth-password-match"
                        data-password-match-feedback
                        aria-live="polite"
                        hidden
                    ></p>

                    <button
                        type="submit"
                        class="navbar-login-submit"
                    >
                        Reset password
                    </button>
                </form>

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
                        Cancel recovery
                    </button>
                </form>

            </div>

        </div>
    </section>
@endsection