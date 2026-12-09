<?php

namespace App\Services\Auth;

use App\Exceptions\PasswordRecoveryException;
use App\Exceptions\SupabaseLoginException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SupabaseAuthService
{
    public function signIn(string $email, string $password): array
    {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
            ])
                ->timeout(10)
                ->post(
                    "{$url}/auth/v1/token?grant_type=password",
                    [
                        'email' => $email,
                        'password' => $password,
                    ]
                );
        } catch (ConnectionException) {
            throw new SupabaseLoginException('unavailable');
        }

        if ($response->failed()) {
            $errorCode = $response->json('error_code')
                ?? $response->json('code');

            if (
                $errorCode === 'invalid_credentials' ||
                (
                    $response->status() === 400 &&
                    $errorCode === null
                )
            ) {
                throw new SupabaseLoginException(
                    'invalid_credentials'
                );
            }

            if ($errorCode === 'email_not_confirmed') {
                throw new SupabaseLoginException(
                    'email_not_confirmed'
                );
            }

            if ($response->status() === 429) {
                throw new SupabaseLoginException(
                    'rate_limited'
                );
            }

            if ($response->serverError()) {
                throw new SupabaseLoginException(
                    'unavailable'
                );
            }

            throw new SupabaseLoginException('unexpected');
        }

        $result = $response->json();

        if (
            ! is_array($result) ||
            empty($result['user']['id']) ||
            empty($result['access_token']) ||
            empty($result['refresh_token']) ||
            ! isset($result['expires_at'])
        ) {
            throw new SupabaseLoginException('unexpected');
        }

        return $result;
    }

    /**
     * Submit a signup request exactly once.
     *
     * An accepted HTTP response is not independent proof
     * that the identity exists in auth.users.
     *
     * Possible outcomes:
     * - response_received
     * - rejected
     * - uncertain
     *
     * The caller must verify any proposed identity
     * before finalising registration.
     */
    public function signUp(
        string $email,
        string $password,
        string $firstName,
        string $lastName,
        string $reservationToken
    ): array {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
            ])
                ->acceptJson()
                ->timeout(15)
                ->post(
                    "{$url}/auth/v1/signup",
                    [
                        'email' => $email,
                        'password' => $password,
                        'data' => [
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'signup_reservation_token' => $reservationToken,
                        ],
                    ]
                );
        } catch (ConnectionException) {
            return [
                'outcome' => 'uncertain',
                'auth_id' => null,
                'error_code' => 'connection_failure',
            ];
        }

        if ($response->failed()) {
            $errorCode = $response->json('error_code')
                ?? $response->json('code');

            if (
                $response->status() === 408 ||
                $response->status() === 429 ||
                $response->serverError()
            ) {
                return [
                    'outcome' => 'uncertain',
                    'auth_id' => null,
                    'error_code' => 'supabase_unavailable',
                ];
            }

            return [
                'outcome' => 'rejected',
                'auth_id' => null,
                'error_code' => is_string($errorCode)
                    ? $errorCode
                    : 'signup_rejected',
            ];
        }

        $result = $response->json();

        if (! is_array($result)) {
            return [
                'outcome' => 'uncertain',
                'auth_id' => null,
                'error_code' => 'invalid_supabase_response',
            ];
        }

        $user = $result['user'] ?? $result;

        if (! is_array($user)) {
            return [
                'outcome' => 'uncertain',
                'auth_id' => null,
                'error_code' => 'invalid_user_response',
            ];
        }

        $authId = $user['id'] ?? null;

        if (! is_string($authId) || $authId === '') {
            return [
                'outcome' => 'uncertain',
                'auth_id' => null,
                'error_code' => 'missing_auth_id',
            ];
        }

        if (
            array_key_exists('identities', $user) &&
            is_array($user['identities']) &&
            count($user['identities']) === 0
        ) {
            return [
                'outcome' => 'rejected',
                'auth_id' => null,
                'error_code' => 'signup_not_created',
            ];
        }

        return [
            'outcome' => 'response_received',
            'auth_id' => strtolower($authId),
            'error_code' => null,
        ];
    }

    public function signOut(string $accessToken): void
    {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
                'Authorization' => 'Bearer '.$accessToken,
            ])
                ->timeout(10)
                ->post(
                    "{$url}/auth/v1/logout?scope=local"
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'supabase_logout_unavailable'
            );
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'supabase_logout_failed (HTTP '
                .$response->status().')'
            );
        }
    }

    public function refreshSession(string $refreshToken): array
    {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
            ])
                ->timeout(10)
                ->post(
                    "{$url}/auth/v1/token?grant_type=refresh_token",
                    [
                        'refresh_token' => $refreshToken,
                    ]
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'supabase_refresh_unavailable'
            );
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'supabase_refresh_failed (HTTP '
                .$response->status().')'
            );
        }

        $result = $response->json();

        if (! is_array($result)) {
            throw new RuntimeException(
                'supabase_refresh_invalid_response'
            );
        }

        return $result;
    }

    /**
     * Ask Supabase to email a recovery code.
     *
     * The redirect URL is explicitly supplied by Elsewhere,
     * so local development does not depend on the deployed
     * Elsewhere domain.
     */
    public function requestPasswordReset(
        string $email,
        string $redirectUrl
    ): void {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
            ])
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(15)
                ->post(
                    "{$url}/auth/v1/recover?redirect_to="
                        .rawurlencode($redirectUrl),
                    [
                        'email' => $email,
                    ]
                );
        } catch (ConnectionException) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNAVAILABLE
            );
        }

        if ($response->successful()) {
            return;
        }

        if ($response->status() === 429) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::RATE_LIMITED
            );
        }

        if (
            $response->serverError()
            || $response->status() === 408
        ) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNAVAILABLE
            );
        }

        throw new PasswordRecoveryException(
            PasswordRecoveryException::UNEXPECTED
        );
    }

    /**
     * Exchange a one-time email recovery code for a
     * temporary Supabase recovery session.
     *
     * This does not create a Laravel login session.
     */
    public function verifyRecoveryCode(
        string $email,
        string $recoveryCode
    ): array {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
            ])
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->post(
                    "{$url}/auth/v1/verify",
                    [
                        'email' => $email,
                        'token' => $recoveryCode,
                        'type' => 'recovery',
                    ]
                );
        } catch (ConnectionException) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNAVAILABLE
            );
        }

        if (! $response->successful()) {
            $errorCode = $response->json('error_code')
                ?? $response->json('code');

            $reason = match (true) {
                $response->status() === 429 => PasswordRecoveryException::RATE_LIMITED,

                $response->serverError(),
                $response->status() === 408 => PasswordRecoveryException::UNAVAILABLE,

                $errorCode === 'otp_expired' => PasswordRecoveryException::INVALID_CODE,

                default => PasswordRecoveryException::UNEXPECTED,
            };

            throw new PasswordRecoveryException($reason);
        }

        $accessToken = $response->json('access_token');
        $expiresAt = $response->json('expires_at');

        if (
            ! is_string($accessToken)
            || $accessToken === ''
        ) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNEXPECTED
            );
        }

        if (
            ! is_int($expiresAt)
            || $expiresAt <= now()->timestamp
        ) {
            try {
                $this->signOut($accessToken);
            } catch (\Throwable $exception) {
                SensitiveExceptionReporter::report(
                    'password_recovery_session_cleanup',
                    $exception
                );
            }

            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNEXPECTED
            );
        }

        return [
            'access_token' => $accessToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Update the password using the access token
     * returned by successful recovery verification.
     *
     * Never use a service-role key to change a password.
     */
    public function updatePassword(
        string $accessToken,
        string $password
    ): void {
        $url = rtrim(config('services.supabase.url'), '/');
        $key = config('services.supabase.publishable_key');

        try {
            $response = Http::withHeaders([
                'apikey' => $key,
                'Authorization' => 'Bearer '.$accessToken,
            ])
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->put(
                    "{$url}/auth/v1/user",
                    [
                        'password' => $password,
                    ]
                );
        } catch (ConnectionException) {
            throw new PasswordRecoveryException(
                PasswordRecoveryException::UNAVAILABLE
            );
        }

        if ($response->successful()) {
            return;
        }

        $errorCode = $response->json('error_code')
            ?? $response->json('code');

        $reason = match (true) {
            $response->status() === 429 => PasswordRecoveryException::RATE_LIMITED,

            $response->serverError(),
            $response->status() === 408 => PasswordRecoveryException::UNAVAILABLE,

            $response->status() === 401,
            in_array($errorCode, [
                'session_expired',
                'session_not_found',
                'bad_jwt',
            ], true) => PasswordRecoveryException::SESSION_EXPIRED,

            $errorCode === 'same_password' => PasswordRecoveryException::SAME_PASSWORD,

            $errorCode === 'weak_password' => PasswordRecoveryException::WEAK_PASSWORD,

            default => PasswordRecoveryException::UNEXPECTED,
        };

        throw new PasswordRecoveryException($reason);
    }
}
