<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ends a user's sessions on other devices after their credentials change.
 *
 * Sessions live in the database (`config/session.php`), each row tagged with
 * the user id it belongs to, so ending a session is deleting its row. With
 * any other driver there is nothing to look a user's sessions up by, and
 * this is a no-op. A "remember me" cookie survives this unless the caller
 * also rotates the user's `remember_token`.
 */
class UserSessions
{
    /**
     * Delete every session of the user except the one named.
     */
    public static function endAllExcept(User $user, ?string $keepSessionId = null): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($keepSessionId !== null, fn ($query) => $query->where('id', '!=', $keepSessionId))
            ->delete();
    }
}
