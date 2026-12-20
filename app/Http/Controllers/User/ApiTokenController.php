<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\ApiTokens\DestroyApiTokenRequest;
use App\Http\Requests\User\ApiTokens\StoreApiTokenRequest;
use App\Models\ApiToken;
use App\Notifications\ApiTokenCreatedNotification;
use App\Services\PublicApi\ApiTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The dashboard's API tokens: make one — the answer carries it in full, the only time it is
 * ever shown — or delete one. JSON, reached with `fetch`, so a lapsed password confirmation
 * comes back as 423 for the section to ask (the passkey section's pattern).
 */
class ApiTokenController extends Controller
{
    /**
     * Make a token and mail the account about it (ApiTokenCreatedNotification): it reads the
     * account's statistics without the password, so nobody may make one silently. A mail that
     * cannot be sent is reported, never shown — the token exists either way.
     */
    public function store(StoreApiTokenRequest $request): JsonResponse
    {
        $user = $request->user();
        ['token' => $token, 'plain' => $plain] = ApiTokens::create($user, $request->string('name')->toString());
        rescue(fn () => $user->notify(new ApiTokenCreatedNotification($token->name)));

        return response()->json([
            'token' => self::row($token),
            'plain' => $plain,
        ], 201);
    }

    public function destroy(DestroyApiTokenRequest $request, ApiToken $apiToken): Response
    {
        $apiToken->delete();

        return response()->noContent();
    }

    /**
     * A token as the dashboard lists it: never the token, its last characters only.
     *
     * @return array{id: string, name: string, hint: string, createdAt: string|null, lastUsedAt: string|null}
     */
    public static function row(ApiToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'hint' => $token->hint,
            'createdAt' => $token->created_at?->toIso8601String(),
            'lastUsedAt' => $token->last_used_at?->toIso8601String(),
        ];
    }
}
