<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PublicApi\PublicStats;
use App\Services\StatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The statistics the decks and collection pages show, as JSON (docs/api.md → Statistics):
 *
 * - `GET /api/v1/stats/account` — the token's own account: its decks, private ones included, and
 *   its collection. The one answer of the API about a single account, and only ever its own.
 * - `GET /api/v1/stats/site` — every deck and collection on cantrip.me together, as the welcome
 *   page shows them; kept {@see SITE_CACHE_SECONDS} per currency, as the welcome page keeps its own.
 *
 * Worth is in the token owner's currency, named in the answer.
 */
class PublicStatsController extends Controller
{
    /** How long the site's statistics are kept, per currency. */
    public const int SITE_CACHE_SECONDS = 300;

    public function account(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return self::answer(PublicStats::of(
            StatsService::forUserDecks($user, collapse: false),
            StatsService::forUserCollection($user, collapse: false),
            $user->currency,
        ));
    }

    public function site(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $currency = $user->currency;

        return self::answer(Cache::remember(
            "public-api.site-stats.{$currency->value}",
            self::SITE_CACHE_SECONDS,
            fn (): array => PublicStats::of(
                StatsService::forSiteDecks($user, collapse: false),
                StatsService::forSiteCollection($user, collapse: false),
                $currency,
            ),
        ));
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private static function answer(array $stats): JsonResponse
    {
        return response()->json(['data' => $stats], options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
