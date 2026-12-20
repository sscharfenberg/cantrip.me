<?php

namespace App\Services\PublicApi;

use App\Models\ApiViolation;
use App\Models\User;
use App\Notifications\ApiAccessSuspendedNotification;
use Illuminate\Support\Facades\Cache;

/**
 * Requests the public API refused for going over its limits (ThrottlePublicApi), and the
 * suspension they lead to.
 *
 * A refused request counts toward its account's row for the day (UTC) — at most one a minute,
 * so a client that keeps sending past its 429s costs a cache lookup, not a write. An account refused
 * on {@see SUSPEND_AFTER_DAYS} different days within {@see WITHIN_DAYS} days — today and the
 * days before — has its API access suspended: every request answers 403 from then on, its owner
 * is mailed, and the dashboard says so. Only `php artisan api:unsuspend` lifts it. The account is
 * suspended, not the token: a new token would otherwise be a way around it.
 */
class ApiViolations
{
    public const int SUSPEND_AFTER_DAYS = 3;

    public const int WITHIN_DAYS = 7;

    /**
     * Count a refused request; suspend the account when it makes the days too many.
     *
     * Only the first refusal of each minute is written, the minute counted from it. The day is
     * part of the key, so the first refusal of a new day is always written.
     */
    public static function record(User $user): void
    {
        $day = now()->utc()->toDateString();
        if (! Cache::add("public-api:violation:{$user->id}:{$day}", true, 60)) {
            return;
        }

        $violation = ApiViolation::query()->firstOrCreate(
            ['user_id' => $user->id, 'day' => $day],
            ['refused_minutes' => 0],
        );
        $violation->increment('refused_minutes');

        if ($violation->wasRecentlyCreated && $user->api_suspended_at === null && self::repeated($user)) {
            self::suspend($user);
        }
    }

    /** Whether the account went over the limits on enough days lately to be suspended. */
    public static function repeated(User $user): bool
    {
        return ApiViolation::query()
            ->where('user_id', $user->id)
            ->where('day', '>', now()->utc()->subDays(self::WITHIN_DAYS)->toDateString())
            ->count() >= self::SUSPEND_AFTER_DAYS;
    }

    private static function suspend(User $user): void
    {
        $user->forceFill(['api_suspended_at' => now()])->saveQuietly();
        rescue(fn () => $user->notify(new ApiAccessSuspendedNotification));
    }

    /**
     * Lift the suspension, and forget the days that led to it, so the next refused request does
     * not suspend the account again at once.
     */
    public static function lift(User $user): void
    {
        $user->forceFill(['api_suspended_at' => null])->saveQuietly();
        ApiViolation::query()->where('user_id', $user->id)->delete();
    }
}
