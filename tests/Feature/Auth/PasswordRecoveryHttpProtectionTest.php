<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordRecoveryHttpProtectionTest extends TestCase
{
    private const EMAIL = 'test@example.com';

    private const RECOVERY_CODE = '01234567';

    private const ACCESS_TOKEN = 'synthetic-recovery-access-token';

    private const SESSION_KEY = 'password_recovery_verified';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        config([
            'services.supabase.url' => 'https://example.supabase.co',
            'services.supabase.publishable_key' => 'test-publishable-key',
        ]);

        Http::preventStrayRequests();
    }

    public function call(
        $method,
        $uri,
        $parameters = [],
        $cookies = [],
        $files = [],
        $server = [],
        $content = null
    ): TestResponse {
        $response = parent::call(
            $method,
            $uri,
            $parameters,
            $cookies,
            $files,
            $server,
            $content
        );

        $cookieName = config('session.cookie');

        $sessionCookie = $response->getCookie($cookieName);

        if ($sessionCookie !== null) {
            $this->withCookie(
                $cookieName,
                $sessionCookie->getValue()
            );
        }

        return $response;
    }

    public function test_recovery_request_route_limit_returns_inline_feedback(): void
    {
        Http::fake();

        $this->exhaustRequestRouteAllowance();

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
            'recovery_code' => self::RECOVERY_CODE,
            'password' => 'synthetic-sensitive-password',
        ])
            ->assertRedirect(route('password.request'))
            ->assertHeader('Retry-After')
            ->assertSessionHasErrors('recovery')
            ->assertSessionHasInput('email', self::EMAIL)
            ->assertSessionMissing('_old_input.recovery_code')
            ->assertSessionMissing('_old_input.password');

        $message = $this->recoveryErrorMessage();

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee($message);

        Http::assertNothingSent();
    }

    public function test_verification_route_limit_returns_inline_feedback(): void
    {
        Http::fake();

        $this->exhaustVerificationRouteAllowance();

        $this->post(route('password.verify'), [
            'email' => self::EMAIL,
            'recovery_code' => self::RECOVERY_CODE,
        ])
            ->assertRedirect(route('password.reset'))
            ->assertHeader('Retry-After')
            ->assertSessionHasErrors('recovery')
            ->assertSessionHasInput('email', self::EMAIL)
            ->assertSessionMissing('_old_input.recovery_code');

        $message = $this->recoveryErrorMessage();

        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee($message);

        Http::assertNothingSent();
    }

    public function test_password_update_route_limit_preserves_verified_session(): void
    {
        $this->fakeSuccessfulVerification();

        $this->verifyRecovery();

        $originalRecoverySession = session()->get(
            self::SESSION_KEY
        );

        $this->exhaustUpdateRouteAllowance();

        $this->post(route('password.update'), [
            'password' => 'SyntheticPassword123!',
            'password_confirmation' => 'SyntheticPassword123!',
        ])
            ->assertRedirect(route('password.new'))
            ->assertHeader('Retry-After')
            ->assertSessionHasErrors('recovery')
            ->assertSessionHas(
                self::SESSION_KEY,
                $originalRecoverySession
            )
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');

        $message = $this->recoveryErrorMessage();

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee($message)
            ->assertSee('Recovery code verified.');

        Http::assertSentCount(1);
    }

    public function test_request_route_limit_does_not_block_verification_or_password_update(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([], 200),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->exhaustRequestRouteAllowance();

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
        ])
            ->assertRedirect(route('password.request'))
            ->assertHeader('Retry-After');

        $this->verifyRecovery();

        $this->post(route('password.update'), [
            'password' => 'SyntheticPassword123!',
            'password_confirmation' => 'SyntheticPassword123!',
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('password_reset_success')
            ->assertSessionMissing(self::SESSION_KEY);

        Http::assertSentCount(3);

        $this->assertGuest('web');
    }

    public function test_verification_route_limit_does_not_block_recovery_requests(): void
    {
        Http::fake([
            '*/auth/v1/recover*' => Http::response([], 200),
        ]);

        $this->exhaustVerificationRouteAllowance();

        $this->post(route('password.verify'), [
            'email' => self::EMAIL,
            'recovery_code' => self::RECOVERY_CODE,
        ])
            ->assertRedirect(route('password.reset'))
            ->assertHeader('Retry-After');

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
        ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('recovery_sent');

        Http::assertSentCount(1);
    }

    public function test_update_route_limit_does_not_block_recovery_requests_or_verification(): void
    {
        Http::fake([
            '*/auth/v1/recover*' => Http::response([], 200),

            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),
        ]);

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->post(route('password.update'), [])
                ->assertRedirect(route('password.request'))
                ->assertHeaderMissing('Retry-After');
        }

        $this->post(route('password.update'), [])
            ->assertRedirect(route('password.new'))
            ->assertHeader('Retry-After');

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
        ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('recovery_sent');

        $this->verifyRecovery();

        Http::assertSentCount(2);
    }

    public function test_verification_route_allowance_recovers_after_expiration(): void
    {
        Http::fake();

        $this->exhaustVerificationRouteAllowance();

        $this->post(route('password.verify'), [])
            ->assertRedirect(route('password.reset'))
            ->assertHeader('Retry-After');

        $this->travel(61)->seconds();

        $this->from(route('password.reset'))
            ->post(route('password.verify'), [])
            ->assertSessionHasErrors([
                'email',
                'recovery_code',
            ])
            ->assertHeaderMissing('Retry-After');

        Http::assertNothingSent();
    }

    public function test_session_lock_timeout_returns_controlled_retry_page(): void
    {
        Http::fake();

        $this->get(route('password.reset'))
            ->assertOk();

        $sessionId = session()->getId();

        Route::getRoutes()
            ->getByName('password.reset')
            ->block(120, 0);

        $lock = Cache::store('array')->lock(
            'session:'.$sessionId,
            120
        );

        $this->assertTrue($lock->get());

        try {
            $this->get(route('password.reset'))
                ->assertStatus(503)
                ->assertHeader('Retry-After', '2')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertSee('Please try again')
                ->assertSee(route('password.reset'), false)
                ->assertSee(route('login'), false);
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();

        $this->get(route('password.reset'))
            ->assertOk();
    }

    public function test_session_lock_timeout_does_not_modify_verified_recovery(): void
    {
        $this->fakeSuccessfulVerification();

        $this->verifyRecovery();

        $sessionId = session()->getId();

        $originalRecoverySession = session()->get(
            self::SESSION_KEY
        );

        Route::getRoutes()
            ->getByName('password.update')
            ->block(120, 0);

        $lock = Cache::store('array')->lock(
            'session:'.$sessionId,
            120
        );

        $this->assertTrue($lock->get());

        try {
            $this->post(route('password.update'), [
                'password' => 'SyntheticPassword123!',
                'password_confirmation' => 'SyntheticPassword123!',
            ])
                ->assertStatus(503)
                ->assertHeader('Retry-After', '2')
                ->assertSee('Please try again')
                ->assertSee(route('password.new'), false)
                ->assertDontSee('SyntheticPassword123!')
                ->assertDontSee(self::ACCESS_TOKEN);
        } finally {
            $lock->release();
        }

        Http::assertSentCount(1);

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee('Recovery code verified.')
            ->assertSessionHas(
                self::SESSION_KEY,
                $originalRecoverySession
            );
    }

    private function exhaustRequestRouteAllowance(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->from(route('password.request'))
                ->post(route('password.email'), [])
                ->assertSessionHasErrors('email')
                ->assertHeaderMissing('Retry-After');
        }
    }

    private function exhaustVerificationRouteAllowance(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->from(route('password.reset'))
                ->post(route('password.verify'), [])
                ->assertSessionHasErrors([
                    'email',
                    'recovery_code',
                ])
                ->assertHeaderMissing('Retry-After');
        }
    }

    private function exhaustUpdateRouteAllowance(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->from(route('password.new'))
                ->post(route('password.update'), [])
                ->assertSessionHasErrors('password')
                ->assertHeaderMissing('Retry-After');
        }
    }

    private function verificationResponse(): array
    {
        return [
            'access_token' => self::ACCESS_TOKEN,
            'refresh_token' => 'synthetic-recovery-refresh-token',
            'expires_at' => now()->timestamp + 3600,
            'token_type' => 'bearer',
        ];
    }

    private function fakeSuccessfulVerification(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),
        ]);
    }

    private function verifyRecovery(): void
    {
        $this->post(route('password.verify'), [
            'email' => self::EMAIL,
            'recovery_code' => self::RECOVERY_CODE,
        ])
            ->assertRedirect(route('password.new'))
            ->assertSessionHas(self::SESSION_KEY)
            ->assertHeaderMissing('Retry-After');
    }

    private function recoveryErrorMessage(): string
    {
        // JSON session serialization converts error bags to arrays
        // when the HTTP response has completed.

        $errors = session()->get('errors');

        if (is_array($errors)) {
            $message = $errors['default']['messages']['recovery'][0] ?? '';
        } else {
            $message = $errors->first('recovery');
        }

        $this->assertNotEmpty($message);

        return $message;
    }
}
