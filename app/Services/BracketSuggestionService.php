<?php

namespace App\Services;

use App\Enums\DeckZone;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\OracleCard;

/**
 * Compute a minimum-bracket suggestion for a deck based on the
 * deterministic axes of the Commander Brackets we can actually read from
 * card data: mass land denial (MLD), the count of Game Changers and the
 * count of those in the Permanent Fast Mana category
 * ({@see OracleCard::PERMANENT_FAST_MANA}).
 *
 * The turns of setup, two-card combos and intended extra turns are left
 * out — they require playtesting data or combo curation we explicitly
 * chose not to maintain. The suggestion is therefore a *floor*, not a
 * definitive bracket. Surfaced as a hint under the bracket dropdown, never
 * as a forced value; /help/brackets explains the rest.
 *
 * Each axis has its own floor; the suggestion is the highest of them:
 *   - mld: any MLD card → 5 (every lower bracket forbids it)
 *   - game_changers: 1 to 3 → 3, 4 to 6 → 4, more → 5
 *   - fast_mana: 1 to 3 → 4 (bracket 3 allows none), more → 5
 * The reason named is the first axis, in that order, that reaches it.
 * Nothing on any axis → no suggestion (null).
 *
 * Only the cards the deck plays count: the main deck, the command zone and
 * the companion. Sideboard and maybeboard cards are not in the deck.
 */
class BracketSuggestionService
{
    /** Game Changers bracket 3 allows. */
    public const BRACKET_3_GAME_CHANGERS = 3;

    /** Game Changers bracket 4 allows. */
    public const BRACKET_4_GAME_CHANGERS = 6;

    /** Permanent Fast Mana Game Changers bracket 4 allows, among its Game Changers. */
    public const BRACKET_4_FAST_MANA = 3;

    /**
     * @return array{minimum: int, reason: 'mld'|'game_changers'|'fast_mana', game_changers: int, fast_mana: int, mld: int}|null
     */
    public static function suggest(Deck $deck): ?array
    {
        $oracleIds = $deck->deckCards
            ->filter(fn (DeckCard $deckCard): bool => in_array($deckCard->zone, [DeckZone::Main, DeckZone::Command, DeckZone::Companion], true))
            ->pluck('oracle_card_id')
            ->filter()
            ->unique()
            ->values();

        if ($oracleIds->isEmpty()) {
            return null;
        }

        $cards = OracleCard::query()
            ->whereIn('id', $oracleIds)
            ->get(['id', 'name', 'game_changer', 'mld']);

        $counts = [
            'game_changers' => $cards->where('game_changer', true)->count(),
            'fast_mana' => $cards->filter(fn (OracleCard $card): bool => $card->isPermanentFastMana())->count(),
            'mld' => $cards->where('mld', true)->count(),
        ];

        $floors = array_filter([
            'mld' => $counts['mld'] > 0 ? 5 : null,
            'game_changers' => match (true) {
                $counts['game_changers'] > self::BRACKET_4_GAME_CHANGERS => 5,
                $counts['game_changers'] > self::BRACKET_3_GAME_CHANGERS => 4,
                $counts['game_changers'] > 0 => 3,
                default => null,
            },
            'fast_mana' => match (true) {
                $counts['fast_mana'] > self::BRACKET_4_FAST_MANA => 5,
                $counts['fast_mana'] > 0 => 4,
                default => null,
            },
        ]);

        if ($floors === []) {
            return null;
        }

        $minimum = max($floors);

        return [
            'minimum' => $minimum,
            'reason' => array_search($minimum, $floors, true),
            ...$counts,
        ];
    }
}
