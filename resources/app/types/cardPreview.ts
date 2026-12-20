import type { StackClaim } from "Types/cardStackRow";
import type { OwnedCopies } from "Types/defaultCardImage.ts";

/** One market's price of a printing per finish, null where it has none. */
export type FinishPrices = { nonfoil: number | null; foil: number | null; etched: number | null };

/** A single legality entry for a card format. */
export interface CardLegality {
    format: string;
    legality: string;
}

/** One face's Oracle text; a card with one face has one. */
export interface OracleTextFace {
    /** The face's index: 0 the front, 1 the back, which names the side of a double-faced card's image. */
    face: number;
    name: string;
    text: string;
}

/** A symbol the server knows: the SVG to draw and what it means ("tap this permanent"). */
export interface CardSymbol {
    path: string;
    english: string;
}

/** A single ruling for a card. */
export interface CardRuling {
    source: string;
    published_at: string | null;
    comment: string;
}

/** What a row of the viewer's copies are — the modal marks them as the deck page does. */
export interface CollectionCopyKind {
    finish: "nonfoil" | "foil" | "etched";
    /** A `CardLanguage` code (`en`, `de`, `zhs`, …). */
    language: string;
    proxy: boolean;
}

/** The viewer's copies of the previewed printing in one container, of one kind. */
export interface CollectionSamePrintingEntry extends CollectionCopyKind {
    /** Container name or null when the stack is unsorted. */
    container_name: string | null;
    amount: number;
}

/** The viewer's copies of a *different* printing of the same oracle card in one container, of one kind. */
export interface CollectionOtherPrintingEntry extends CollectionCopyKind {
    default_card_id: string;
    set_code: string | null;
    set_name: string | null;
    set_path: string | null;
    collector_number: string;
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    /** Front-face image URL; the row's thumbnail, with a hover preview of the full card. */
    card_image_0: string | null;
    /** Container name or null when the stack is unsorted. */
    container_name: string | null;
    amount: number;
}

/** Viewer-collection block — present only for authenticated requests. */
export interface CollectionInfo {
    same_printing: CollectionSamePrintingEntry[];
    other_printings: CollectionOtherPrintingEntry[];
}

/**
 * Response shape from the card preview endpoints.
 *
 * Card-level fields (name, images, set, artist, collector_number, price,
 * scryfall_uri, EDHREC link and rank, Oracle text and its symbols, legalities) are returned by both the stack endpoint and
 * the deck-card endpoint. Stack-only fields (`amount`, `condition`,
 * `finish`, `language`, `created_at`, `updated_at`, `total_price`,
 * `claims`) are present only on the stack endpoint and gated by `v-if`
 * in the modal template.
 */
export interface CardPreview {
    name: string;
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    /**
     * Copies of this printing in the viewer's collection, per finish —
     * forwarded onto the face image's ownership badge. Null for a guest,
     * while the collection master switch is off, and when the viewer owns
     * none.
     */
    owned?: OwnedCopies | null;
    card_image_0: string | null;
    card_image_1: string | null;
    set_code: string | null;
    set_name: string | null;
    set_path: string | null;
    collector_number: string;
    artist: string | null;
    price: number;
    /**
     * The printing's market prices — Cardmarket's in euro, TCGplayer's in US
     * dollar, whatever the viewer's currency — per finish, null where it has
     * none.
     */
    prices: Record<"eur" | "usd", FinishPrices>;
    scryfall_uri: string | null;
    /** The card on EDHREC, as Scryfall links it; null where Scryfall has no link. */
    edhrec_uri: string | null;
    /** The card's popularity on EDHREC — 1 is the most played; null where EDHREC ranks it not. */
    edhrec_rank: number | null;
    /**
     * Mana this card can produce (single-letter codes: W/U/B/R/G/C),
     * aggregated across all faces by Scryfall. Null when the card
     * produces no mana.
     */
    produced_mana: string[] | null;
    /** True when the card is on Wizards' Commander Game Changer list. Format-agnostic — surfaced in the preview modal regardless of caller context. */
    is_game_changer: boolean;
    /** True when the card is a Game Changer of the Permanent Fast Mana category (`OracleCard::PERMANENT_FAST_MANA`). */
    is_fast_mana: boolean;
    /** True when the card is tagged as mass land denial (Scryfall `otag:mass-land-denial`). Format-agnostic. */
    is_mld: boolean;
    /** Each face's Oracle text, front first; a face without text is left out, so a vanilla creature has none. */
    oracle_text: OracleTextFace[];
    /** The symbols that text uses and the server knows, by notation ("{T}"); any other notation stays text. */
    symbols: Record<string, CardSymbol>;
    legalities: CardLegality[];
    /** Rulings for this card, sorted by published_at descending (newest first). Empty when none. */
    rulings: CardRuling[];
    amount?: number;
    condition?: string | null;
    finish?: string | null;
    language?: string;
    created_at?: string;
    updated_at?: string;
    total_price?: number;
    /** True when the underlying stack is flagged as a proxy. Stack-only. */
    proxy?: boolean;
    /**
     * Decks that have claimed this stack via a `deck_card_card_stack`
     * pivot row. Surfaced as the "Reserved for [deck]" badge in the
     * preview modal body. Stack-only.
     */
    claims?: StackClaim[];
    /**
     * Viewer-collection info — shipped only when the request is
     * authenticated. Always reflects the *viewer's* collection, not
     * the stack owner's, so a viewer browsing someone else's public
     * stack still sees what they personally own.
     */
    collection?: CollectionInfo;
}
