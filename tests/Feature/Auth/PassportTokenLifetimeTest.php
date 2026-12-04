<?php

namespace Tests\Feature\Auth;

use Carbon\CarbonInterval;
use Laravel\Passport\Passport;
use Tests\TestCase;

class PassportTokenLifetimeTest extends TestCase
{
    public function test_access_tokens_expire_after_fifteen_minutes(): void
    {
        $this->assertEquals(
            900,
            CarbonInterval::instance(
                Passport::tokensExpireIn()
            )->totalSeconds
        );
    }

    public function test_refresh_tokens_expire_after_seven_days(): void
    {
        $this->assertEquals(
            604800,
            CarbonInterval::instance(
                Passport::refreshTokensExpireIn()
            )->totalSeconds
        );
    }

    public function test_personal_access_tokens_expire_after_twenty_four_hours(): void
    {
        $this->assertEquals(
            86400,
            CarbonInterval::instance(
                Passport::personalAccessTokensExpireIn()
            )->totalSeconds
        );
    }
}
