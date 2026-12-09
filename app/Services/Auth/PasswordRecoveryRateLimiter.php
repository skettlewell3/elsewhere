<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PasswordRecoveryRateLimiter
{
    private const MAX_REQUESTS = 5;

    private const REQUEST_DECAY_SECONDS = 600;

    private const MAX_VERIFICATIONS = 10;

    private const VERIFICATION_DECAY_SECONDS = 600;

    public function requestKey(string $email): string
    {
        return 'password-recovery:requests:'.$this->emailHash($email);
    }

    public function verificationKey(string $email): string
    {
        return 'password-recovery:verifications:'.$this->emailHash($email);
    }

    public function requestIsLimited(string $email): bool
    {
        return RateLimiter::tooManyAttempts(
            $this->requestKey($email),
            self::MAX_REQUESTS
        );
    }

    public function verificationIsLimited(string $email): bool
    {
        return RateLimiter::tooManyAttempts(
            $this->verificationKey($email),
            self::MAX_VERIFICATIONS
        );
    }

    public function recordRequest(string $email): void
    {
        RateLimiter::hit(
            $this->requestKey($email),
            self::REQUEST_DECAY_SECONDS
        );
    }

    public function recordVerification(string $email): void
    {
        RateLimiter::hit(
            $this->verificationKey($email),
            self::VERIFICATION_DECAY_SECONDS
        );
    }

    public function requestRetryAfter(string $email): int
    {
        return RateLimiter::availableIn(
            $this->requestKey($email)
        );
    }

    public function verificationRetryAfter(string $email): int
    {
        return RateLimiter::availableIn(
            $this->verificationKey($email)
        );
    }

    public function clearVerifications(string $email): void
    {
        RateLimiter::clear(
            $this->verificationKey($email)
        );
    }

    private function emailHash(string $email): string
    {
        return hash(
            'sha256',
            Str::lower(trim($email))
        );
    }
}
