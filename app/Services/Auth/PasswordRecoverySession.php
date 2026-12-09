<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

class PasswordRecoverySession
{
    private const SESSION_KEY = 'password_recovery_verified';

    private const MAX_DURATION_SECONDS = 600;

    public function __construct(
        private readonly SupabaseAuthService $authService
    ) {}

    public function start(
        Request $request,
        string $email,
        string $accessToken,
        int $tokenExpiresAt
    ): void {
        $this->discard($request);

        $expiresAt = min(
            now()->timestamp + self::MAX_DURATION_SECONDS,
            $tokenExpiresAt
        );

        try {
            if ($expiresAt <= now()->timestamp) {
                throw new RuntimeException(
                    'password_recovery_session_expired'
                );
            }

            $request->session()->put(
                self::SESSION_KEY,
                [
                    'email' => strtolower(trim($email)),
                    'access_token' => Crypt::encryptString(
                        $accessToken
                    ),
                    'expires_at' => $expiresAt,
                ]
            );
        } catch (Throwable $exception) {
            $this->revokeAccessToken($accessToken);

            SensitiveExceptionReporter::report(
                'password_recovery_session_creation',
                $exception
            );

            throw new RuntimeException(
                'password_recovery_session_creation_failed'
            );
        }
    }

    public function get(Request $request): ?array
    {
        $session = $request->session()->get(
            self::SESSION_KEY
        );

        if (! is_array($session)) {
            $request->session()->forget(
                self::SESSION_KEY
            );

            return null;
        }

        $email = $session['email'] ?? null;
        $encryptedToken = $session['access_token'] ?? null;
        $expiresAt = $session['expires_at'] ?? null;

        if (
            ! is_string($email)
            || $email === ''
            || ! is_string($encryptedToken)
            || $encryptedToken === ''
            || ! is_int($expiresAt)
            || $expiresAt <= now()->timestamp
        ) {
            $this->discard($request);

            return null;
        }

        try {
            $accessToken = Crypt::decryptString(
                $encryptedToken
            );
        } catch (Throwable $exception) {
            $request->session()->forget(
                self::SESSION_KEY
            );

            SensitiveExceptionReporter::report(
                'password_recovery_session_decryption',
                $exception
            );

            return null;
        }

        if ($accessToken === '') {
            $this->discard($request);

            return null;
        }

        return [
            'email' => $email,
            'access_token' => $accessToken,
            'expires_at' => $expiresAt,
        ];
    }

    public function discard(Request $request): void
    {
        $session = $request->session()->pull(
            self::SESSION_KEY
        );

        if (! is_array($session)) {
            return;
        }

        $encryptedToken = $session['access_token'] ?? null;

        if (
            ! is_string($encryptedToken)
            || $encryptedToken === ''
        ) {
            return;
        }

        try {
            $accessToken = Crypt::decryptString(
                $encryptedToken
            );
        } catch (Throwable $exception) {
            SensitiveExceptionReporter::report(
                'password_recovery_session_decryption',
                $exception
            );

            return;
        }

        $this->revokeAccessToken($accessToken);
    }

    private function revokeAccessToken(
        string $accessToken
    ): void {
        if ($accessToken === '') {
            return;
        }

        try {
            $this->authService->signOut(
                $accessToken
            );
        } catch (Throwable $exception) {
            SensitiveExceptionReporter::report(
                'password_recovery_session_cleanup',
                $exception
            );
        }
    }
}
