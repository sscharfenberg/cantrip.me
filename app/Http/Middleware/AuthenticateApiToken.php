<?php

namespace App\Http\Middleware;

use App\Services\PublicApi\ApiTokens;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Every public API request (`/api/v1`) names an API token: `Authorization: Bearer <token>`
 * (ApiTokens). Without one, or with one that is malformed, unknown or deleted, it answers 401
 * with a `WWW-Authenticate` challenge; while the token's account is suspended (ApiViolations),
 * 403. A valid token makes its owner the request's user, whom ThrottlePublicApi counts.
 *
 * Refused requests — without a valid token, or with a suspended account's — count per address:
 * past {@see FAILURES_PER_MINUTE} a minute, the address answers 429 to them for the rest of the
 * minute, so tokens cannot be guessed (not that one of 238 random bits would be) and a suspended
 * account's client that keeps asking is slowed like any other. A working token is never held up
 * by them: the address may be shared (a host's or a cloud's NAT), and another client's mistakes
 * are not its own. Looking the token up first costs nothing for a malformed one (ApiTokens::find)
 * and one indexed lookup otherwise.
 */
class AuthenticateApiToken
{
    /** Refused requests (no valid token, a suspended account) one address may send a minute. */
    public const int FAILURES_PER_MINUTE = 10;

    public const string MISSING = 'This API needs a token, sent as "Authorization: Bearer <token>". Make one on your cantrip.me dashboard.';

    public const string INVALID = 'This token is not valid.';

    public const string SUSPENDED = 'This account is blocked from the API: its requests went over the limits on too many days. It stays blocked until cantrip.me lifts the block.';

    public const string TOO_MANY_FAILURES = 'Too many refused requests from this address.';

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $token = $plain === null || $plain === '' ? null : ApiTokens::find($plain);
        $user = $token?->user;
        if ($token === null || $user === null || $user->api_suspended_at !== null) {
            $failures = 'public-api:failures:'.$request->ip();
            if (RateLimiter::tooManyAttempts($failures, self::FAILURES_PER_MINUTE)) {
                throw new ThrottleRequestsException(self::TOO_MANY_FAILURES, null, ['Retry-After' => RateLimiter::availableIn($failures)]);
            }
            RateLimiter::hit($failures, 60);

            if ($user === null) {
                throw new UnauthorizedHttpException('Bearer realm="cantrip.me"', $plain === null || $plain === '' ? self::MISSING : self::INVALID);
            }
            abort(Response::HTTP_FORBIDDEN, self::SUSPENDED);
        }

        ApiTokens::touch($token);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
