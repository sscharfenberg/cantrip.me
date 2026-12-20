<?php

namespace App\Services\PublicApi;

use App\Enums\Currency;

/**
 * The statistics the public API answers (PublicStatsController), field by field in docs/api.md —
 * change both together. Built from what StatsService gives the decks and collection pages and the
 * welcome page, uncollapsed: every format, container type and card type with its own count, none
 * folded into an "other" slice.
 *
 * `decks.card_types` only for an account: across every deck on the site it would read every deck's
 * cards on each refresh of the cache, for a figure no page shows.
 *
 * Left out: the collection modes (the app's own way of tracking a deck against the collection,
 * meaningless elsewhere) and each deck's average mana value, which would name the account's private
 * decks.
 */
class PublicStats
{
    /**
     * @param  array<string, mixed>  $decks  StatsService::forUserDecks or forSiteDecks.
     * @param  array<string, mixed>  $collection  StatsService::forUserCollection or forSiteCollection.
     * @return array<string, mixed>
     */
    public static function of(array $decks, array $collection, Currency $currency): array
    {
        /** @var list<array{code: string, name: string, count: int}> $topSets */
        $topSets = $collection['topSets'];
        /** @var array{name: string, price: float, printingsOwned: int}|null $valuable */
        $valuable = $collection['mostValuableCard'];
        /** @var array{name: string, owned: int, printingsOwned: int}|null $owned */
        $owned = $collection['mostOwnedCard'];

        return [
            'currency' => $currency->value,
            'decks' => [
                'total' => $decks['totalDecks'],
                'worth' => [
                    'total' => $decks['totalWorth'],
                    'average' => $decks['avgWorth'],
                    'median' => $decks['medianWorth'],
                ],
                'formats' => self::sorted($decks['formats']),
                'states' => $decks['states'],
                'colors' => $decks['colors'],
                ...(isset($decks['types']) ? ['card_types' => self::sorted($decks['types'])] : []),
            ],
            'collection' => [
                'cards' => $collection['totalCards'],
                'unique_cards' => $collection['uniqueCards'],
                'containers' => $collection['containers'],
                'worth' => round((float) $collection['totalPrice'], 2),
                'container_types' => self::sorted($collection['containerTypes']),
                'rarities' => $collection['rarities'],
                'top_sets' => array_map(fn (array $set): array => [
                    'code' => $set['code'],
                    'name' => $set['name'],
                    'cards' => $set['count'],
                ], $topSets),
                'most_valuable_card' => $valuable === null ? null : [
                    'name' => $valuable['name'],
                    'price' => round($valuable['price'], 2),
                    'printings_owned' => $valuable['printingsOwned'],
                ],
                'most_owned_card' => $owned === null ? null : [
                    'name' => $owned['name'],
                    'copies' => $owned['owned'],
                    'printings_owned' => $owned['printingsOwned'],
                ],
            ],
        ];
    }

    /**
     * Counts by key, most first, then by key — the same order whatever order the database
     * returned them in.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private static function sorted(array $counts): array
    {
        uksort($counts, fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return $counts;
    }
}
