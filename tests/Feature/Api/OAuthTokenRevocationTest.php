<?php

namespace Tests\Feature\Api;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptTrait;
use Tests\TestCase;

class OAuthTokenRevocationTest extends TestCase
{
    use CryptTrait;

    private const AUTH_ID =
        '11111111-1111-4111-8111-111111111111';

    private const OTHER_AUTH_ID =
        'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const CLIENT_ID =
        '22222222-2222-4222-8222-222222222222';

    private const OTHER_CLIENT_ID =
        '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(
            'sqlite',
            DB::getDriverName()
        );

        $this->assertSame(
            ':memory:',
            DB::connection()->getDatabaseName()
        );

        config()->set([
            'passport.connection' => null,
            'ecosystem.perfect10_client_id' => self::CLIENT_ID,
        ]);

        $this->setEncryptionKey(
            Passport::tokenEncryptionKey(
                app('encrypter')
            )
        );

        $this->createTestTables();

        $this->createClient(self::CLIENT_ID);
        $this->createClient(self::OTHER_CLIENT_ID);
    }

    private function createTestTables(): void
    {
        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('secret')->nullable();
            $table->boolean('revoked')->default(false);
            $table->timestamps();
        });

        Schema::create('oauth_access_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->uuid('user_id')->nullable();
            $table->uuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });

        Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
    }

    private function createClient(string $clientId): void
    {
        DB::table('oauth_clients')->insert([
            'id' => $clientId,
            'name' => 'Test OAuth client',
            'secret' => null,
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTokenPair(
        string $clientId = self::CLIENT_ID,
        string $authId = self::AUTH_ID,
        bool $expiredAccessToken = false,
        bool $expiredRefreshToken = false
    ): array {
        $accessTokenId = bin2hex(random_bytes(40));
        $refreshTokenId = bin2hex(random_bytes(40));

        $accessExpiry = $expiredAccessToken
            ? now()->subHour()
            : now()->addMinutes(15);

        $refreshExpiry = $expiredRefreshToken
            ? now()->subDay()
            : now()->addDays(7);

        DB::table('oauth_access_tokens')->insert([
            'id' => $accessTokenId,
            'user_id' => $authId,
            'client_id' => $clientId,
            'name' => null,
            'scopes' => json_encode(['identity:read']),
            'revoked' => false,
            'expires_at' => $accessExpiry,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('oauth_refresh_tokens')->insert([
            'id' => $refreshTokenId,
            'access_token_id' => $accessTokenId,
            'revoked' => false,
            'expires_at' => $refreshExpiry,
        ]);

        $payload = [
            'client_id' => $clientId,
            'refresh_token_id' => $refreshTokenId,
            'access_token_id' => $accessTokenId,
            'scopes' => ['identity:read'],
            'user_id' => $authId,
            'expire_time' => $refreshExpiry->timestamp,
        ];

        return [
            'access_token_id' => $accessTokenId,
            'refresh_token_id' => $refreshTokenId,
            'payload' => $payload,
            'credential' => $this->encrypt(
                json_encode($payload, JSON_THROW_ON_ERROR)
            ),
        ];
    }

    private function revokeCredential(
        string $credential,
        string $clientId = self::CLIENT_ID
    ) {
        return $this->postJson(
            route('api.auth.revoke'),
            [
                'client_id' => $clientId,
                'token' => $credential,
                'token_type_hint' => 'refresh_token',
            ]
        );
    }

    private function assertPairRevoked(array $pair): void
    {
        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => $pair['access_token_id'],
            'revoked' => true,
        ]);

        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'id' => $pair['refresh_token_id'],
            'revoked' => true,
        ]);
    }

    private function assertPairActive(array $pair): void
    {
        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => $pair['access_token_id'],
            'revoked' => false,
        ]);

        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'id' => $pair['refresh_token_id'],
            'revoked' => false,
        ]);
    }

    public function test_valid_refresh_credential_revokes_both_tokens(): void
    {
        $pair = $this->createTokenPair();

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairRevoked($pair);
    }

    public function test_expired_access_token_does_not_prevent_revocation(): void
    {
        $pair = $this->createTokenPair(
            expiredAccessToken: true
        );

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairRevoked($pair);
    }

    public function test_expired_refresh_credential_can_be_revoked(): void
    {
        $pair = $this->createTokenPair(
            expiredAccessToken: true,
            expiredRefreshToken: true
        );

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairRevoked($pair);
    }

    public function test_repeated_revocation_is_idempotent(): void
    {
        $pair = $this->createTokenPair();

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairRevoked($pair);
    }

    public function test_tampered_refresh_credential_cannot_revoke_tokens(): void
    {
        $pair = $this->createTokenPair();

        $credential = $pair['credential'];

        $credential[20] = $credential[20] === 'a'
            ? 'b'
            : 'a';

        $this->revokeCredential($credential)
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_invalid_refresh_credential_cannot_revoke_tokens(): void
    {
        $pair = $this->createTokenPair();

        $this->revokeCredential('invalid-refresh-credential')
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_incorrect_client_cannot_revoke_tokens(): void
    {
        $pair = $this->createTokenPair();

        $this->revokeCredential(
            $pair['credential'],
            self::OTHER_CLIENT_ID
        )->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_token_issued_to_another_client_cannot_be_revoked(): void
    {
        $pair = $this->createTokenPair(
            clientId: self::OTHER_CLIENT_ID
        );

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_revocation_preserves_other_sessions_for_same_user(): void
    {
        $currentPair = $this->createTokenPair();
        $otherPair = $this->createTokenPair();

        $this->revokeCredential($currentPair['credential'])
            ->assertOk();

        $this->assertPairRevoked($currentPair);
        $this->assertPairActive($otherPair);
    }

    public function test_revocation_preserves_other_users_tokens(): void
    {
        $currentPair = $this->createTokenPair();

        $otherPair = $this->createTokenPair(
            authId: self::OTHER_AUTH_ID
        );

        $this->revokeCredential($currentPair['credential'])
            ->assertOk();

        $this->assertPairRevoked($currentPair);
        $this->assertPairActive($otherPair);
    }

    public function test_revocation_preserves_other_applications_tokens(): void
    {
        $currentPair = $this->createTokenPair();

        $otherPair = $this->createTokenPair(
            clientId: self::OTHER_CLIENT_ID
        );

        $this->revokeCredential($currentPair['credential'])
            ->assertOk();

        $this->assertPairRevoked($currentPair);
        $this->assertPairActive($otherPair);
    }

    public function test_mismatched_token_pair_cannot_be_revoked(): void
    {
        $firstPair = $this->createTokenPair();
        $secondPair = $this->createTokenPair();

        $payload = $firstPair['payload'];

        $payload['refresh_token_id'] =
            $secondPair['refresh_token_id'];

        $credential = $this->encrypt(
            json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->revokeCredential($credential)
            ->assertOk();

        $this->assertPairActive($firstPair);
        $this->assertPairActive($secondPair);
    }

    public function test_mismatched_user_identity_cannot_revoke_tokens(): void
    {
        $pair = $this->createTokenPair();

        $payload = $pair['payload'];
        $payload['user_id'] = self::OTHER_AUTH_ID;

        $credential = $this->encrypt(
            json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->revokeCredential($credential)
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_confidential_client_cannot_use_public_revocation_endpoint(): void
    {
        $pair = $this->createTokenPair();

        DB::table('oauth_clients')
            ->where('id', self::CLIENT_ID)
            ->update([
                'secret' => 'test-confidential-client-secret',
            ]);

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_revoked_client_can_still_revoke_existing_credentials(): void
    {
        $pair = $this->createTokenPair();

        DB::table('oauth_clients')
            ->where('id', self::CLIENT_ID)
            ->update([
                'revoked' => true,
            ]);

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairRevoked($pair);
    }

    public function test_missing_client_configuration_prevents_revocation(): void
    {
        $pair = $this->createTokenPair();

        config()->set(
            'ecosystem.perfect10_client_id',
            null
        );

        $this->revokeCredential($pair['credential'])
            ->assertOk();

        $this->assertPairActive($pair);
    }

    public function test_missing_refresh_credential_is_rejected(): void
    {
        $this->postJson(
            route('api.auth.revoke'),
            [
                'client_id' => self::CLIENT_ID,
                'token_type_hint' => 'refresh_token',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_unsupported_token_type_is_rejected(): void
    {
        $pair = $this->createTokenPair();

        $this->postJson(
            route('api.auth.revoke'),
            [
                'client_id' => self::CLIENT_ID,
                'token' => $pair['credential'],
                'token_type_hint' => 'access_token',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token_type_hint']);

        $this->assertPairActive($pair);
    }

    public function test_revocation_response_prevents_caching(): void
    {
        $pair = $this->createTokenPair();

        $response = $this->revokeCredential(
            $pair['credential']
        );

        $response->assertOk()
            ->assertHeader('Pragma', 'no-cache');

        $this->assertStringContainsString(
            'no-store',
            $response->headers->get('Cache-Control')
        );
    }

    public function test_revocation_endpoint_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 120; $attempt++) {
            $this->revokeCredential('invalid-credential')
                ->assertOk();
        }

        $this->revokeCredential('invalid-credential')
            ->assertStatus(429);
    }
}
