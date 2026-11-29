<?php

namespace Tests\Feature;

use App\Http\Middleware\RefreshSupabaseSession;
use App\Models\AccountUser;
use App\Models\App;
use App\Models\AppMembership;
use App\Services\Apps\AppEnrolmentService;
use App\Services\Apps\AppProvisionerRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class AppDeactivationTest extends TestCase
{
    private const AUTH_ID =
        '11111111-1111-4111-8111-111111111111';

    private const OTHER_AUTH_ID =
        '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped(
                'These isolated tests require SQLite.'
            );
        }

        $this->withoutMiddleware(
            RefreshSupabaseSession::class
        );

        config()->set('session.driver', 'array');

        config()->set(
            'elsewhere_oauth.perfect10_url',
            'http://localhost:8001'
        );

        $this->createTestTables();

        /*
         * Deactivation must not trigger the initial
         * enrolment or provisioning pipeline.
         */
        $registry = Mockery::mock(
            AppProvisionerRegistry::class
        );

        $registry->shouldNotReceive('resolve');

        $this->app->instance(
            AppProvisionerRegistry::class,
            $registry
        );

        $enrolment = Mockery::mock(
            AppEnrolmentService::class
        );

        $enrolment->shouldNotReceive('enrol');

        $this->app->instance(
            AppEnrolmentService::class,
            $enrolment
        );
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::dropIfExists('app_memberships');
            Schema::dropIfExists('apps');
            Schema::dropIfExists('accounts_users');
        }

        parent::tearDown();
    }

    private function createTestTables(): void
    {
        Schema::create('accounts_users', function (Blueprint $table) {
            $table->uuid('auth_id')->primary();
            $table->uuid('account_id');
            $table->string('username');
            $table->timestamps();
        });

        Schema::create('apps', function (Blueprint $table) {
            $table->id('app_id');
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('category');
            $table->text('description')->nullable();
            $table->string('status')->default('coming_soon');
            $table->timestamps();
        });

        Schema::create('app_memberships', function (Blueprint $table) {
            $table->id('app_membership_id');

            $table->foreignUuid('auth_id')
                ->constrained('accounts_users', 'auth_id');

            $table->foreignId('app_id')
                ->constrained('apps', 'app_id');

            $table->string('status')->default('pending');
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();

            $table->unique(['auth_id', 'app_id']);
        });
    }

    private function createApp(
        string $status = 'active'
    ): App {
        return App::query()->create([
            'slug' => 'perfect10',
            'name' => 'Perfect10',
            'category' => 'Sports',
            'description' => 'Football prediction game.',
            'status' => $status,
        ]);
    }

    private function createUser(
        string $authId = self::AUTH_ID
    ): AccountUser {
        return AccountUser::query()->create([
            'auth_id' => $authId,
            'account_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'username' => $authId === self::AUTH_ID
                ? 'test_player'
                : 'other_player',
        ]);
    }

    private function signIn(
        string $authId = self::AUTH_ID
    ): AccountUser {
        $user = $this->createUser($authId);

        $this->actingAs($user, 'web');

        return $user;
    }

    private function createMembership(
        App $app,
        string $status = 'active',
        string $authId = self::AUTH_ID,
        bool $registered = true
    ): AppMembership {
        return AppMembership::query()->create([
            'auth_id' => $authId,
            'app_id' => $app->app_id,
            'status' => $status,
            'registered_at' => $registered
                ? now()->subDays(7)
                : null,
        ]);
    }

    private function showUrl(): string
    {
        return route('apps.deactivate', [
            'app' => 'perfect10',
        ]);
    }

    private function submitUrl(): string
    {
        return route('apps.deactivate.store', [
            'app' => 'perfect10',
        ]);
    }

    public function test_guest_cannot_view_deactivation_page(): void
    {
        $this->createApp();

        $this->get($this->showUrl())
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_guest_cannot_submit_deactivation(): void
    {
        $this->createApp();

        $this->post($this->submitUrl())
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_active_member_can_view_confirmation_page(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app);

        $this->get($this->showUrl())
            ->assertOk()
            ->assertSee('Deactivate Perfect10')
            ->assertSee('Deactivate your app profile?')
            ->assertSee('Confirm deactivation')
            ->assertSee('Keep my profile active');

        $this->assertDatabaseHas('app_memberships', [
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'active',
        ]);
    }

    public function test_viewing_confirmation_does_not_deactivate(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);

        $this->get($this->showUrl())
            ->assertOk();

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'status' => 'active',
        ]);
    }

    public function test_active_member_can_deactivate(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);
        $originalId = $original->getKey();

        $originalRegisteredAt = DB::table('app_memberships')
            ->where('app_membership_id', $originalId)
            ->value('registered_at');

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'))
            ->assertSessionHas(
                'app_launch_message',
                'Perfect10 profile deactivated. You can reactivate it anytime from Discover.'
            )
            ->assertSessionHas(
                'app_launch_type',
                'success'
            );

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $originalId,
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'deactivated',
        ]);

        $registeredAt = DB::table('app_memberships')
            ->where('app_membership_id', $originalId)
            ->value('registered_at');

        $this->assertSame(
            $originalRegisteredAt,
            $registeredAt
        );

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_deactivated_member_cannot_launch_perfect10(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app);

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->get(route('apps.launch', $app))
            ->assertRedirect(route('discover'))
            ->assertSessionHas(
                'app_launch_message',
                'Your Perfect10 profile is deactivated. It must be reactivated before you can play.'
            );

        $this->assertDatabaseHas('app_memberships', [
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'deactivated',
        ]);
    }

    public function test_deactivated_member_cannot_register_again(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app);

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->get(route('apps.enrol', $app))
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'deactivated',
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_deactivated_member_can_reactivate_original_membership(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);
        $originalId = $original->getKey();

        $originalRegisteredAt = DB::table('app_memberships')
            ->where('app_membership_id', $originalId)
            ->value('registered_at');

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $originalId,
            'status' => 'deactivated',
        ]);

        $this->get(route('apps.reactivate', $app))
            ->assertOk();

        $this->post(route('apps.reactivate.store', $app))
            ->assertRedirect(route('apps.launch', $app));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $originalId,
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'active',
        ]);

        $registeredAt = DB::table('app_memberships')
            ->where('app_membership_id', $originalId)
            ->value('registered_at');

        $this->assertSame(
            $originalRegisteredAt,
            $registeredAt
        );

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_repeated_deactivation_is_rejected(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'))
            ->assertSessionHas(
                'app_launch_message',
                'This application membership cannot be deactivated.'
            );

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'status' => 'deactivated',
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_suspended_member_cannot_deactivate(): void
    {
        $this->assertStatusCannotDeactivate(
            'suspended'
        );
    }

    public function test_removed_member_cannot_deactivate(): void
    {
        $this->assertStatusCannotDeactivate(
            'removed'
        );
    }

    public function test_pending_member_cannot_deactivate(): void
    {
        $this->assertStatusCannotDeactivate(
            'pending'
        );
    }

    public function test_already_deactivated_member_cannot_deactivate_again(): void
    {
        $this->assertStatusCannotDeactivate(
            'deactivated'
        );
    }

    private function assertStatusCannotDeactivate(
        string $status
    ): void {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership(
            $app,
            $status
        );

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => $status,
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_user_without_membership_cannot_deactivate(): void
    {
        $this->createApp();
        $this->signIn();

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_user_cannot_deactivate_another_users_membership(): void
    {
        $app = $this->createApp();

        $this->createUser(self::OTHER_AUTH_ID);

        $original = $this->createMembership(
            $app,
            'active',
            self::OTHER_AUTH_ID
        );

        $this->signIn(self::AUTH_ID);

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'auth_id' => self::OTHER_AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'active',
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_unregistered_active_membership_cannot_deactivate(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership(
            $app,
            'active',
            self::AUTH_ID,
            false
        );

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'status' => 'active',
            'registered_at' => null,
        ]);
    }

    public function test_unavailable_application_cannot_be_deactivated(): void
    {
        $app = $this->createApp('maintenance');

        $this->signIn();

        $original = $this->createMembership($app);

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'status' => 'active',
        ]);
    }

    public function test_unknown_application_returns_404(): void
    {
        $this->signIn();

        $this->get(route('apps.deactivate', [
            'app' => 'unknown-application',
        ]))->assertNotFound();

        $this->post(route('apps.deactivate.store', [
            'app' => 'unknown-application',
        ]))->assertNotFound();
    }
}
