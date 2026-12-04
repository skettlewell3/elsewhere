<?php

namespace App\Services\Auth;

use App\Models\Passport\Client;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptTrait;
use SensitiveParameter;

class OAuthTokenRevocationService
{
    use CryptTrait;

    public function revoke(
        string $clientId,
        #[SensitiveParameter]
        string $credential
    ): void {
        $expectedClientId = config(
            'ecosystem.perfect10_client_id'
        );

        if (
            ! is_string($expectedClientId) ||
            $expectedClientId === '' ||
            ! hash_equals($expectedClientId, $clientId)
        ) {
            return;
        }

        $client = Client::query()->find($clientId);

        if (
            $client === null ||
            $client->confidential()
        ) {
            return;
        }

        $this->setEncryptionKey(
            Passport::tokenEncryptionKey(
                app('encrypter')
            )
        );

        try {
            $payload = json_decode(
                $this->decrypt($credential),
                true
            );
        } catch (InvalidArgumentException) {
            return;
        }

        if (! is_array($payload)) {
            return;
        }

        $tokenClientId = $payload['client_id'] ?? null;
        $accessTokenId = $payload['access_token_id'] ?? null;
        $refreshTokenId = $payload['refresh_token_id'] ?? null;
        $userId = $payload['user_id'] ?? null;

        if (
            ! is_string($tokenClientId) ||
            ! hash_equals($clientId, $tokenClientId) ||
            ! $this->validTokenId($accessTokenId) ||
            ! $this->validTokenId($refreshTokenId) ||
            ! is_string($userId) ||
            $userId === ''
        ) {
            return;
        }

        $accessTokenModel = Passport::token();

        $accessTokenModel->getConnection()->transaction(
            function () use (
                $clientId,
                $accessTokenId,
                $refreshTokenId,
                $userId
            ): void {
                $accessToken = Passport::token()
                    ->newQuery()
                    ->whereKey($accessTokenId)
                    ->where('client_id', $clientId)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if ($accessToken === null) {
                    return;
                }

                $refreshToken = Passport::refreshToken()
                    ->newQuery()
                    ->whereKey($refreshTokenId)
                    ->where('access_token_id', $accessTokenId)
                    ->lockForUpdate()
                    ->first();

                if ($refreshToken === null) {
                    return;
                }

                if (! $accessToken->revoked) {
                    if (! $accessToken->revoke()) {
                        throw new \RuntimeException(
                            'Access token revocation failed.'
                        );
                    }
                }

                if (! $refreshToken->revoked) {
                    if (! $refreshToken->revoke()) {
                        throw new \RuntimeException(
                            'Refresh token revocation failed.'
                        );
                    }
                }
            }
        );
    }

    private function validTokenId(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[a-f0-9]{80}\z/', $value) === 1;
    }
}
