<?php

namespace Tests\Feature\Auth;

use App\Exceptions\PasswordRecoveryException;
use App\Services\Auth\SupabaseAuthService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SupabaseAuthExceptionSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.supabase.url' => 'https://supabase.example.test',
            'services.supabase.publishable_key' => 'synthetic-publishable-key',
        ]);

        Http::preventStrayRequests();
    }

    public function test_logout_failure_does_not_expose_response_body(): void
    {
        Http::fake([
            '*' => Http::response([
                'message' => 'synthetic-sensitive-access-token',
            ], 500),
        ]);

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->signOut('synthetic-access-token'),
            'supabase_logout_failed (HTTP 500)'
        );

        Http::assertSentCount(1);
    }

    public function test_refresh_failure_does_not_expose_response_body(): void
    {
        Http::fake([
            '*' => Http::response([
                'msg' => 'synthetic-sensitive-refresh-token',
                'error_description' => 'synthetic-private-response',
            ], 401),
        ]);

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->refreshSession('synthetic-refresh-token'),
            'supabase_refresh_failed (HTTP 401)'
        );

        Http::assertSentCount(1);
    }

    public function test_logout_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->signOut('synthetic-access-token'),
            'supabase_logout_unavailable'
        );
    }

    public function test_refresh_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->refreshSession('synthetic-refresh-token'),
            'supabase_refresh_unavailable'
        );
    }

    public function test_malformed_refresh_response_is_rejected_safely(): void
    {
        Http::fake([
            '*' => Http::response(
                'synthetic-invalid-response',
                200
            ),
        ]);

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->refreshSession('synthetic-refresh-token'),
            'supabase_refresh_invalid_response'
        );
    }

    public function test_password_recovery_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->requestPasswordReset(
                    'test@example.test',
                    'https://elsewhere.example.test/reset-password'
                ),
            PasswordRecoveryException::UNAVAILABLE
        );
    }

    public function test_recovery_verification_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::UNAVAILABLE
        );
    }

    public function test_password_update_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->updatePassword(
                    'synthetic-access-token',
                    'synthetic-password'
                ),
            PasswordRecoveryException::UNAVAILABLE
        );
    }

    public function test_successful_refresh_preserves_response_data(): void
    {
        $payload = [
            'access_token' => 'synthetic-new-access-token',
            'refresh_token' => 'synthetic-new-refresh-token',
            'expires_at' => 1800000000,
            'user' => [
                'id' => 'synthetic-user-id',
            ],
        ];

        Http::fake([
            '*' => Http::response($payload, 200),
        ]);

        $result = app(SupabaseAuthService::class)
            ->refreshSession('synthetic-old-refresh-token');

        $this->assertSame($payload, $result);

        Http::assertSentCount(1);
    }

    public function test_successful_logout_completes_without_exception(): void
    {
        Http::fake([
            '*' => Http::response(null, 204),
        ]);

        app(SupabaseAuthService::class)
            ->signOut('synthetic-access-token');

        Http::assertSentCount(1);
    }

    public function test_invalid_recovery_code_is_classified_safely(): void
    {
        Http::fake([
            '*' => Http::response([
                'error_code' => 'otp_expired',
                'message' => 'synthetic-sensitive-response',
            ], 403),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::INVALID_CODE
        );

        Http::assertSentCount(1);
    }

    public function test_existing_password_rejection_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            422,
            'same_password',
            PasswordRecoveryException::SAME_PASSWORD
        );
    }

    public function test_weak_password_rejection_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            422,
            'weak_password',
            PasswordRecoveryException::WEAK_PASSWORD
        );
    }

    public function test_expired_recovery_session_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            401,
            'session_expired',
            PasswordRecoveryException::SESSION_EXPIRED
        );
    }

    public function test_missing_recovery_session_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            403,
            'session_not_found',
            PasswordRecoveryException::SESSION_EXPIRED
        );
    }

    public function test_invalid_recovery_access_token_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            403,
            'bad_jwt',
            PasswordRecoveryException::SESSION_EXPIRED
        );
    }

    public function test_password_update_rate_limit_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            429,
            'over_request_rate_limit',
            PasswordRecoveryException::RATE_LIMITED
        );
    }

    public function test_password_update_server_failure_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            500,
            'synthetic-unrecognised-error',
            PasswordRecoveryException::UNAVAILABLE
        );
    }

    public function test_unknown_password_update_error_is_classified_safely(): void
    {
        $this->assertPasswordUpdateFailure(
            422,
            'synthetic-unrecognised-error',
            PasswordRecoveryException::UNEXPECTED
        );
    }

    public function test_password_update_supports_alternative_error_code_field(): void
    {
        Http::fake([
            '*' => Http::response([
                'code' => 'same_password',
                'message' => 'synthetic-sensitive-response',
            ], 422),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->updatePassword(
                    'synthetic-access-token',
                    'synthetic-password'
                ),
            PasswordRecoveryException::SAME_PASSWORD
        );

        Http::assertSentCount(1);
    }

    public function test_recovery_request_rate_limit_is_classified_safely(): void
    {
        Http::fake([
            '*' => Http::response([
                'error_code' => 'over_email_send_rate_limit',
                'message' => 'synthetic-sensitive-response',
            ], 429),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->requestPasswordReset(
                    'test@example.test',
                    'https://elsewhere.example.test/reset-password'
                ),
            PasswordRecoveryException::RATE_LIMITED
        );

        Http::assertSentCount(1);
    }

    public function test_recovery_verification_rate_limit_is_classified_safely(): void
    {
        Http::fake([
            '*' => Http::response([
                'error_code' => 'over_request_rate_limit',
                'message' => 'synthetic-sensitive-response',
            ], 429),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::RATE_LIMITED
        );

        Http::assertSentCount(1);
    }

    public function test_successful_verification_returns_only_access_token_and_expiry(): void
    {
        $expiresAt = now()->timestamp + 3600;

        Http::fake([
            '*' => Http::response([
                'access_token' => 'synthetic-access-token',
                'refresh_token' => 'synthetic-refresh-token',
                'expires_at' => $expiresAt,
                'token_type' => 'bearer',
                'user' => [
                    'id' => 'synthetic-user-id',
                ],
            ], 200),
        ]);

        $result = app(SupabaseAuthService::class)
            ->verifyRecoveryCode(
                'test@example.test',
                '01234567'
            );

        $this->assertSame([
            'access_token' => 'synthetic-access-token',
            'expires_at' => $expiresAt,
        ], $result);

        $this->assertArrayNotHasKey(
            'refresh_token',
            $result
        );

        Http::assertSentCount(1);
    }

    public function test_verification_response_without_access_token_is_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'expires_at' => now()->timestamp + 3600,
                'refresh_token' => 'synthetic-refresh-token',
            ], 200),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::UNEXPECTED
        );

        Http::assertSentCount(1);
    }

    public function test_missing_verification_expiry_triggers_cleanup(): void
    {
        $this->assertInvalidVerificationExpiry([]);
    }

    public function test_invalid_verification_expiry_triggers_cleanup(): void
    {
        $this->assertInvalidVerificationExpiry([
            'expires_at' => 'invalid-expiry',
        ]);
    }

    public function test_expired_verification_token_triggers_cleanup(): void
    {
        $this->assertInvalidVerificationExpiry([
            'expires_at' => now()->timestamp - 1,
        ]);
    }

    public function test_recovery_request_redirect_is_not_treated_as_success(): void
    {
        Http::fake([
            '*' => Http::response('', 302, [
                'Location' => 'https://unexpected.example.test',
            ]),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->requestPasswordReset(
                    'test@example.test',
                    'https://elsewhere.example.test/reset-password'
                ),
            PasswordRecoveryException::UNEXPECTED
        );

        Http::assertSentCount(1);
    }

    public function test_verification_redirect_is_not_treated_as_success(): void
    {
        Http::fake([
            '*' => Http::response('', 302, [
                'Location' => 'https://unexpected.example.test',
            ]),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::UNEXPECTED
        );

        Http::assertSentCount(1);
    }

    public function test_password_update_redirect_is_not_treated_as_success(): void
    {
        Http::fake([
            '*' => Http::response('', 302, [
                'Location' => 'https://unexpected.example.test',
            ]),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->updatePassword(
                    'synthetic-access-token',
                    'synthetic-password'
                ),
            PasswordRecoveryException::UNEXPECTED
        );

        Http::assertSentCount(1);
    }

    private function assertPasswordUpdateFailure(
        int $status,
        string $errorCode,
        string $expectedReason
    ): void {
        Http::fake([
            '*' => Http::response([
                'error_code' => $errorCode,
                'message' => 'synthetic-sensitive-response',
            ], $status),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->updatePassword(
                    'synthetic-access-token',
                    'synthetic-password'
                ),
            $expectedReason
        );

        Http::assertSentCount(1);
    }

    private function assertInvalidVerificationExpiry(
        array $expiryPayload
    ): void {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                array_merge([
                    'access_token' => 'synthetic-access-token',
                    'refresh_token' => 'synthetic-refresh-token',
                ], $expiryPayload),
                200
            ),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->assertSafeRecoveryException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryCode(
                    'test@example.test',
                    '01234567'
                ),
            PasswordRecoveryException::UNEXPECTED
        );

        Http::assertSentCount(2);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/logout?scope=local'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer synthetic-access-token'
                );
        });
    }

    private function fakeConnectionFailure(): void
    {
        Http::fake(function () {
            throw new ConnectionException(
                'Connection failure containing synthetic-sensitive-data'
            );
        });
    }

    private function assertSafeException(
        callable $operation,
        string $expectedMessage
    ): void {
        try {
            $operation();
        } catch (RuntimeException $exception) {
            $this->assertSame(
                RuntimeException::class,
                $exception::class
            );

            $this->assertSame(
                $expectedMessage,
                $exception->getMessage()
            );

            $this->assertNull(
                $exception->getPrevious()
            );

            return;
        }

        $this->fail('Expected a sanitised RuntimeException.');
    }

    private function assertSafeRecoveryException(
        callable $operation,
        string $expectedReason
    ): void {
        try {
            $operation();
        } catch (PasswordRecoveryException $exception) {
            $this->assertSame(
                PasswordRecoveryException::class,
                $exception::class
            );

            $this->assertSame(
                $expectedReason,
                $exception->reason
            );

            $this->assertSame(
                'password_recovery_'.$expectedReason,
                $exception->getMessage()
            );

            $this->assertNull(
                $exception->getPrevious()
            );

            return;
        }

        $this->fail('Expected a sanitised PasswordRecoveryException.');
    }
}
