@php
    $message = session('app_launch_message');
    $type = session('app_launch_type') === 'success'
        ? 'success'
        : 'info';
@endphp

@if($message)
    <div
        class="app-toast app-toast--{{ $type }}"
        data-app-toast
        role="status"
        aria-live="polite"
        aria-atomic="true"
    >
        <div class="app-toast__content">
            <span class="app-toast__indicator" aria-hidden="true">
                @if($type === 'success')
                    &#10003;
                @else
                    i
                @endif
            </span>

            <div class="app-toast__message">
                {{ $message }}
            </div>
        </div>

        <button
            type="button"
            class="app-toast__close"
            data-app-toast-close
            aria-label="Dismiss notification"
        >
            &times;
        </button>
    </div>

    <script>
        (() => {
            const toast = document.querySelector('[data-app-toast]');

            if (!toast) return;

            let dismissed = false;

            const dismiss = () => {
                if (dismissed) return;

                dismissed = true;
                toast.classList.add('app-toast--leaving');

                window.setTimeout(() => {
                    toast.remove();
                }, 200);
            };

            toast.querySelector('[data-app-toast-close]')
                ?.addEventListener('click', dismiss);

            window.setTimeout(dismiss, 5000);
        })();
    </script>
@endif
