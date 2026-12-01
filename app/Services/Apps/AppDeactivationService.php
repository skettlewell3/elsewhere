<?php

namespace App\Services\Apps;

use App\Models\AccountUser;
use App\Models\App;
use App\Models\AppMembership;
use DomainException;

class AppDeactivationService
{
    public function deactivate(
        AccountUser $user,
        App $app
    ): AppMembership {
        if ($app->status !== 'active') {
            throw new DomainException(
                'This application is not currently available.'
            );
        }

        /*
         * Only active memberships can be voluntarily
         * deactivated.
         *
         * The conditional update prevents a concurrent
         * suspension or administrative removal from
         * being overwritten.
         */
        $updated = AppMembership::query()
            ->where('auth_id', $user->auth_id)
            ->where('app_id', $app->app_id)
            ->where('status', 'active')
            ->whereNotNull('registered_at')
            ->update([
                'status' => 'deactivated',
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new DomainException(
                'This application membership cannot be deactivated.'
            );
        }

        $membership = AppMembership::query()
            ->where('auth_id', $user->auth_id)
            ->where('app_id', $app->app_id)
            ->first();

        if ($membership?->status !== 'deactivated') {
            throw new DomainException(
                'Application membership deactivation could not be confirmed.'
            );
        }

        return $membership;
    }
}
