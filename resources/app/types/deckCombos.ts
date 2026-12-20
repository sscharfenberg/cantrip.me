/**
 * The deck page's combo section (`GET /api/decks/{deck}/combos`): the combos
 * Commander Spellbook finds in the deck, and those it is one card short of —
 * `App\Services\CommanderSpellbook\DeckCombosService`.
 */

/** A card of a combo, pictured by the deck's printing or, when the deck misses it, the one an add would use. */
export interface DeckComboCard {
    /** Null for a card the app does not know (only in a combo the deck holds). */
    oracle_id: string | null;
    name: string;
    /** Whether the deck plays the card (main deck, command zone or companion). */
    in_deck: boolean;
    /** The printing that pictures the card — the one an add puts in the deck for a missing card. */
    default_card_id: string | null;
    card_image_0: string | null;
    card_image_1: string | null;
}

/** A combo, as Commander Spellbook describes it. Its texts are English. */
export interface DeckCombo {
    /** Commander Spellbook's id, e.g. `742-1295`. */
    id: string;
    /** The combo's page on commanderspellbook.com. */
    url: string;
    cards: DeckComboCard[];
    /** Pieces the combo needs besides its cards ("A creature with power 3 or greater"). */
    requirements: string[];
    /** What the combo produces ("Infinite colorless mana", "Win the game"). */
    produces: string[];
}

/** The answer: the combos the deck holds first, each list most popular first. */
export interface DeckCombosResponse {
    combos: DeckCombo[];
    /** Whether Commander Spellbook knows more combos than the answer holds. */
    more: boolean;
}
