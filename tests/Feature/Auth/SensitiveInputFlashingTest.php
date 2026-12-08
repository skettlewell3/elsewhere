<?php

namespace Tests\Feature\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SensitiveInputFlashingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')
            ->post('/test-sensitive-input', function (Request $request) {
                $request->validate([
                    'required_field' => ['required'],
                ]);

                return response()->noContent();
            });
    }

    public function test_password_fields_are_not_flashed(): void
    {
        $this->assertSensitiveFieldsAreNotFlashed([
            'current_password' => 'synthetic-current-password',
            'password' => 'synthetic-password',
            'password_confirmation' => 'synthetic-password',
        ]);
    }

    public function test_oauth_credentials_are_not_flashed(): void
    {
        $this->assertSensitiveFieldsAreNotFlashed([
            'token' => 'synthetic-token',
            'access_token' => 'synthetic-access-token',
            'refresh_token' => 'synthetic-refresh-token',
            'client_secret' => 'synthetic-client-secret',
            'code_verifier' => 'synthetic-code-verifier',
            'code' => 'synthetic-authorization-code',
            'state' => 'synthetic-state',
        ]);
    }

    public function test_password_recovery_token_is_not_flashed(): void
    {
        $this->assertSensitiveFieldsAreNotFlashed([
            'token_hash' => 'synthetic-recovery-token-hash',
        ]);
    }

    public function test_registration_credentials_are_not_flashed(): void
    {
        $this->assertSensitiveFieldsAreNotFlashed([
            'invite_code' => 'synthetic-invitation-code',
            'signup_reservation_token' => 'synthetic-reservation-token',
        ]);
    }

    private function assertSensitiveFieldsAreNotFlashed(
        array $sensitiveFields
    ): void {
        $response = $this
            ->from('/test-form')
            ->post('/test-sensitive-input', array_merge(
                [
                    'email' => 'test@example.test',
                    'first_name' => 'Test',
                ],
                $sensitiveFields
            ));

        $response->assertRedirect('/test-form');

        $response->assertSessionHasErrors([
            'required_field',
        ]);

        $oldInput = session()->get('_old_input', []);

        foreach ($sensitiveFields as $field => $value) {
            $this->assertArrayNotHasKey(
                $field,
                $oldInput,
                "Sensitive field {$field} was flashed into the session."
            );
        }

        $this->assertSame(
            'test@example.test',
            $oldInput['email'] ?? null
        );

        $this->assertSame(
            'Test',
            $oldInput['first_name'] ?? null
        );
    }
}
