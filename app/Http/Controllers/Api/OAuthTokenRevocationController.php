<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\OAuthTokenRevocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OAuthTokenRevocationController extends Controller
{
    public function __invoke(
        Request $request,
        OAuthTokenRevocationService $revocation
    ): JsonResponse {
        $validated = $request->validate([
            'client_id' => [
                'required',
                'uuid',
            ],
            'token' => [
                'required',
                'string',
                'max:8192',
            ],
            'token_type_hint' => [
                'required',
                'in:refresh_token',
            ],
        ]);

        $revocation->revoke(
            $validated['client_id'],
            $validated['token']
        );

        return response()->json(
            null,
            200,
            [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ]
        );
    }
}
