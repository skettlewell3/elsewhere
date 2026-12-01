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

class AppReactivationTest extends TestCase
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
         * Reactivation must never use the original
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
        string $status = 'deactivated',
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
        return route('apps.reactivate', [
            'app' => 'perfect10',
        ]);
    }

    private function submitUrl(): string
    {
        return route('apps.reactivate.store', [
            'app' => 'perfect10',
        ]);
    }

    public function test_guest_cannot_view_reactivation_page(): void
    {
        $this->createApp();

        $this->get($this->showUrl())
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_guest_cannot_submit_reactivation(): void
    {
        $this->createApp();

        $this->post($this->submitUrl())
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_deactivated_member_can_view_confirmation(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app);

        $this->get($this->showUrl())
            ->assertOk()
            ->assertSee('Reactivate Perfect10')
            ->assertSee('Restore your app profile')
            ->assertSee('Confirm reactivation');

        $this->assertDatabaseHas('app_memberships', [
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'deactivated',
        ]);
    }

    public function test_deactivated_member_can_reactivate(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);

        $originalId = $original->getKey();

        $originalRegisteredAt = DB::table('app_memberships')
            ->where('app_membership_id', $originalId)
            ->value('registered_at');

        $this->post($this->submitUrl())
            ->assertRedirect(
                route('apps.launch', $app)
            );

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

    public function test_reactivation_allows_subsequent_launch(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app);

        $this->post($this->submitUrl())
            ->assertRedirect(
                route('apps.launch', $app)
            );

        $this->get(route('apps.launch', $app))
            ->assertRedirect(
                'http://localhost:8001/'
            );

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_repeated_reactivation_does_not_duplicate_membership(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership($app);

        $this->post($this->submitUrl())
            ->assertRedirect(
                route('apps.launch', $app)
            );

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'auth_id' => self::AUTH_ID,
            'app_id' => $app->app_id,
            'status' => 'active',
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_active_member_is_redirected_to_launch(): void
    {
        $app = $this->createApp();

        $this->signIn();
        $this->createMembership($app, 'active');

        $this->get($this->showUrl())
            ->assertRedirect(
                route('apps.launch', $app)
            );
    }

    public function test_suspended_member_cannot_reactivate(): void
    {
        $this->assertStatusCannotReactivate(
            'suspended'
        );
    }

    public function test_removed_member_cannot_reactivate(): void
    {
        $this->assertStatusCannotReactivate(
            'removed'
        );
    }

    public function test_pending_member_cannot_reactivate(): void
    {
        $this->assertStatusCannotReactivate(
            'pending'
        );
    }

    public function test_active_member_cannot_repeat_reactivation(): void
    {
        $this->assertStatusCannotReactivate(
            'active'
        );
    }

    private function assertStatusCannotReactivate(
        string $status
    ): void {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership(
            $app,
            $status
        );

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

    public function test_unregistered_user_cannot_reactivate(): void
    {
        $this->createApp();

        $this->signIn();

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseCount('app_memberships', 0);
    }

    public function test_user_cannot_reactivate_another_users_membership(): void
    {
        $app = $this->createApp();

        $this->createUser(self::OTHER_AUTH_ID);

        $original = $this->createMembership(
            $app,
            'deactivated',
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
            'status' => 'deactivated',
        ]);

        $this->assertDatabaseCount('app_memberships', 1);
    }

    public function test_unregistered_deactivated_membership_cannot_reactivate(): void
    {
        $app = $this->createApp();

        $this->signIn();

        $original = $this->createMembership(
            $app,
            'deactivated',
            self::AUTH_ID,
            false
        );

        $this->get($this->showUrl())
            ->assertRedirect(route('discover'));

        $this->post($this->submitUrl())
            ->assertRedirect(route('discover'));

        $this->assertDatabaseHas('app_memberships', [
            'app_membership_id' => $original->getKey(),
            'status' => 'deactivated',
            'registered_at' => null,
        ]);
    }

    public function test_unavailable_application_cannot_reactivate(): void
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
            'status' => 'deactivated',
        ]);
    }

    public function test_unknown_application_returns_404(): void
    {
        $this->signIn();

        $this->get(route('apps.reactivate', [
            'app' => 'unknown-application',
        ]))->assertNotFound();

        $this->post(route('apps.reactivate.store', [
            'app' => 'unknown-application',
        ]))->assertNotFound();
    }
}
