<?php

namespace App\Services\Apps;

use App\Models\AccountUser;
use App\Models\App;
use App\Models\AppMembership;
use DomainException;

class AppReactivationService
{
    public function reactivate(
        AccountUser $user,
        App $app
    ): AppMembership {
        if ($app->status !== 'active') {
            throw new DomainException(
                'This application is not currently available.'
            );
        }

        /*
         * Only previously registered, voluntarily
         * deactivated memberships can be reactivated.
         *
         * The conditional update also prevents a concurrent
         * suspension or administrative removal from being
         * overwritten.
         */
        $updated = AppMembership::query()
            ->where('auth_id', $user->auth_id)
            ->where('app_id', $app->app_id)
            ->where('status', 'deactivated')
            ->whereNotNull('registered_at')
            ->update([
                'status' => 'active',
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new DomainException(
                'This application membership cannot be reactivated.'
            );
        }

        $membership = AppMembership::query()
            ->where('auth_id', $user->auth_id)
            ->where('app_id', $app->app_id)
            ->first();

        if ($membership?->status !== 'active') {
            throw new DomainException(
                'Application membership reactivation could not be confirmed.'
            );
        }

        return $membership;
    }
}
