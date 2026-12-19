/** What the nightly card data update changed under a finished deck (DeckAlertService). */
export type DeckAlertKind = "banned" | "unbanned" | "game_changer" | "no_longer_game_changer";

export interface DeckAlert {
    id: string;
    kind: DeckAlertKind;
    /** The deck's format, as a Scryfall legality key (`enums.card_formats.*`). */
    format: string;
    card: {
        oracle_card_id: string;
        name: string;
        /** The printing the deck holds the card in — the hover preview. */
        image: string | null;
    };
    created_at: string | null;
}

/** The decks page's alerts: one group per deck, decks by name. */
export interface DeckAlertGroup {
    deck: { id: string; name: string };
    alerts: DeckAlert[];
}
