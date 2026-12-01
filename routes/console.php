<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('elsewhere.registration_recovery_enabled', false)) {
    Schedule::command('registration:recover-failed --apply')
        ->everyFifteenMinutes()
        ->withoutOverlapping();
}