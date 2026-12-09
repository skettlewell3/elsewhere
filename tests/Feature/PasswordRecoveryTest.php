<?php

namespace Tests\Feature;

use App\Services\Auth\PasswordRecoveryRateLimiter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    private const EMAIL = 'test@example.com';

    private const RECOVERY_CODE = '01234567';

    private const PASSWORD = 'NewTestPassword123!';

    private const ACCESS_TOKEN = 'temporary-recovery-access-token';

    private const REFRESH_TOKEN = 'temporary-recovery-refresh-token';

    private const SESSION_KEY = 'password_recovery_verified';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->freezeTime();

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

    public function test_forgot_password_form_is_available(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Step 1 of 3')
            ->assertSee('Send recovery code')
            ->assertSee('Already have a recovery code?')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_recovery_request_uses_clean_local_reset_redirect(): void
    {
        Http::fake([
            '*/auth/v1/recover*' => Http::response([], 200),
        ]);

        $this->post(route('password.email'), [
            'email' => 'TEST@EXAMPLE.COM',
        ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('recovery_sent')
            ->assertSessionHas(
                'password_recovery_email',
                self::EMAIL
            );

        Http::assertSent(function ($request) {
            $query = parse_url(
                $request->url(),
                PHP_URL_QUERY
            );

            parse_str($query ?? '', $parameters);

            return $request->method() === 'POST'
                && str_contains(
                    $request->url(),
                    '/auth/v1/recover?'
                )
                && ($parameters['redirect_to'] ?? null)
                    === route('password.reset')
                && $request['email'] === self::EMAIL;
        });

        Http::assertSentCount(1);
    }

    public function test_recovery_request_requires_valid_email(): void
    {
        Http::fake();

        $this->from(route('password.request'))
            ->post(route('password.email'), [
                'email' => 'not-an-email',
            ])
            ->assertSessionHasErrors('email');

        Http::assertNothingSent();
    }

    public function test_reset_form_is_available_without_recovery_credentials(): void
    {
        Http::fake();

        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee('Step 2 of 3')
            ->assertSee('Verify recovery code')
            ->assertSee('name="email"', false)
            ->assertSee('name="recovery_code"', false)
            ->assertDontSee('name="token_hash"', false)
            ->assertDontSee('name="password_confirmation"', false)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        Http::assertNothingSent();
    }

    public function test_reset_form_prefills_email_from_session(): void
    {
        $this->withSession([
            'password_recovery_email' => self::EMAIL,
        ])
            ->get(route('password.reset'))
            ->assertOk()
            ->assertSee(
                'value="'.self::EMAIL.'"',
                false
            );
    }

    public function test_reset_form_allows_manual_email_entry_without_session(): void
    {
        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee('name="email"', false)
            ->assertDontSee(self::EMAIL);
    }

    public function test_reset_form_ignores_legacy_recovery_token_query(): void
    {
        Http::fake();

        $legacyToken = str_repeat('a', 56);

        $this->get(route('password.reset', [
            'token_hash' => $legacyToken,
            'type' => 'recovery',
        ]))
            ->assertOk()
            ->assertSee('name="recovery_code"', false)
            ->assertDontSee('name="token_hash"', false)
            ->assertDontSee($legacyToken);

        Http::assertNothingSent();
    }

    public function test_successful_code_verification_creates_encrypted_recovery_session(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'))
            ->assertSessionHas('recovery_verified')
            ->assertSessionHas(self::SESSION_KEY)
            ->assertSessionMissing('password_reset_success');

        $stored = session()->get(self::SESSION_KEY);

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

        $this->assertSame(
            now()->timestamp + 600,
            $stored['expires_at']
        );

        $this->assertStringNotContainsString(
            self::REFRESH_TOKEN,
            json_encode(session()->all())
        );

        $this->assertNoNormalAuthentication();

        Http::assertSentCount(1);

        $this->assertVerificationSent();
    }

    public function test_successful_verification_regenerates_session_id(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->get(route('password.reset'))
            ->assertOk();

        $originalSessionId = session()->getId();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->assertNotSame(
            $originalSessionId,
            session()->getId()
        );

        $this->assertGuest('web');
    }

    public function test_new_password_page_requires_verified_recovery_session(): void
    {
        Http::fake();

        $this->get(route('password.new'))
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery');

        Http::assertNothingSent();
    }

    public function test_password_update_requires_verified_recovery_session(): void
    {
        Http::fake();

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery');

        Http::assertNothingSent();
    }

    public function test_verified_recovery_can_access_new_password_page(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee('Step 3 of 3')
            ->assertSee('Recovery code verified.')
            ->assertSee(self::EMAIL)
            ->assertSee('name="password_confirmation"', false)
            ->assertSee('data-password-toggle="new-password"', false)
            ->assertSee('data-password-toggle="new-password-confirmation"', false)
            ->assertSee('data-password-confirmation', false)
            ->assertSee('data-password-match-feedback', false)
            ->assertDontSee(self::ACCESS_TOKEN)
            ->assertDontSee(self::REFRESH_TOKEN)
            ->assertDontSee(self::RECOVERY_CODE)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        Http::assertSentCount(1);

        $this->assertGuest('web');
    }

    public function test_verified_user_returning_to_code_page_is_redirected_to_password_selection(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->get(route('password.reset'))
            ->assertRedirect(route('password.new'));

        Http::assertSentCount(1);
    }

    public function test_repeated_code_submission_does_not_repeat_verification(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        Http::assertSentCount(1);
    }

    public function test_invalid_recovery_code_does_not_create_recovery_session(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response([
                'error_code' => 'otp_expired',
            ], 403),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.reset'))
            ->assertSessionHasErrors([
                'recovery' => 'Your recovery code is incorrect, has expired or has already been used.',
            ])
            ->assertSessionHasInput('email', self::EMAIL)
            ->assertSessionMissing(self::SESSION_KEY)
            ->assertSessionMissing('_old_input.recovery_code');

        Http::assertSentCount(1);

        $this->assertGuest('web');
    }

    public function test_recovery_code_must_contain_exactly_eight_digits(): void
    {
        Http::fake();

        foreach ([
            '1234567',
            '123456789',
            '1234abcd',
            '1234 567',
        ] as $invalidCode) {
            $this->from(route('password.reset'))
                ->post(
                    route('password.verify'),
                    $this->verificationPayload([
                        'recovery_code' => $invalidCode,
                    ])
                )
                ->assertSessionHasErrors('recovery_code')
                ->assertSessionMissing('_old_input.recovery_code');
        }

        Http::assertNothingSent();
    }

    public function test_code_verification_requires_valid_email(): void
    {
        Http::fake();

        $this->verifyRecovery([
            'email' => 'not-an-email',
        ])
            ->assertSessionHasErrors('email');

        Http::assertNothingSent();
    }

    public function test_legacy_token_hash_submission_is_rejected(): void
    {
        Http::fake();

        $this->from(route('password.reset'))
            ->post(route('password.verify'), [
                'token_hash' => str_repeat('a', 56),
                'type' => 'recovery',
            ])
            ->assertSessionHasErrors([
                'email',
                'recovery_code',
            ])
            ->assertSessionMissing('_old_input.token_hash');

        Http::assertNothingSent();
    }

    public function test_invalid_password_does_not_consume_verified_recovery_session(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->from(route('password.new'))
            ->post(
                route('password.update'),
                $this->passwordPayload([
                    'password' => 'short',
                    'password_confirmation' => 'different',
                ])
            )
            ->assertSessionHasErrors('password')
            ->assertSessionHas(self::SESSION_KEY)
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');

        Http::assertSentCount(1);
    }

    public function test_mismatched_password_confirmation_does_not_call_supabase(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->from(route('password.new'))
            ->post(
                route('password.update'),
                $this->passwordPayload([
                    'password_confirmation' => 'DifferentPassword123!',
                ])
            )
            ->assertSessionHasErrors('password')
            ->assertSessionHas(self::SESSION_KEY);

        Http::assertSentCount(1);
    }

    public function test_successful_password_update_revokes_recovery_session(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('login'))
            ->assertSessionHas('password_reset_success')
            ->assertSessionMissing(self::SESSION_KEY)
            ->assertSessionMissing('password_recovery_email');

        $this->assertNoNormalAuthentication();

        $this->assertVerificationSent();

        $this->assertPasswordUpdateSent(self::PASSWORD);

        $this->assertRevocationSent();

        Http::assertSentCount(3);

        $requests = Http::recorded();

        $this->assertStringEndsWith(
            '/auth/v1/verify',
            $requests[0][0]->url()
        );

        $this->assertStringEndsWith(
            '/auth/v1/user',
            $requests[1][0]->url()
        );

        $this->assertStringEndsWith(
            '/auth/v1/logout?scope=local',
            $requests[2][0]->url()
        );
    }

    public function test_existing_password_rejection_allows_another_password_without_new_code(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::sequence()
                ->push([
                    'error_code' => 'same_password',
                    'message' => 'Synthetic upstream response',
                ], 422)
                ->push([
                    'id' => '11111111-1111-4111-8111-111111111111',
                ], 200),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $originalRecoverySession = session()->get(
            self::SESSION_KEY
        );

        $existingPassword = 'ExistingPassword123!';

        $this->post(
            route('password.update'),
            $this->passwordPayload([
                'password' => $existingPassword,
                'password_confirmation' => $existingPassword,
            ])
        )
            ->assertRedirect(route('password.new'))
            ->assertSessionHasErrors([
                'password' => 'Your new password must be different from your current password.',
            ])
            ->assertSessionHas(
                self::SESSION_KEY,
                $originalRecoverySession
            )
            ->assertSessionMissing('password_reset_success')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');

        Http::assertSentCount(2);

        $sessionId = session()->getId();

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee('Your new password must be different from your current password.')
            ->assertSee('Recovery code verified.')
            ->assertDontSee($existingPassword)
            ->assertDontSee('Synthetic upstream response');

        $this->assertSame(
            $sessionId,
            session()->getId()
        );

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('login'))
            ->assertSessionHas('password_reset_success')
            ->assertSessionMissing(self::SESSION_KEY);

        Http::assertSentCount(4);

        $requests = Http::recorded();

        $this->assertStringEndsWith(
            '/auth/v1/verify',
            $requests[0][0]->url()
        );

        $this->assertStringEndsWith(
            '/auth/v1/user',
            $requests[1][0]->url()
        );

        $this->assertStringEndsWith(
            '/auth/v1/user',
            $requests[2][0]->url()
        );

        $this->assertStringEndsWith(
            '/auth/v1/logout?scope=local',
            $requests[3][0]->url()
        );

        $this->assertPasswordUpdateSent($existingPassword);

        $this->assertPasswordUpdateSent(self::PASSWORD);

        $this->assertRevocationSent();

        $this->assertNoNormalAuthentication();
    }

    public function test_weak_password_rejection_retains_recovery_session(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([
                'error_code' => 'weak_password',
            ], 422),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.new'))
            ->assertSessionHasErrors([
                'password' => 'Your chosen password does not meet the security requirements. Please choose a stronger password.',
            ])
            ->assertSessionHas(self::SESSION_KEY)
            ->assertSessionMissing('password_reset_success');

        Http::assertSentCount(2);
    }

    public function test_password_update_uses_verified_identity_not_submitted_email(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload([
                'email' => 'different@example.com',
                'access_token' => 'untrusted-submitted-token',
            ])
        )
            ->assertRedirect(route('login'))
            ->assertSessionHas('password_reset_success');

        $this->assertPasswordUpdateSent(self::PASSWORD);

        Http::assertSent(function ($request) {
            return $request->method() === 'PUT'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/user'
                )
                && $request->data() === [
                    'password' => self::PASSWORD,
                ];
        });

        Http::assertSentCount(3);
    }

    public function test_expired_local_recovery_session_cannot_update_password(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->travel(600)->seconds();

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionMissing(self::SESSION_KEY);

        $this->assertRevocationSent();

        Http::assertSentCount(2);
    }

    public function test_expired_supabase_recovery_session_requires_new_code(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([
                'error_code' => 'session_expired',
            ], 401),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionMissing(self::SESSION_KEY);

        $this->assertRevocationSent();

        Http::assertSentCount(3);
    }

    public function test_recovery_cancellation_revokes_verified_session(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(route('password.cancel'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing(self::SESSION_KEY)
            ->assertSessionMissing('password_recovery_email');

        $this->assertRevocationSent();

        Http::assertSentCount(2);

        $this->assertGuest('web');

        $this->get(route('password.new'))
            ->assertRedirect(route('password.request'));
    }

    public function test_cancellation_before_verification_does_not_call_supabase(): void
    {
        Http::fake();

        $this->withSession([
            'password_recovery_email' => self::EMAIL,
        ])
            ->post(route('password.cancel'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('password_recovery_email')
            ->assertSessionMissing(self::SESSION_KEY);

        Http::assertNothingSent();
    }

    public function test_requesting_another_code_discards_existing_verified_session(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/recover*' => Http::response([], 200),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(route('password.email'), [
            'email' => 'other@example.com',
        ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionMissing(self::SESSION_KEY)
            ->assertSessionHas(
                'password_recovery_email',
                'other@example.com'
            );

        $this->assertRevocationSent();

        Http::assertSentCount(3);
    }

    public function test_completed_recovery_cannot_update_password_again(): void
    {
        $this->fakeSuccessfulRecovery();

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('login'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery');

        Http::assertSentCount(3);
    }

    public function test_cleanup_failure_does_not_reverse_successful_password_update(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([], 200),

            '*/auth/v1/logout*' => Http::response([
                'message' => 'Synthetic sensitive response',
            ], 500),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('login'))
            ->assertSessionHas('password_reset_success')
            ->assertSessionMissing(self::SESSION_KEY);

        Http::assertSentCount(3);

        $this->assertNoNormalAuthentication();
    }

    public function test_account_request_limit_prevents_supabase_request(): void
    {
        Http::fake();

        $limiter = app(PasswordRecoveryRateLimiter::class);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $limiter->recordRequest(self::EMAIL);
        }

        $this->post(route('password.email'), [
            'email' => 'TEST@EXAMPLE.COM',
        ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionHasInput('email', self::EMAIL);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Too many recovery requests.')
            ->assertSee('approximately 10 minutes');

        Http::assertNothingSent();
    }

    public function test_account_verification_limit_prevents_supabase_request(): void
    {
        Http::fake();

        $limiter = app(PasswordRecoveryRateLimiter::class);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $limiter->recordVerification(self::EMAIL);
        }

        $this->verifyRecovery([
            'email' => 'TEST@EXAMPLE.COM',
        ])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionHasInput('email', self::EMAIL)
            ->assertSessionMissing('_old_input.recovery_code');

        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee('Too many recovery attempts.')
            ->assertSee('approximately 10 minutes');

        Http::assertNothingSent();
    }

    public function test_failed_verification_counts_towards_account_limit(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response([
                'error_code' => 'otp_expired',
            ], 403),
        ]);

        $limiter = app(PasswordRecoveryRateLimiter::class);

        for ($attempt = 0; $attempt < 9; $attempt++) {
            $limiter->recordVerification(self::EMAIL);
        }

        $this->verifyRecovery()
            ->assertSessionHasErrors('recovery');

        $this->assertTrue(
            $limiter->verificationIsLimited(self::EMAIL)
        );

        Http::assertSentCount(1);
    }

    public function test_successful_verification_clears_account_verification_attempts(): void
    {
        $this->fakeSuccessfulRecovery();

        $limiter = app(PasswordRecoveryRateLimiter::class);

        for ($attempt = 0; $attempt < 9; $attempt++) {
            $limiter->recordVerification(self::EMAIL);
        }

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->assertFalse(
            $limiter->verificationIsLimited(self::EMAIL)
        );

        for ($attempt = 0; $attempt < 9; $attempt++) {
            $limiter->recordVerification(self::EMAIL);
        }

        $this->assertFalse(
            $limiter->verificationIsLimited(self::EMAIL)
        );
    }

    public function test_recovery_request_failure_returns_controlled_error(): void
    {
        Http::fake([
            '*/auth/v1/recover*' => Http::response([
                'message' => 'Synthetic sensitive response',
            ], 500),
        ]);

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
        ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionMissing('recovery_sent')
            ->assertSessionHasInput('email', self::EMAIL);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Password recovery is temporarily unavailable.')
            ->assertDontSee('Synthetic sensitive response');

        Http::assertSentCount(1);
    }

    public function test_supabase_email_rate_limit_is_displayed_inline(): void
    {
        Http::fake([
            '*/auth/v1/recover*' => Http::response([
                'error_code' => 'over_email_send_rate_limit',
            ], 429),
        ]);

        $this->post(route('password.email'), [
            'email' => self::EMAIL,
        ])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionHasInput('email', self::EMAIL);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Recovery emails are temporarily rate limited.');

        Http::assertSentCount(1);
    }

    public function test_supabase_verification_rate_limit_is_displayed_inline(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response([
                'error_code' => 'over_request_rate_limit',
            ], 429),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.reset'))
            ->assertSessionHasErrors('recovery')
            ->assertSessionMissing(self::SESSION_KEY);

        $this->get(route('password.reset'))
            ->assertOk()
            ->assertSee('Recovery verification is temporarily rate limited.');

        Http::assertSentCount(1);
    }

    public function test_supabase_password_update_rate_limit_retains_verified_session(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([
                'error_code' => 'over_request_rate_limit',
            ], 429),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.new'))
            ->assertSessionHasErrors('password')
            ->assertSessionHas(self::SESSION_KEY);

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee('Password updates are temporarily rate limited.');

        Http::assertSentCount(2);
    }

    public function test_unconfirmed_password_update_returns_safe_feedback(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([
                'message' => 'Synthetic sensitive upstream response',
            ], 500),
        ]);

        $this->verifyRecovery()
            ->assertRedirect(route('password.new'));

        $this->post(
            route('password.update'),
            $this->passwordPayload()
        )
            ->assertRedirect(route('password.new'))
            ->assertSessionHasErrors('password')
            ->assertSessionHas(self::SESSION_KEY);

        $this->get(route('password.new'))
            ->assertOk()
            ->assertSee('We could not confirm that your password was updated.')
            ->assertDontSee('Synthetic sensitive upstream response');

        Http::assertSentCount(2);
    }

    private function refreshViewErrors(): void
    {
        app('view')->share(
            'errors',
            session()->get('errors', new ViewErrorBag)
        );
    }

    private function verificationPayload(
        array $overrides = []
    ): array {
        return array_merge([
            'email' => self::EMAIL,
            'recovery_code' => self::RECOVERY_CODE,
        ], $overrides);
    }

    private function passwordPayload(
        array $overrides = []
    ): array {
        return array_merge([
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], $overrides);
    }

    private function verificationResponse(): array
    {
        return [
            'access_token' => self::ACCESS_TOKEN,
            'refresh_token' => self::REFRESH_TOKEN,
            'expires_at' => now()->timestamp + 3600,
            'token_type' => 'bearer',
        ];
    }

    private function verifyRecovery(
        array $overrides = []
    ) {
        return $this->from(route('password.reset'))
            ->post(
                route('password.verify'),
                $this->verificationPayload($overrides)
            );
    }

    private function fakeSuccessfulRecovery(): void
    {
        Http::fake([
            '*/auth/v1/verify' => Http::response(
                $this->verificationResponse(),
                200
            ),

            '*/auth/v1/user' => Http::response([
                'id' => '11111111-1111-4111-8111-111111111111',
            ], 200),

            '*/auth/v1/logout*' => Http::response(null, 204),
        ]);
    }

    private function assertVerificationSent(): void
    {
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/verify'
                )
                && $request['type'] === 'recovery'
                && $request['email'] === self::EMAIL
                && $request['token'] === self::RECOVERY_CODE
                && ! isset($request['token_hash']);
        });
    }

    private function assertPasswordUpdateSent(
        string $password
    ): void {
        Http::assertSent(function ($request) use ($password) {
            return $request->method() === 'PUT'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/user'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer '.self::ACCESS_TOKEN
                )
                && $request['password'] === $password;
        });
    }

    private function assertRevocationSent(): void
    {
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_ends_with(
                    $request->url(),
                    '/auth/v1/logout?scope=local'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer '.self::ACCESS_TOKEN
                );
        });
    }

    private function assertNoNormalAuthentication(): void
    {
        $this->assertGuest('web');

        foreach ([
            'supabase_access_token',
            'supabase_refresh_token',
            'supabase_expires_at',
        ] as $key) {
            $this->assertFalse(
                session()->has($key)
            );
        }
    }
}
