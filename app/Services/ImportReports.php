<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The report of a user's last import, one per kind of import.
 *
 * An import answers with the report page's address instead of the report,
 * so reloading that page shows the report again instead of resending the
 * import. The report waits in the cache, not the session: a report can list
 * thousands of skipped rows, and the session is read on every request. The
 * next import of the same kind replaces it; untouched, it expires.
 */
final class ImportReports
{
    public const COLLECTION = 'collection';

    public const DECK = 'deck';

    private const DAYS_KEPT = 7;

    /**
     * @param  self::COLLECTION|self::DECK  $kind
     * @param  array<string, mixed>  $report
     */
    public static function put(User $user, string $kind, array $report): void
    {
        Cache::put(self::key($user, $kind), $report, now()->addDays(self::DAYS_KEPT));
    }

    /**
     * @param  self::COLLECTION|self::DECK  $kind
     * @return array<string, mixed>|null
     */
    public static function get(User $user, string $kind): ?array
    {
        $report = Cache::get(self::key($user, $kind));

        return is_array($report) ? $report : null;
    }

    private static function key(User $user, string $kind): string
    {
        return "import-report:{$kind}:{$user->id}";
    }
}
