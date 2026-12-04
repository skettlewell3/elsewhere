<?php

use App\Http\Controllers\Api\AuthenticatedIdentityController;
use App\Http\Controllers\Api\OAuthTokenRevocationController;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::post(
    '/auth/revoke',
    OAuthTokenRevocationController::class
)
    ->middleware('throttle:120,1')
    ->name('api.auth.revoke');

Route::middleware([
    'auth:api',
    CheckToken::using('identity:read'),
])->group(function (): void {
    Route::get(
        '/auth/me',
        AuthenticatedIdentityController::class
    )->name('api.auth.me');
});
