<?php

namespace App\Providers;

use App\Models\Passport\Client;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

        $this->configurePasswordRecoveryRateLimits();
    }

    private function configurePasswordRecoveryRateLimits(): void
    {
        RateLimiter::for(
            'password-recovery-request',
            function (Request $request): Limit {
                return Limit::perMinutes(10, 10)
                    ->by((string) $request->ip())
                    ->response(
                        fn (Request $request, array $headers) => $this->passwordRecoveryLimitResponse(
                            $request,
                            $headers,
                            'password.request',
                            'Too many recovery requests.'
                        )
                    );
            }
        );

        RateLimiter::for(
            'password-recovery-verify',
            function (Request $request): Limit {
                return Limit::perMinute(20)
                    ->by((string) $request->ip())
                    ->response(
                        fn (Request $request, array $headers) => $this->passwordRecoveryLimitResponse(
                            $request,
                            $headers,
                            'password.reset',
                            'Too many recovery attempts.'
                        )
                    );
            }
        );

        RateLimiter::for(
            'password-recovery-update',
            function (Request $request): Limit {
                return Limit::perMinute(20)
                    ->by((string) $request->ip())
                    ->response(
                        fn (Request $request, array $headers) => $this->passwordRecoveryLimitResponse(
                            $request,
                            $headers,
                            'password.new',
                            'Too many password update attempts.'
                        )
                    );
            }
        );
    }

    private function passwordRecoveryLimitResponse(
        Request $request,
        array $headers,
        string $routeName,
        string $message
    ): RedirectResponse {
        $seconds = max(
            1,
            (int) ($headers['Retry-After'] ?? 60)
        );

        $retryAfter = $seconds >= 60
            ? (int) ceil($seconds / 60).' minute(s)'
            : $seconds.' second(s)';

        $email = $request->input('email');

        $input = [];

        if (
            is_string($email)
            && strlen($email) <= 254
            && filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $input['email'] = strtolower(trim($email));
        }

        return redirect()
            ->route($routeName)
            ->withInput($input)
            ->withErrors([
                'recovery' => $message
                    .' Please try again in approximately '
                    .$retryAfter.'.',
            ])
            ->withHeaders($headers);
    }
}
