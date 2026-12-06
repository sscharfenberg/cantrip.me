<?php

namespace App\Companions;

use App\Enums\DeckZone;
use App\Enums\Scryfall\ScryfallCardLayout;
use App\Models\Deck;
use App\Models\DeckCard;
use App\Models\OracleCard;
use App\Models\OracleCardFace;
use Illuminate\Support\Collection;

/**
 * Base class for the deckbuilding restriction attached to each Companion card.
 *
 * Each subclass implements {@see validate()}, scanning the deck's main zone
 * and returning a violation payload when the rule is broken:
 *
 *  - Per-card restrictions (Gyruda, Lurrus, …) return `['card_ids' => [...]]`
 *    so the legality panel can name the offending cards.
 *  - Deck-size restrictions (Yorion) return `['current' => N, 'min' => M]`.
 *  - A clean deck returns `null`.
 *
 * The validator wraps whatever comes back as `type: 'companion_restriction'`
 * with the companion's `messageKey()` so the shape matches the existing
 * DeckValidator violation contract 1-to-1.
 *
 * Scope:
 *  - Command zone, main deck and sideboard ({@see startingDeckCards()});
 *    Yorion's deck-size check counts the main deck plus the commanders, as
 *    DeckValidator's deck-size check does.
 *  - `quantity` only matters for the count-based checks (Yorion, Lutri);
 *    per-card restrictions run once per deck_card row.
 *  - A card is judged by what it is in a deck ({@see deckFaces()}): both
 *    halves of a split card, the front face of everything else.
 *
 * Assumes `deckCards.oracleCard.faces` (and, for Yorion, `commanders`) is
 * already loaded on the deck so this class performs no queries.
 *
 * @phpstan-type CompanionViolation array{card_ids: array<int, string>}|array{current: int, min: int}
 */
abstract class CompanionProfile
{
    /** Card types considered "permanent" for Lurrus / Zirda. */
    protected const PERMANENT_TYPES = ['Artifact', 'Creature', 'Enchantment', 'Land', 'Planeswalker', 'Battle'];

    /**
     * i18n key suffix under `pages.deck.legality.companion_restriction.*`,
     * used by the legality panel to render the right message per companion.
     */
    abstract public function messageKey(): string;

    /**
     * Validate the deck against this companion's restriction.
     *
     * @return CompanionViolation|null
     */
    abstract public function validate(Deck $deck): ?array;

    /**
     * True when adding the given card to the deck would break this
     * companion's rule. Used for the pre-add soft-warning badge in the
     * card search modal. Deck-size-only rules (Yorion) always return
     * false — adding a card only helps a too-small deck. Deck-state
     * rules (Lutri, Umori) currently return the default false — they
     * would need extra deck relations eager-loaded; revisit if the
     * warning proves useful for the others first.
     */
    public function failsAddingCard(Deck $deck, OracleCard $card): bool
    {
        return false;
    }

    /**
     * Deck cards that companion deckbuilding restrictions apply to — the
     * command zone, main deck **and** sideboard.
     *
     * A commander starts the game in the command zone, but it is part of the
     * starting deck the companion's condition speaks of (the companion
     * rulings: "your starting deck, including your commander").
     *
     * Per MTR, a companion's "starting deck" requirement must hold in
     * every game of a match: any card swapped in via the sideboard
     * post-game-1 becomes part of game-2's starting deck, so it has to
     * satisfy the restriction too. We therefore lint maindeck + sideboard
     * together for every per-card profile (Gyruda, Keruga, Obosh,
     * Lurrus, Kaheera, Jegantha, Zirda, Lutri, Umori).
     *
     * Yorion's deck-size check is a separate concern — see
     * {@see mainDeckCards()}.
     *
     * @return Collection<int, DeckCard>
     */
    protected function startingDeckCards(Deck $deck): Collection
    {
        return $deck->deckCards->filter(
            fn (DeckCard $deckCard): bool => $deckCard->zone === DeckZone::Main
                || $deckCard->zone === DeckZone::Side
                || $deckCard->zone === DeckZone::Command
        )->values();
    }

    /**
     * Deck cards in the main zone only — used by Yorion's "deck size at
     * least minDeckSize + 20" check, which counts the maindeck (sideboard
     * doesn't add to starting-deck size, since sideboarding is a 1:1 swap).
     *
     * @return Collection<int, DeckCard>
     */
    protected function mainDeckCards(Deck $deck): Collection
    {
        return $deck->deckCards->filter(
            fn (DeckCard $deckCard): bool => $deckCard->zone === DeckZone::Main
        )->values();
    }

    /**
     * The faces that make up the card while it sits in a deck: both halves of
     * a split card, the front face of everything else. Outside the stack and
     * the battlefield a double-faced card has only its front face's
     * characteristics, a flip card only its unflipped ones and an adventurer
     * only its creature's — so a spell // land MDFC is a nonland card here,
     * and its land back face neither exempts it nor counts as a permanent.
     *
     * @return Collection<int, OracleCardFace>
     */
    protected function deckFaces(OracleCard $card): Collection
    {
        $faces = $card->faces->sortBy('face_index')->values();

        return $card->layout === ScryfallCardLayout::Split ? $faces : $faces->take(1);
    }

    /**
     * Unique card types of the card's deck faces ({@see deckFaces()}), e.g.
     * `['Creature', 'Land']` for Dryad Arbor. Supertypes (Basic, Legendary,
     * Snow, World, Tribal) are stripped; subtypes (everything after the
     * em-dash) are not included.
     *
     * @return array<int, string>
     */
    protected function cardTypes(OracleCard $card): array
    {
        $supertypes = ['Basic', 'Legendary', 'Snow', 'World', 'Ongoing', 'Host', 'Elite'];
        $types = [];

        foreach ($this->deckFaces($card) as $face) {
            $line = (string) ($face->type_line ?? '');
            if ($line === '') {
                continue;
            }
            $left = preg_split('/\s[—–]\s/u', $line, 2)[0];
            foreach (preg_split('/\s+/', trim($left)) ?: [] as $token) {
                if ($token === '' || in_array($token, $supertypes, true)) {
                    continue;
                }
                $types[$token] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * Subtypes of the card's deck faces ({@see deckFaces()}): the segment
     * after the " — " dash in type_line.
     *
     * @return array<int, string>
     */
    protected function subtypes(OracleCard $card): array
    {
        $subtypes = [];

        foreach ($this->deckFaces($card) as $face) {
            $line = (string) ($face->type_line ?? '');
            $parts = preg_split('/\s[—–]\s/u', $line, 2);
            if (! is_array($parts) || count($parts) !== 2) {
                continue;
            }
            foreach (preg_split('/\s+/', trim($parts[1])) ?: [] as $token) {
                if ($token === '') {
                    continue;
                }
                $subtypes[$token] = true;
            }
        }

        return array_keys($subtypes);
    }

    /**
     * True when the card is a land in a deck. Dual-type cards like Dryad
     * Arbor (Land Creature) count as lands here; a spell // land MDFC does
     * not.
     */
    protected function isLand(OracleCard $card): bool
    {
        return in_array('Land', $this->cardTypes($card), true);
    }

    /**
     * True when the card's types include a permanent type (see
     * {@see self::PERMANENT_TYPES}). Instants and sorceries return false.
     */
    protected function isPermanent(OracleCard $card): bool
    {
        return array_intersect(self::PERMANENT_TYPES, $this->cardTypes($card)) !== [];
    }

    /**
     * True when the card is a creature card in a deck.
     */
    protected function isCreature(OracleCard $card): bool
    {
        return in_array('Creature', $this->cardTypes($card), true);
    }

    /**
     * Oracle text of the card's deck faces joined with a line break. Missing
     * text becomes the empty string.
     */
    protected function oracleText(OracleCard $card): string
    {
        return $this->deckFaces($card)
            ->map(fn (OracleCardFace $face): string => (string) ($face->oracle_text ?? ''))
            ->implode("\n");
    }

    /**
     * Mana costs of the card's deck faces, with empty costs filtered out.
     * Cards like "Lightning Bolt" return `['{R}']`, "Fire // Ice" returns
     * `['{1}{R}', '{1}{U}']`, lands return `[]`.
     *
     * @return array<int, string>
     */
    protected function manaCosts(OracleCard $card): array
    {
        return $this->deckFaces($card)
            ->map(fn (OracleCardFace $face): string => (string) ($face->mana_cost ?? ''))
            ->filter(fn (string $cost): bool => $cost !== '')
            ->values()
            ->all();
    }
}
