<?php

namespace Tests\Feature\Auth;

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

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->requestPasswordReset(
                    'test@example.test',
                    'https://elsewhere.example.test/reset-password'
                ),
            'supabase_recovery_unavailable'
        );
    }

    public function test_recovery_verification_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->verifyRecoveryToken('synthetic-recovery-token'),
            'supabase_recovery_verification_unavailable'
        );
    }

    public function test_password_update_connection_failure_is_sanitised(): void
    {
        $this->fakeConnectionFailure();

        $this->assertSafeException(
            fn () => app(SupabaseAuthService::class)
                ->updatePassword(
                    'synthetic-access-token',
                    'synthetic-password'
                ),
            'supabase_password_update_unavailable'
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
}
