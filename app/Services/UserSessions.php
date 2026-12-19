<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A user's sessions on their devices: listing them, and ending them — after their credentials
 * change, or from the dashboard's "Signed-in devices".
 *
 * Sessions live in the database (`config/session.php`), each row tagged with the user id it
 * belongs to, so ending a session is deleting its row. With any other driver there is nothing to
 * look a user's sessions up by: the list is empty and ending one is a no-op.
 *
 * A "remember me" cookie outlives its session — it signs the device straight back in — so ending
 * sessions on purpose goes through {@see forgetRememberedDevices()}. Laravel keeps one remember token
 * per user, so that voids every device's cookie at once: the ones still signed in stay so until
 * their session lapses, then ask for the password. Every sign-out already does the same
 * (`SessionGuard::logout()` cycles the token).
 *
 * A session id never leaves the server: the client names a session by its key ({@see keyOf()}),
 * an HMAC of the id, which is no use to anyone as a session cookie.
 */
class UserSessions
{
    /** How many hex characters of the HMAC a key keeps: 128 bits. */
    public const int KEY_LENGTH = 32;

    /**
     * The opaque name the client gets for a session.
     */
    public static function keyOf(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, self::KEY_LENGTH);
    }

    /**
     * The user's live sessions, this one first, then the most recently active.
     *
     * Live: active within `session.lifetime` — an older row is one the session handler would
     * refuse to read, left over until garbage collection, so it signs nobody in.
     *
     * @return list<array{key: string, ipAddress: ?string, userAgent: ?string, lastActiveAt: string, current: bool}>
     */
    public static function listFor(User $user, ?string $currentSessionId): array
    {
        if (! self::tracked()) {
            return [];
        }

        $oldestLive = now()->subMinutes((int) config('session.lifetime'))->getTimestamp();

        return self::table()
            ->where('user_id', $user->getKey())
            ->where('last_activity', '>=', $oldestLive)
            ->orderByDesc('last_activity')
            ->orderBy('id')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $row): array => [
                'key' => self::keyOf((string) $row->id),
                'ipAddress' => $row->ip_address === null ? null : (string) $row->ip_address,
                'userAgent' => $row->user_agent === null ? null : (string) $row->user_agent,
                'lastActiveAt' => now()->setTimestamp((int) $row->last_activity)->toIso8601String(),
                'current' => $row->id === $currentSessionId,
            ])
            ->sortByDesc('current')
            ->values()
            ->all();
    }

    /**
     * The id of the user's session the key names, unless it is the current one; null when the
     * user has no other session by that key — never one of somebody else's.
     */
    public static function findOtherByKey(User $user, string $key, ?string $currentSessionId): ?string
    {
        if (! self::tracked() || strlen($key) !== self::KEY_LENGTH) {
            return null;
        }

        /** @var ?string */
        return self::table()
            ->where('user_id', $user->getKey())
            ->when($currentSessionId !== null, fn (Builder $query) => $query->where('id', '!=', $currentSessionId))
            ->pluck('id')
            ->first(fn (string $id): bool => hash_equals(self::keyOf($id), $key));
    }

    /**
     * Delete one of the user's sessions.
     */
    public static function end(User $user, string $sessionId): void
    {
        if (! self::tracked()) {
            return;
        }

        self::table()->where('user_id', $user->getKey())->where('id', $sessionId)->delete();
    }

    /**
     * Delete every session of the user except the one named.
     */
    public static function endAllExcept(User $user, ?string $keepSessionId = null): void
    {
        if (! self::tracked()) {
            return;
        }

        self::table()
            ->where('user_id', $user->getKey())
            ->when($keepSessionId !== null, fn (Builder $query) => $query->where('id', '!=', $keepSessionId))
            ->delete();
    }

    /**
     * End sessions and void every "remember me" cookie of the user but this device's.
     *
     * In this order:
     * - Decide whether this device is remembered: its cookie must be this user's and carry the
     *   current token. A stale cookie, left from an earlier "remember me" (perhaps another
     *   user's, on a shared computer), does not count.
     * - Rotate the token, which every cookie carries, before any session ends, so a removed
     *   device cannot sign back in with its cookie in between.
     * - End the sessions (`$endSessions`), while the current session still has its id.
     * - If this device was remembered, sign it in again remembered. That gives it a cookie with
     *   the new token, and also a new session id and CSRF token (`SessionGuard::login()`). A stale
     *   cookie is cleared instead.
     *
     * @param  callable(): void  $endSessions
     */
    public static function forgetRememberedDevices(User $user, Request $request, callable $endSessions): void
    {
        $guard = Auth::guard(config('fortify.guard'));
        $remembered = $guard instanceof SessionGuard ? self::rememberedHere($user, $request, $guard) : null;

        $user->forceFill(['remember_token' => Str::random(60)])->save();
        $endSessions();

        if (! $guard instanceof SessionGuard) {
            return;
        }
        if ($remembered === true) {
            $guard->login($user, remember: true);
        } elseif ($remembered === false) {
            $cookies = $guard->getCookieJar();
            $cookies->queue($cookies->forget($guard->getRecallerName()));
        }
    }

    /**
     * Whether this request's remember cookie is the user's own and still valid; null without one.
     */
    private static function rememberedHere(User $user, Request $request, SessionGuard $guard): ?bool
    {
        $cookie = $request->cookies->get($guard->getRecallerName());
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }

        $recaller = new Recaller($cookie);
        $token = $user->getRememberToken();

        return $recaller->valid()
            && $recaller->id() === (string) $user->getAuthIdentifier()
            && is_string($token) && $token !== ''
            && hash_equals($token, $recaller->token());
    }

    /** Whether sessions are rows this class can find a user's by. */
    private static function tracked(): bool
    {
        return config('session.driver') === 'database';
    }

    private static function table(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }
}
