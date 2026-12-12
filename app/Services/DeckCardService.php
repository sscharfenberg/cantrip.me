<?php

namespace App\Services;

use App\Enums\DeckCardRole;
use App\Enums\DeckZone;
use App\Formats\Capabilities\AddCopyFailure;
use App\Models\Deck;
use App\Models\OracleCard;

/**
 * Manages deck card operations that affect the deck itself.
 *
 * Extracted so that both add and remove flows share the same logic
 * for updating derived deck state (e.g. colors).
 */
final class DeckCardService
{
    /** Canonical WUBRG sort order. */
    private const WUBRG = ['W', 'U', 'B', 'R', 'G'];

    /**
     * Recalculate and persist the deck's colors.
     *
     * Commander-like formats (those that enforce color identity) derive
     * colors from the union of color identities of the command zone —
     * commanders and partner. Neither the signature spell nor the companion
     * widens them: each has to fit inside that identity, and
     * {@see DeckValidator} flags one that does not. Other formats derive colors
     * from the union of colored mana symbols in their cards' mana costs,
     * folding in the companion (if set) since it's still cast from outside
     * the deck.
     *
     * Hybrid `{W/U}`, phyrexian `{G/P}`, and monocolored hybrid `{2/W}`
     * all contribute their colored component(s); colorless / generic /
     * variable symbols are ignored.
     */
    /**
     * Why the deck's format refuses `$delta` more copies of `$oracleCard` in
     * the deck, or null when it allows them. Shared by adding a card, "+",
     * and moving copies out of the maybeboard, so all of them enforce the
     * same rules.
     *
     * Copy limits sum every row of the oracle card that is part of the deck
     * (other printings, main deck, sideboard, command zone), so a singleton
     * cannot slip past 1 by being split across printings. The maybeboard is
     * no part of the deck and counts for nothing ({@see DeckZone::isPartOfTheDeck()}).
     * The deck size is not checked: building past the format's maximum and
     * cutting down afterwards is allowed, and DeckValidator reports the
     * oversized deck instead.
     */
    public static function addCopyRefusal(Deck $deck, OracleCard $oracleCard, int $delta): ?AddCopyFailure
    {
        $copiesAfter = (int) $deck->deckCards()
            ->partOfTheDeck()
            ->where('oracle_card_id', $oracleCard->id)
            ->sum('quantity') + $delta;

        $legality = $oracleCard->legalities()->where('format', $deck->format->value)->first()?->legality;

        $result = $deck->format->rules()->canAddCopy($oracleCard, $copiesAfter - 1, $legality);

        return $result->allowed ? null : $result->reason;
    }

    public static function recalculateColors(Deck $deck): void
    {
        if ($deck->format->rules()->enforcesColorIdentity()) {
            self::recalculateColorsFromCommandZone($deck);

            return;
        }

        // Companion is now a deck_card row (zone=companion), so the same
        // single join naturally folds in its mana costs alongside the rest
        // of the deck. The maybeboard is no part of the deck.
        $manaCosts = $deck->deckCards()
            ->where('deck_cards.zone', '!=', DeckZone::Maybe->value)
            ->join('oracle_card_faces', 'deck_cards.oracle_card_id', '=', 'oracle_card_faces.oracle_card_id')
            ->pluck('oracle_card_faces.mana_cost')
            ->all();

        $colors = self::extractColorsFromManaCosts(array_filter($manaCosts));

        $deck->update(['colors' => $colors === '' ? null : $colors]);
    }

    /**
     * Derive deck colors from the union of color identities of the
     * commander and partner rows — the same cards
     * {@see DeckService::setCommandZone} derives them from.
     */
    private static function recalculateColorsFromCommandZone(Deck $deck): void
    {
        $oracleIds = $deck->deckCards()
            ->where('zone', DeckZone::Command->value)
            ->whereIn('role', [DeckCardRole::Commander->value, DeckCardRole::Partner->value])
            ->pluck('oracle_card_id')
            ->all();

        if ($oracleIds === []) {
            $deck->update(['colors' => null]);

            return;
        }

        $identities = OracleCard::query()
            ->whereIn('id', array_values(array_unique($oracleIds)))
            ->pluck('color_identity')
            ->all();

        $present = [];
        foreach ($identities as $identity) {
            if ($identity === null || $identity === '') {
                continue;
            }
            foreach (str_split($identity) as $component) {
                if (in_array($component, self::WUBRG, true)) {
                    $present[$component] = true;
                }
            }
        }

        $colors = implode('', array_filter(self::WUBRG, fn (string $c): bool => isset($present[$c])));

        $deck->update(['colors' => $colors === '' ? null : $colors]);
    }

    /**
     * Collect the colored components present in the given mana cost strings
     * and return them as a canonical WUBRG-ordered string.
     *
     * Input tokens are Scryfall-style `{...}` symbols:
     *
     *  - `{W}`, `{U}`, `{B}`, `{R}`, `{G}` — single colored
     *  - `{W/U}` hybrid — both colors
     *  - `{G/P}` phyrexian — colored component only
     *  - `{2/W}` monocolored hybrid — colored component only
     *  - `{C}`, `{X}`, `{0}`, `{1}`, `{S}`, … — no color contribution
     *
     * @param  iterable<string>  $manaCosts
     */
    public static function extractColorsFromManaCosts(iterable $manaCosts): string
    {
        $present = [];
        foreach ($manaCosts as $cost) {
            if ($cost === '' || $cost === null) {
                continue;
            }
            preg_match_all('/\{([^}]+)}/', $cost, $matches);
            foreach ($matches[1] as $inner) {
                foreach (explode('/', $inner) as $component) {
                    if (in_array($component, self::WUBRG, true)) {
                        $present[$component] = true;
                    }
                }
            }
        }

        return implode('', array_filter(self::WUBRG, fn (string $c): bool => isset($present[$c])));
    }
}
