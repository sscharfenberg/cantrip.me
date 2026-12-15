import type { CommanderResult } from "Components/Deck/ShowCommanderOverview.vue";
import type { CollectionAvailability } from "Types/deckPage.ts";
import type { FormatCapabilities } from "Types/formatCapabilities.ts";

/**
 * Shapes of the deck list import's parse response — produced by
 * `App\Services\DeckList\DeckListResolver`.
 */

/**
 * Zones a reviewed line can land in. The command zone travels separately;
 * the maybeboard is no part of the deck, so no warning or total of the deck
 * counts it.
 */
export type DeckListZone = "main" | "side" | "maybe" | "companion";

/** One card as the review page shows it, with the facts its warnings are derived from. */
export interface DeckListCard {
    oracle_card_id: string;
    name: string;
    color_identity: string | null;
    /** Front face type line. */
    type_line: string | null;
    /** Legal (or restricted) in the deck's format and in its pool. */
    is_legal: boolean;
    /** Most copies the format allows; null for basic lands and "any number" cards. */
    copy_limit: number | null;
    /** The printing that will be imported — pinned by the paste, or Quick Add's preference. */
    default_card_id: string;
    set_code: string;
    set_name: string | null;
    /** Set icon path. */
    set_path: string | null;
    collector_number: string;
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    /** Front-face image of the printing, for the thumbnail. */
    image: string | null;
}

/** A card offered for a line — a suggestion, a search result, or the line's own card. */
export interface DeckListCandidate {
    card: DeckListCard;
    /** Planned-deck availability; null while the collection master switch is off. */
    availability: CollectionAvailability | null;
}

/** One pasted line after resolution. */
export interface DeckListLine {
    /** 1-based line number in the paste — also the line's identity on the review page. */
    line: number;
    raw: string;
    section: number;
    zone: DeckListZone;
    /** The parser guessed the zone (MTGO-style blank-line sideboard). */
    zone_guessed: boolean;
    quantity: number;
    name: string | null;
    /** `foil` / `etched` from a `*F*` / `*E*` marker; null without one — the printing's first finish applies. */
    finish: "foil" | "etched" | null;
    category: string | null;
    status: "resolved" | "unresolved";
    reason: "unparseable" | "not_found" | "ambiguous" | null;
    /**
     * Server-side remarks: the pinned printing was not found, a command-zone
     * card was ineligible, or the line named its printing by its flavor name.
     */
    notices: Array<"printing_not_found" | "not_commander" | "flavor_name">;
    card: DeckListCard | null;
    availability: CollectionAvailability | null;
}

/** A header's block (or, without headers, a blank-line block). */
export interface DeckListSection {
    index: number;
    label: string | null;
    zone: DeckListZone | "command";
    zone_guessed: boolean;
}

/** The command zone, pre-filled from the paste where it could be. */
export interface DeckListCommandZone {
    commander: CommanderResult | null;
    /** Partner-type card (Oathbreaker: the partner Oathbreaker) — sent as `companion_id`, like the create form. */
    partner: CommanderResult | null;
    signature_spell: CommanderResult | null;
    /** The partner Oathbreaker's own signature spell. */
    partner_signature_spell: CommanderResult | null;
    /** Oracle id → printing for the pre-filled cards — the paste's printing, or the collection's. */
    printings: Record<string, string>;
    /** Oracle id → `*F*` / `*E*` marker of a pre-filled card's line; absent without one. */
    finishes: Record<string, "foil" | "etched">;
}

/** A command zone the review suggests for a list that names none: a card of the deck, or a pair, in exactly its colours. */
export interface DeckListCommanderSuggestion {
    commander: CommanderResult;
    partner: CommanderResult | null;
}

/** The parse endpoint's response. */
export interface DeckListParseResult {
    sections: DeckListSection[];
    lines: DeckListLine[];
    /** Maybeboard copies skipped by the parser. */
    dropped: number;
    /** Token copies skipped by the parser. */
    tokens: number;
    command_zone: DeckListCommandZone;
    /** While the command zone is empty: the deck's own cards that could lead it, singles first, then pairs. */
    commander_suggestions: DeckListCommanderSuggestion[];
    rules: FormatCapabilities & { allowsCompanion: boolean };
    /** Whether the collection master switch is on (availability shown). */
    collection: boolean;
}
