<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\PublicApi\ApiViolations;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public API's limits, per account — all of its tokens together, so a second token buys no
 * more: {@see PER_MINUTE} requests a minute and {@see PER_DAY} a day, the day a calendar day in
 * UTC. Every request a valid token makes counts, whatever it answers: a 304, a 404 too.
 *
 * Each answer names the day's limit (`X-RateLimit-Limit`, `-Remaining`, and `-Reset`, the Unix
 * time of the next UTC midnight). A request past either limit answers 429 with `Retry-After`,
 * and is recorded (ApiViolations): an account that goes over on three days within a week loses
 * its API access.
 */
class ThrottlePublicApi
{
    public const int PER_MINUTE = 60;

    public const int PER_DAY = 120;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $now = Carbon::now('UTC');
        $nextMidnight = $now->copy()->addDay()->startOfDay();
        $minute = 'public-api:minute:'.$user->id;
        $day = 'public-api:day:'.$user->id.':'.$now->toDateString();

        $overMinute = RateLimiter::tooManyAttempts($minute, self::PER_MINUTE);
        $overDay = RateLimiter::tooManyAttempts($day, self::PER_DAY);
        if ($overMinute || $overDay) {
            ApiViolations::record($user);

            throw new ThrottleRequestsException(self::tooMany(), null, [
                ...self::headers(0, $nextMidnight),
                'Retry-After' => max(
                    $overMinute ? RateLimiter::availableIn($minute) : 0,
                    $overDay ? RateLimiter::availableIn($day) : 0,
                ),
            ]);
        }

        RateLimiter::hit($minute, 60);
        $used = RateLimiter::hit($day, max(1, $nextMidnight->getTimestamp() - $now->getTimestamp()));

        $response = $next($request);
        $response->headers->add(self::headers(max(0, self::PER_DAY - $used), $nextMidnight));

        return $response;
    }

    public static function tooMany(): string
    {
        return 'Too many requests: the API answers '.self::PER_MINUTE.' a minute and '.self::PER_DAY.' a day per account.';
    }

    /**
     * @return array<string, int>
     */
    private static function headers(int $remaining, Carbon $reset): array
    {
        return [
            'X-RateLimit-Limit' => self::PER_DAY,
            'X-RateLimit-Remaining' => $remaining,
            'X-RateLimit-Reset' => $reset->getTimestamp(),
        ];
    }
}
