@props([
    'id',
    'name' => 'password',
    'label' => 'Password',
    'autocomplete' => 'current-password',
    'placeholder' => 'Enter password',
])

<div class="navbar-login-field">
    <label for="{{ $id }}">
        {{ $label }}
    </label>

    <div class="auth-password-input">
        <input
            id="{{ $id }}"
            type="password"
            name="{{ $name }}"
            autocomplete="{{ $autocomplete }}"
            placeholder="{{ $placeholder }}"
            {{ $attributes }}
        >

        <button
            type="button"
            class="auth-password-toggle"
            data-password-toggle="{{ $id }}"
            aria-controls="{{ $id }}"
            aria-label="Show password: {{ $label }}"
            aria-pressed="false"
            hidden
        >
            <svg
                data-password-show-icon
                width="20"
                height="20"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.75"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >
                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                <circle cx="12" cy="12" r="3"/>
            </svg>

            <svg
                data-password-hide-icon
                width="20"
                height="20"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.75"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
                hidden
            >
                <path d="m3 3 18 18"/>
                <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                <path d="M9.9 5.2A11 11 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3 3.8"/>
                <path d="M6.2 6.2C3.5 8.2 2 12 2 12s3.5 7 10 7a10 10 0 0 0 4.4-1"/>
            </svg>
        </button>
    </div>

    {{ $slot }}

    @error($name)
        <p class="auth-field-error" role="alert">
            {{ $message }}
        </p>
    @enderror
</div>