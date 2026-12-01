<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'ALTER TABLE public.app_memberships
             DROP CONSTRAINT app_memberships_status_check'
        );

        DB::statement(
            "ALTER TABLE public.app_memberships
             ADD CONSTRAINT app_memberships_status_check
             CHECK (status IN (
                 'pending',
                 'active',
                 'suspended',
                 'removed',
                 'deactivated'
             ))"
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'ALTER TABLE public.app_memberships
             DROP CONSTRAINT app_memberships_status_check'
        );

        DB::statement(
            "ALTER TABLE public.app_memberships
             ADD CONSTRAINT app_memberships_status_check
             CHECK (status IN (
                 'pending',
                 'active',
                 'suspended',
                 'removed'
             ))"
        );
    }
};
