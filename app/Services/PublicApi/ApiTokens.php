<?php

namespace App\Services\PublicApi;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The public API's tokens: made on the dashboard, shown to their owner once, sent by a server as
 * `Authorization: Bearer <token>` with every request (AuthenticateApiToken).
 *
 * A token is {@see PREFIX} and {@see RANDOM_LENGTH} random letters and digits (`Str::random`,
 * from `random_bytes`) — about 238 bits, which no one guesses. The prefix makes a token that
 * leaked into a repository or a log easy to recognise. Only its SHA-256 is stored: a token this
 * random needs no salt or slow hash, and a copy of the table grants nothing.
 */
class ApiTokens
{
    public const string PREFIX = 'cantrip_';

    public const int RANDOM_LENGTH = 40;

    /** Tokens one account may hold. */
    public const int MAX_PER_USER = 5;

    /** The characters of the token kept to tell it apart on the dashboard. */
    public const int HINT_LENGTH = 4;

    /** How stale `last_used_at` may be before a request writes it again. */
    public const int LAST_USED_RESOLUTION_SECONDS = 60;

    /** What a token looks like; anything else is refused before the database is asked. */
    private const string FORMAT = '/^cantrip_[A-Za-z0-9]{40}$/';

    /**
     * Make a token for the user, and answer it in full — the only time it is known.
     *
     * @return array{token: ApiToken, plain: string}
     */
    public static function create(User $user, string $name): array
    {
        $plain = self::PREFIX.Str::random(self::RANDOM_LENGTH);
        $token = $user->apiTokens()->create([
            'name' => $name,
            'token_hash' => self::hash($plain),
            'hint' => substr($plain, -self::HINT_LENGTH),
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /** The token a request sent, with its owner, or null for one that is malformed or unknown. */
    public static function find(string $plain): ?ApiToken
    {
        if (preg_match(self::FORMAT, $plain) !== 1) {
            return null;
        }

        return ApiToken::query()->with('user')->where('token_hash', self::hash($plain))->first();
    }

    /** Note that the token was used, at most once per {@see LAST_USED_RESOLUTION_SECONDS}. */
    public static function touch(ApiToken $token): void
    {
        if ($token->last_used_at !== null && $token->last_used_at->diffInSeconds(now(), true) < self::LAST_USED_RESOLUTION_SECONDS) {
            return;
        }
        $token->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
