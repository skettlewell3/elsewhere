<?php

namespace App\Providers;

use App\Models\Passport\Client;
use Carbon\CarbonInterval;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Passport::useClientModel(Client::class);

        Passport::tokensExpireIn(
            CarbonInterval::minutes(15)
        );

        Passport::refreshTokensExpireIn(
            CarbonInterval::days(7)
        );

        Passport::personalAccessTokensExpireIn(
            CarbonInterval::hours(24)
        );

        Passport::tokensCan([
            'identity:read' => 'Read your Elsewhere account identity',
        ]);

        Passport::authorizationView('auth.oauth.authorise');
    }
}
