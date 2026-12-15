/** Copies of one printing owned: the real cards per finish, and the proxies — every key present, 0 where none. */
export type OwnedCopies = { nonfoil: number; foil: number; etched: number; proxy: number };

/** A single card-image focused defaultCard (front and optional back face). */
export type DefaultCardImage = {
    id: string;
    name: string;
    card_image_0: string | null;
    card_image_1: string | null;
    artist: string | null;
    cn: string;
    finishes: string[];
    set: { name: string; code: string; path: string | null };
    /**
     * Set only by the search-results endpoints, and only on rows where
     * the English oracle name didn't already match every query segment.
     * Carries the printed_name + lang of one translation that explains
     * the match, so the result grid can render a flag + foreign-language
     * name badge. Null/absent everywhere else.
     */
    matched_translation?: { lang: string; name: string } | null;
    /**
     * Copies of this exact printing in the *viewer's* collection, per
     * finish, driving the ownership badge on `CardFaceImage`'s panel. Filled
     * by `CardStackService::ownedAmountsFor`, which returns nothing for a
     * guest, nothing while the collection-integration master switch is
     * off, and nothing for a printing the viewer owns none of — so an
     * object here always means "there is something to show".
     */
    owned?: OwnedCopies | null;
    /**
     * Foreign languages the card's oracle has any translation in.
     * English is implicit (never in the list). Drives the card-stack
     * language picker's narrowing once the user picks a card. Absent
     * outside the card-stack add/edit contexts.
     */
    available_langs?: string[];
};

/**
 * A printing returned by a deck printings endpoint — a DefaultCardImage
 * decorated with whether the user owns a copy outside their deckboxes and
 * whether it's the currently-selected printing for the target slot.
 */
export type DeckPrinting = DefaultCardImage & {
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    in_collection: boolean;
    is_current: boolean;
};
