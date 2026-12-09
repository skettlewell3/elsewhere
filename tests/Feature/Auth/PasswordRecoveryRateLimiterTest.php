<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\PasswordRecoveryRateLimiter;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordRecoveryRateLimiterTest extends TestCase
{
    private const EMAIL = 'test@example.com';

    private const OTHER_EMAIL = 'other@example.com';

    private const MAX_REQUESTS = 5;

    private const MAX_VERIFICATIONS = 10;

    private const DECAY_SECONDS = 600;

    private PasswordRecoveryRateLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->limiter = app(
            PasswordRecoveryRateLimiter::class
        );

        $this->clearCounters();
    }

    protected function tearDown(): void
    {
        $this->clearCounters();

        parent::tearDown();
    }

    public function test_five_recovery_requests_trigger_rate_limit(): void
    {
        for ($attempt = 0; $attempt < self::MAX_REQUESTS; $attempt++) {
            $this->assertFalse(
                $this->limiter->requestIsLimited(self::EMAIL)
            );

            $this->limiter->recordRequest(self::EMAIL);
        }

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->assertGreaterThan(
            0,
            $this->limiter->requestRetryAfter(self::EMAIL)
        );

        $this->assertLessThanOrEqual(
            self::DECAY_SECONDS,
            $this->limiter->requestRetryAfter(self::EMAIL)
        );
    }

    public function test_ten_verification_attempts_trigger_rate_limit(): void
    {
        for ($attempt = 0; $attempt < self::MAX_VERIFICATIONS; $attempt++) {
            $this->assertFalse(
                $this->limiter->verificationIsLimited(self::EMAIL)
            );

            $this->limiter->recordVerification(self::EMAIL);
        }

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->assertGreaterThan(
            0,
            $this->limiter->verificationRetryAfter(self::EMAIL)
        );

        $this->assertLessThanOrEqual(
            self::DECAY_SECONDS,
            $this->limiter->verificationRetryAfter(self::EMAIL)
        );
    }

    public function test_different_email_addresses_have_separate_limits(): void
    {
        $this->exhaustRequestAllowance(self::EMAIL);

        $this->exhaustVerificationAllowance(self::EMAIL);

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->assertFalse(
            $this->limiter->requestIsLimited(self::OTHER_EMAIL)
        );

        $this->assertFalse(
            $this->limiter->verificationIsLimited(self::OTHER_EMAIL)
        );
    }

    public function test_email_capitalisation_and_whitespace_do_not_bypass_limits(): void
    {
        $variant = '  TEST@EXAMPLE.COM  ';

        $this->assertSame(
            $this->limiter->requestKey(self::EMAIL),
            $this->limiter->requestKey($variant)
        );

        $this->assertSame(
            $this->limiter->verificationKey(self::EMAIL),
            $this->limiter->verificationKey($variant)
        );

        $this->exhaustRequestAllowance($variant);

        $this->exhaustVerificationAllowance($variant);

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );
    }

    public function test_request_and_verification_counters_are_independent(): void
    {
        $this->exhaustRequestAllowance(self::EMAIL);

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->assertFalse(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->exhaustVerificationAllowance(self::OTHER_EMAIL);

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::OTHER_EMAIL)
        );

        $this->assertFalse(
            $this->limiter->requestIsLimited(self::OTHER_EMAIL)
        );
    }

    public function test_requesting_another_code_does_not_clear_verification_attempts(): void
    {
        $this->exhaustVerificationAllowance(self::EMAIL);

        $this->limiter->recordRequest(self::EMAIL);

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );
    }

    public function test_clearing_verifications_does_not_clear_request_limit(): void
    {
        $this->exhaustRequestAllowance(self::EMAIL);

        $this->exhaustVerificationAllowance(self::EMAIL);

        $this->limiter->clearVerifications(self::EMAIL);

        $this->assertFalse(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );
    }

    public function test_recovery_request_limit_expires(): void
    {
        $this->exhaustRequestAllowance(self::EMAIL);

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->travel(self::DECAY_SECONDS - 1)->seconds();

        $this->assertTrue(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->travelBack();

        $this->travel(self::DECAY_SECONDS + 1)->seconds();

        $this->assertFalse(
            $this->limiter->requestIsLimited(self::EMAIL)
        );

        $this->travelBack();
    }

    public function test_recovery_verification_limit_expires(): void
    {
        $this->exhaustVerificationAllowance(self::EMAIL);

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->travel(self::DECAY_SECONDS - 1)->seconds();

        $this->assertTrue(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->travelBack();

        $this->travel(self::DECAY_SECONDS + 1)->seconds();

        $this->assertFalse(
            $this->limiter->verificationIsLimited(self::EMAIL)
        );

        $this->travelBack();
    }

    public function test_rate_limiter_keys_do_not_contain_raw_email_addresses(): void
    {
        $this->assertStringNotContainsString(
            self::EMAIL,
            $this->limiter->requestKey(self::EMAIL)
        );

        $this->assertStringNotContainsString(
            self::EMAIL,
            $this->limiter->verificationKey(self::EMAIL)
        );

        $this->assertNotSame(
            $this->limiter->requestKey(self::EMAIL),
            $this->limiter->verificationKey(self::EMAIL)
        );
    }

    private function exhaustRequestAllowance(string $email): void
    {
        for ($attempt = 0; $attempt < self::MAX_REQUESTS; $attempt++) {
            $this->limiter->recordRequest($email);
        }
    }

    private function exhaustVerificationAllowance(string $email): void
    {
        for ($attempt = 0; $attempt < self::MAX_VERIFICATIONS; $attempt++) {
            $this->limiter->recordVerification($email);
        }
    }

    private function clearCounters(): void
    {
        foreach ([self::EMAIL, self::OTHER_EMAIL] as $email) {
            RateLimiter::clear(
                $this->limiter->requestKey($email)
            );

            RateLimiter::clear(
                $this->limiter->verificationKey($email)
            );
        }
    }
}
