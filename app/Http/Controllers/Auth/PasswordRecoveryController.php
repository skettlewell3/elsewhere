<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\PasswordRecoveryException;
use App\Http\Controllers\Controller;
use App\Services\Auth\PasswordRecoveryRateLimiter;
use App\Services\Auth\PasswordRecoverySession;
use App\Services\Auth\SensitiveExceptionReporter;
use App\Services\Auth\SupabaseAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

class PasswordRecoveryController extends Controller
{
    public function __construct(
        private readonly SupabaseAuthService $authService,
        private readonly PasswordRecoveryRateLimiter $limiter,
        private readonly PasswordRecoverySession $recoverySession
    ) {}

    public function requestForm(): Response|RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        return response()->view(
            'pages.auth.forgot-password'
        )->withHeaders($this->securityHeaders());
    }

    public function requestReset(Request $request): RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
        ]);

        $email = strtolower(trim($validated['email']));

        if ($this->limiter->requestIsLimited($email)) {
            return redirect()
                ->route('password.request')
                ->withInput(['email' => $email])
                ->withErrors([
                    'recovery' => $this->retryMessage(
                        'Too many recovery requests.',
                        $this->limiter->requestRetryAfter($email)
                    ),
                ]);
        }

        $this->limiter->recordRequest($email);

        try {
            $this->authService->requestPasswordReset(
                $email,
                route('password.reset')
            );
        } catch (PasswordRecoveryException $exception) {
            $message = match ($exception->reason) {
                PasswordRecoveryException::RATE_LIMITED => 'Recovery emails are temporarily rate limited. Please wait before requesting another code.',

                default => 'Password recovery is temporarily unavailable. Please try again later.',
            };

            $this->reportUnexpectedFailure(
                'password_recovery_request',
                $exception
            );

            return redirect()
                ->route('password.request')
                ->withInput(['email' => $email])
                ->withErrors([
                    'recovery' => $message,
                ]);
        }

        $this->recoverySession->discard($request);

        $request->session()->put(
            'password_recovery_email',
            $email
        );

        return redirect()
            ->route('password.reset')
            ->with(
                'recovery_sent',
                'If an account exists for that email address, a recovery code has been sent.'
            );
    }

    public function resetForm(
        Request $request
    ): Response|RedirectResponse {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        if ($this->recoverySession->get($request) !== null) {
            return redirect()->route('password.new');
        }

        return response()->view('pages.auth.reset-password', [
            'recoveryEmail' => $request->session()->get(
                'password_recovery_email',
                ''
            ),
        ])->withHeaders($this->securityHeaders());
    }

    public function verifyCode(Request $request): RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        if ($this->recoverySession->get($request) !== null) {
            return redirect()->route('password.new');
        }

        $validated = $request->validate([
            'email' => [
                'required',
                'email',
                'max:254',
            ],
            'recovery_code' => [
                'required',
                'string',
                'regex:/\A[0-9]{8}\z/D',
            ],
        ]);

        $email = strtolower(trim($validated['email']));

        if ($this->limiter->verificationIsLimited($email)) {
            return redirect()
                ->route('password.reset')
                ->withInput(['email' => $email])
                ->withErrors([
                    'recovery' => $this->retryMessage(
                        'Too many recovery attempts.',
                        $this->limiter->verificationRetryAfter($email)
                    ),
                ]);
        }

        $this->limiter->recordVerification($email);

        try {
            $verified = $this->authService->verifyRecoveryCode(
                $email,
                $validated['recovery_code']
            );
        } catch (PasswordRecoveryException $exception) {
            $message = match ($exception->reason) {
                PasswordRecoveryException::INVALID_CODE => 'Your recovery code is incorrect, has expired or has already been used.',

                PasswordRecoveryException::RATE_LIMITED => 'Recovery verification is temporarily rate limited. Please wait before trying again.',

                default => 'We could not verify your recovery code at this time. Please try again later.',
            };

            $this->reportUnexpectedFailure(
                'password_recovery_verification',
                $exception
            );

            return redirect()
                ->route('password.reset')
                ->withInput(['email' => $email])
                ->withErrors([
                    'recovery' => $message,
                ]);
        }

        try {
            $this->recoverySession->start(
                $request,
                $email,
                $verified['access_token'],
                $verified['expires_at']
            );

            $request->session()->regenerate(true);
        } catch (RuntimeException $exception) {
            $this->recoverySession->discard($request);

            SensitiveExceptionReporter::report(
                'password_recovery_verification_completion',
                $exception
            );

            return redirect()
                ->route('password.request')
                ->withInput(['email' => $email])
                ->withErrors([
                    'recovery' => 'Your recovery code was verified, but we could not start a recovery session. Please request a new code.',
                ]);
        }

        $request->session()->put(
            'password_recovery_email',
            $email
        );

        $this->limiter->clearVerifications($email);

        return redirect()
            ->route('password.new')
            ->with(
                'recovery_verified',
                'Recovery code verified. You can now choose a new password.'
            );
    }

    public function newPasswordForm(
        Request $request
    ): Response|RedirectResponse {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        $verified = $this->recoverySession->get($request);

        if ($verified === null) {
            return $this->expiredRecoveryResponse();
        }

        return response()->view('pages.auth.new-password', [
            'recoveryEmail' => $verified['email'],
        ])->withHeaders($this->securityHeaders());
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('directory');
        }

        $verified = $this->recoverySession->get($request);

        if ($verified === null) {
            return $this->expiredRecoveryResponse();
        }

        $validated = $request->validate([
            'password' => [
                'required',
                'string',
                'min:8',
                'max:128',
                'confirmed',
            ],
        ]);

        try {
            $this->authService->updatePassword(
                $verified['access_token'],
                $validated['password']
            );
        } catch (PasswordRecoveryException $exception) {
            if (
                $exception->reason
                === PasswordRecoveryException::SESSION_EXPIRED
            ) {
                $this->recoverySession->discard($request);

                return $this->expiredRecoveryResponse();
            }

            $message = match ($exception->reason) {
                PasswordRecoveryException::SAME_PASSWORD => 'Your new password must be different from your current password.',

                PasswordRecoveryException::WEAK_PASSWORD => 'Your chosen password does not meet the security requirements. Please choose a stronger password.',

                PasswordRecoveryException::RATE_LIMITED => 'Password updates are temporarily rate limited. Please wait before trying again.',

                default => 'We could not confirm that your password was updated. Please try signing in with your new password before attempting another reset.',
            };

            $this->reportUnexpectedFailure(
                'password_recovery_password_update',
                $exception
            );

            return redirect()
                ->route('password.new')
                ->withErrors([
                    'password' => $message,
                ]);
        }

        $this->recoverySession->discard($request);

        $request->session()->forget(
            'password_recovery_email'
        );

        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with(
                'password_reset_success',
                'Your password has been updated. You can now sign in.'
            );
    }

    public function cancelRecovery(
        Request $request
    ): RedirectResponse {
        $this->recoverySession->discard($request);

        $request->session()->forget(
            'password_recovery_email'
        );

        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function expiredRecoveryResponse(): RedirectResponse
    {
        return redirect()
            ->route('password.request')
            ->withErrors([
                'recovery' => 'Your recovery verification is missing or has expired. Please request a new recovery code.',
            ]);
    }

    private function securityHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ];
    }

    private function retryMessage(
        string $message,
        int $seconds
    ): string {
        $seconds = max(1, $seconds);

        if ($seconds < 60) {
            $duration = $seconds === 1
                ? '1 second'
                : $seconds.' seconds';
        } else {
            $minutes = (int) ceil($seconds / 60);

            $duration = $minutes === 1
                ? '1 minute'
                : $minutes.' minutes';
        }

        return $message
            .' Please try again in approximately '
            .$duration.'.';
    }

    private function reportUnexpectedFailure(
        string $operation,
        PasswordRecoveryException $exception
    ): void {
        if (in_array($exception->reason, [
            PasswordRecoveryException::UNAVAILABLE,
            PasswordRecoveryException::UNEXPECTED,
        ], true)) {
            SensitiveExceptionReporter::report(
                $operation,
                $exception
            );
        }
    }
}
