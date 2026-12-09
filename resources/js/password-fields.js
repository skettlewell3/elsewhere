export function initialisePasswordVisibility() {
    document
        .querySelectorAll('[data-password-toggle]')
        .forEach((button) => {
            const input = document.getElementById(
                button.dataset.passwordToggle
            );

            if (!(input instanceof HTMLInputElement)) {
                return;
            }

            function setVisibility(visible) {
                input.type = visible
                    ? 'text'
                    : 'password';

                button.setAttribute(
                    'aria-pressed',
                    String(visible)
                );

                button.dataset.passwordVisible =
                    String(visible);

                button.querySelector(
                    '[data-password-show-icon]'
                )?.toggleAttribute('hidden', visible);

                button.querySelector(
                    '[data-password-hide-icon]'
                )?.toggleAttribute('hidden', !visible);
            }

            setVisibility(false);

            button.hidden = false;

            button.addEventListener('click', () => {
                setVisibility(
                    input.type === 'password'
                );
            });

            window.addEventListener('pageshow', () => {
                setVisibility(false);
            });
        });
}

export function initialisePasswordConfirmation() {
    document
        .querySelectorAll('[data-password-confirmation]')
        .forEach((form) => {
            const password = form.querySelector(
                '[name="password"]'
            );

            const confirmation = form.querySelector(
                '[name="password_confirmation"]'
            );

            const feedback = form.querySelector(
                '[data-password-match-feedback]'
            );

            if (
                !password ||
                !confirmation ||
                !feedback
            ) {
                return;
            }

            function updateFeedback() {
                if (
                    password.value === '' ||
                    confirmation.value === ''
                ) {
                    feedback.hidden = true;

                    feedback.textContent = '';

                    delete feedback.dataset.passwordMatch;

                    return;
                }

                const matches =
                    password.value === confirmation.value;

                feedback.hidden = false;

                feedback.dataset.passwordMatch = matches
                    ? 'match'
                    : 'mismatch';

                feedback.textContent = matches
                    ? 'Passwords match.'
                    : 'Passwords do not match.';
            }

            password.addEventListener(
                'input',
                updateFeedback
            );

            confirmation.addEventListener(
                'input',
                updateFeedback
            );

            window.addEventListener(
                'pageshow',
                updateFeedback
            );

            updateFeedback();
        });
}
