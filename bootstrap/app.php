<?php

use App\Http\Middleware\RefreshSupabaseSession;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            RefreshSupabaseSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
            'token',
            'token_hash',
            'recovery_code',
            'access_token',
            'refresh_token',
            'client_secret',
            'code_verifier',
            'code',
            'state',
            'invite_code',
            'signup_reservation_token',
        ]);

        $exceptions->render(
            function (
                LockTimeoutException $exception,
                Request $request
            ) {
                $retryRoute = match ($request->route()?->getName()) {
                    'password.request',
                    'password.email' => 'password.request',

                    'password.reset',
                    'password.verify' => 'password.reset',

                    'password.new',
                    'password.update' => 'password.new',

                    'password.cancel' => 'password.reset',

                    default => null,
                };

                if ($retryRoute === null) {
                    return null;
                }

                return response()
                    ->view('pages.auth.recovery-busy', [
                        'retryUrl' => route($retryRoute),
                    ], 503)
                    ->withHeaders([
                        'Retry-After' => '2',
                        'Cache-Control' => 'no-store, private',
                        'Referrer-Policy' => 'no-referrer',
                    ]);
            }
        );
    })->create();
