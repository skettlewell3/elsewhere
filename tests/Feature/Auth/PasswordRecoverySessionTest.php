<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\PasswordRecoverySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class PasswordRecoverySessionTest extends TestCase
{
    private const SESSION_KEY = 'password_recovery_verified';

    private const EMAIL = 'test@example.com';

    private const ACCESS_TOKEN = 'synthetic-recovery-access-token';

    private const OTHER_ACCESS_TOKEN = 'synthetic-other-recovery-access-token';

    private PasswordRecoverySession $recoverySession;

    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.supabase.url' => 'https://supabase.example.test',
            'services.supabase.publishable_key' => 'synthetic-publishable-key',
        ]);

        Http::preventStrayRequests();

        Http::fake([
            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->request = Request::create(
            '/reset-password',
            'POST'
        );

        $this->request->setLaravelSession(
            app('session')->driver()
        );

        $this->request->session()->start();

        $this->recoverySession = app(
            PasswordRecoverySession::class
        );
    }

    public function test_recovery_access_token_is_encrypted_in_session(): void
    {
        $this->startRecovery();

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $this->assertIsArray($stored);

        $this->assertSame(
            self::EMAIL,
            $stored['email']
        );

        $this->assertNotSame(
            self::ACCESS_TOKEN,
            $stored['access_token']
        );

        $this->assertSame(
            self::ACCESS_TOKEN,
            Crypt::decryptString($stored['access_token'])
        );

        $this->assertStringNotContainsString(
            self::ACCESS_TOKEN,
            json_encode($this->request->session()->all())
        );

        Http::assertNothingSent();
    }

    public function test_recovery_session_returns_verified_credentials(): void
    {
        $this->startRecovery();

        $verified = $this->recoverySession->get(
            $this->request
        );

        $this->assertSame([
            'email' => self::EMAIL,
            'access_token' => self::ACCESS_TOKEN,
            'expires_at' => now()->timestamp + 600,
        ], $verified);

        Http::assertNothingSent();
    }

    public function test_recovery_email_is_normalised(): void
    {
        $this->recoverySession->start(
            $this->request,
            '  TEST@EXAMPLE.COM  ',
            self::ACCESS_TOKEN,
            now()->timestamp + 3600
        );

        $verified = $this->recoverySession->get(
            $this->request
        );

        $this->assertSame(
            self::EMAIL,
            $verified['email']
        );
    }

    public function test_recovery_session_does_not_store_refresh_token(): void
    {
        $this->startRecovery();

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $this->assertSame([
            'email',
            'access_token',
            'expires_at',
        ], array_keys($stored));

        $this->assertArrayNotHasKey(
            'refresh_token',
            $stored
        );
    }

    public function test_recovery_session_does_not_create_normal_authentication(): void
    {
        $this->startRecovery();

        $this->assertGuest('web');

        foreach ([
            'supabase_access_token',
            'supabase_refresh_token',
            'supabase_expires_at',
        ] as $key) {
            $this->assertFalse(
                $this->request->session()->has($key)
            );
        }

        Http::assertNothingSent();
    }

    public function test_recovery_session_is_limited_to_ten_minutes(): void
    {
        $this->freezeTime();

        $this->startRecovery();

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $this->assertSame(
            now()->timestamp + 600,
            $stored['expires_at']
        );
    }

    public function test_earlier_supabase_token_expiry_takes_precedence(): void
    {
        $this->freezeTime();

        $tokenExpiresAt = now()->timestamp + 120;

        $this->recoverySession->start(
            $this->request,
            self::EMAIL,
            self::ACCESS_TOKEN,
            $tokenExpiresAt
        );

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $this->assertSame(
            $tokenExpiresAt,
            $stored['expires_at']
        );
    }

    public function test_reading_recovery_session_does_not_extend_expiration(): void
    {
        $this->freezeTime();

        $this->startRecovery();

        $originalExpiry = now()->timestamp + 600;

        $this->travel(300)->seconds();

        $verified = $this->recoverySession->get(
            $this->request
        );

        $this->assertSame(
            $originalExpiry,
            $verified['expires_at']
        );

        Http::assertNothingSent();
    }

    public function test_recovery_session_is_valid_immediately_before_expiration(): void
    {
        $this->freezeTime();

        $this->startRecovery();

        $this->travel(599)->seconds();

        $this->assertNotNull(
            $this->recoverySession->get($this->request)
        );

        Http::assertNothingSent();
    }

    public function test_expired_recovery_session_is_removed_and_revoked(): void
    {
        $this->freezeTime();

        $this->startRecovery();

        $this->travel(600)->seconds();

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        $this->assertRecoverySessionMissing();

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_expired_supabase_token_cannot_be_used(): void
    {
        $this->freezeTime();

        $this->recoverySession->start(
            $this->request,
            self::EMAIL,
            self::ACCESS_TOKEN,
            now()->timestamp + 60
        );

        $this->travel(60)->seconds();

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        $this->assertRecoverySessionMissing();

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_already_expired_token_cannot_start_recovery_session(): void
    {
        try {
            $this->recoverySession->start(
                $this->request,
                self::EMAIL,
                self::ACCESS_TOKEN,
                now()->timestamp - 1
            );

            $this->fail(
                'Expected expired recovery session to be rejected.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'password_recovery_session_creation_failed',
                $exception->getMessage()
            );

            $this->assertNull(
                $exception->getPrevious()
            );
        }

        $this->assertRecoverySessionMissing();

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_missing_recovery_session_returns_null(): void
    {
        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        Http::assertNothingSent();
    }

    public function test_malformed_recovery_session_is_removed(): void
    {
        $this->request->session()->put(
            self::SESSION_KEY,
            'synthetic-invalid-session'
        );

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        $this->assertRecoverySessionMissing();

        Http::assertNothingSent();
    }

    public function test_recovery_session_with_invalid_metadata_is_discarded(): void
    {
        $this->startRecovery();

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $stored['expires_at'] = 'invalid-expiration';

        $this->request->session()->put(
            self::SESSION_KEY,
            $stored
        );

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        $this->assertRecoverySessionMissing();

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_corrupted_encrypted_token_is_rejected_safely(): void
    {
        $this->startRecovery();

        $stored = $this->request->session()->get(
            self::SESSION_KEY
        );

        $stored['access_token'] = 'synthetic-corrupted-ciphertext';

        $this->request->session()->put(
            self::SESSION_KEY,
            $stored
        );

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        $this->assertRecoverySessionMissing();

        Http::assertNothingSent();
    }

    public function test_discard_removes_recovery_session_and_revokes_token(): void
    {
        $this->startRecovery();

        $this->recoverySession->discard(
            $this->request
        );

        $this->assertRecoverySessionMissing();

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_discard_can_be_called_repeatedly(): void
    {
        $this->startRecovery();

        $this->recoverySession->discard(
            $this->request
        );

        $this->recoverySession->discard(
            $this->request
        );

        $this->assertRecoverySessionMissing();

        Http::assertSentCount(1);
    }

    public function test_replacing_recovery_session_revokes_previous_token(): void
    {
        $this->startRecovery();

        $this->recoverySession->start(
            $this->request,
            'other@example.com',
            self::OTHER_ACCESS_TOKEN,
            now()->timestamp + 3600
        );

        $verified = $this->recoverySession->get(
            $this->request
        );

        $this->assertSame(
            'other@example.com',
            $verified['email']
        );

        $this->assertSame(
            self::OTHER_ACCESS_TOKEN,
            $verified['access_token']
        );

        $this->assertRevocationSent(self::ACCESS_TOKEN);

        Http::assertSentCount(1);
    }

    public function test_discard_preserves_unrelated_session_data(): void
    {
        $this->request->session()->put([
            'theme' => 'grass',
            'mode' => 'dark',
        ]);

        $this->startRecovery();

        $this->recoverySession->discard(
            $this->request
        );

        $this->assertRecoverySessionMissing();

        $this->assertSame(
            'grass',
            $this->request->session()->get('theme')
        );

        $this->assertSame(
            'dark',
            $this->request->session()->get('mode')
        );
    }

    public function test_revocation_failure_does_not_prevent_local_cleanup(): void
    {
        Http::fake([
            '*/auth/v1/logout*' => Http::response([
                'message' => 'synthetic-sensitive-response',
            ], 500),
        ]);

        $this->startRecovery();

        $this->recoverySession->discard(
            $this->request
        );

        $this->assertRecoverySessionMissing();

        $this->assertNull(
            $this->recoverySession->get($this->request)
        );

        Http::assertSentCount(1);
    }

    private function startRecovery(): void
    {
        $this->freezeTime();

        $this->recoverySession->start(
            $this->request,
            self::EMAIL,
            self::ACCESS_TOKEN,
            now()->timestamp + 3600
        );
    }

    private function assertRecoverySessionMissing(): void
    {
        $this->assertFalse(
            $this->request->session()->has(
                self::SESSION_KEY
            )
        );
    }

    private function assertRevocationSent(
        string $accessToken
    ): void {
        Http::assertSent(function ($request) use ($accessToken) {
            return $request->method() === 'POST'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/logout?scope=local'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer '.$accessToken
                );
        });
    }
}
