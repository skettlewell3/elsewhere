<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Tests\TestCase;

class RegistrationRecoveryScheduleTest extends TestCase
{
    private bool $recoveryEnabled = false;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';

        $app->afterBootstrapping(
            LoadConfiguration::class,
            function (Application $app): void {
                $app['config']->set(
                    'registration.recovery_enabled',
                    $this->recoveryEnabled
                );
            }
        );

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_recovery_is_not_scheduled_when_disabled(): void
    {
        $this->assertCount(0, $this->recoveryEvents());
    }

    public function test_recovery_is_scheduled_when_enabled(): void
    {
        $this->recoveryEnabled = true;

        $this->refreshApplication();

        $events = $this->recoveryEvents();

        $this->assertCount(1, $events);

        $this->assertSame('*/15 * * * *', $events[0]->expression);
    }

    public function test_scheduled_recovery_prevents_overlapping_executions(): void
    {
        $this->recoveryEnabled = true;

        $this->refreshApplication();

        $events = $this->recoveryEvents();

        $this->assertCount(1, $events);

        $this->assertTrue($events[0]->withoutOverlapping);
    }

    /**
     * @return array<int, Event>
     */
    private function recoveryEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains(
                $event->command ?? '',
                'registration:recover-failed --apply'
            )
        ));
    }
}
