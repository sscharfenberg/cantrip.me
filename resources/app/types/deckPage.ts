import type { DefaultCardArtCrop } from "Types/defaultCardArtCrop.ts";
import type { DefaultCardImage } from "Types/defaultCardImage.ts";

/** A printing's set, as the deck page ships it. `path` is the set icon. */
export interface DeckCardSet {
    name: string;
    code: string;
    path: string | null;
}

/** Default card image attached to a commander or the companion. */
export interface DeckCommanderDefaultCard {
    id: string;
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    card_image_0: string | null;
    card_image_1: string | null;
    /** Printing identity, for the unavailable-cards shopping list. */
    collector_number: string | null;
    set: DeckCardSet | null;
}

/**
 * Where a card's `produced_mana` comes from, as the deck stats weigh it
 * (`OracleCard::manaSource()`): `"ability"` — its own mana ability (Llanowar
 * Elves, Arcane Signet, Dark Ritual); `"token"` — it only makes Treasure or
 * Gold tokens (Smothering Tithe). Null when the card produces nothing, or
 * only after transforming (Search for Azcanta).
 */
export type ManaSource = "ability" | "token";

/**
 * Copies of a deck card alike in finish, language and proxy flag.
 *
 * "One owner at a time" (`DeckCardCopiesService`): copies a collection stack
 * claims show that stack's values, one group per stack; the copies no stack
 * claims show the deck card's plan, as the last group. A visitor — or the
 * owner while the collection master switch is off — gets the plan for every
 * copy, in one group.
 */
export interface DeckCardCopyGroup {
    count: number;
    finish: "nonfoil" | "foil" | "etched";
    /** A `CardLanguage` code (`en`, `de`, `zhs`, …). */
    language: string;
    proxy: boolean;
    /** True for copies a stack claims, false for the deck's plan. */
    claimed: boolean;
}

/** A commander in the deck's command zone. */
export interface DeckCommander {
    /** UUID of the underlying deck_card row — drives the unified hero-image endpoint and any per-row claim flows. */
    deck_card_id: string;
    oracle_card_id: string;
    name: string;
    color_identity: string | null;
    /** Mana this card can produce (W/U/B/R/G/C). Null when the card produces no mana. */
    produced_mana: string[] | null;
    /** Where `produced_mana` comes from — see {@link ManaSource}. */
    mana_source: ManaSource | null;
    cmc: number;
    /**
     * Front-face type line. Used by the deck-stats mana curve to bucket
     * commanders as permanents vs. spells (signature spells in
     * Oathbreaker resolve as instant/sorcery).
     */
    type_line: string;
    mana_cost: (string | null)[];
    /** Split card — a signature spell can be one (Fire // Ice); see `DeckCardRow.is_split`. */
    is_split: boolean;
    is_partner: boolean;
    /** True when this command-zone row breaks a legality rule (banned-as-commander via rule 0). */
    is_illegal: boolean;
    /** Mode-C explicit per-card status — null in modes A / B. */
    collection_status: CollectionStatus | null;
    /** Mode-B implicit deckbox counts — null in modes A / C. */
    collection_implicit_status: CollectionImplicitStatus | null;
    /** Planned-deck availability — null unless the deck is planned. */
    collection_availability: CollectionAvailability | null;
    /** Finish, language and proxy flag of the card's copies — see {@link DeckCardCopyGroup}. */
    copies: DeckCardCopyGroup[];
    default_card: DeckCommanderDefaultCard;
}

/** A Magic "Companion" keyword card attached to the deck. */
export interface DeckCompanion {
    /** UUID of the underlying deck_card row — drives the unified hero-image endpoint and any per-row claim flows. */
    deck_card_id: string;
    oracle_card_id: string;
    name: string;
    color_identity: string | null;
    /** Mana this card can produce (W/U/B/R/G/C). Null when the card produces no mana. */
    produced_mana: string[] | null;
    /** Where `produced_mana` comes from — see {@link ManaSource}. */
    mana_source: ManaSource | null;
    cmc: number;
    /** Front-face type line — used by deck-stats subtype/type breakdowns. */
    type_line: string;
    mana_cost: (string | null)[];
    /** Mode-C explicit per-card status — null in modes A / B. */
    collection_status: CollectionStatus | null;
    /** Mode-B implicit deckbox counts — null in modes A / C. */
    collection_implicit_status: CollectionImplicitStatus | null;
    /** Planned-deck availability — null unless the deck is planned. */
    collection_availability: CollectionAvailability | null;
    /** Finish, language and proxy flag of the card's copies — see {@link DeckCardCopyGroup}. */
    copies: DeckCardCopyGroup[];
    default_card: DeckCommanderDefaultCard;
}

/**
 * A single legality violation on the deck.
 *
 * Per-card violations (`pool_legality`, `copy_limit`, `color_identity`,
 * `companion_restriction`) carry the offending deck_card IDs. Deck-level
 * violations (`deck_size_min`, `deck_size_max`, `sideboard_size_max`,
 * `companion_size_restriction` for Yorion) carry the comparison numbers.
 * `commander_banned` carries the banned commanders' names directly because
 * commanders are not part of the deck-card lookup map.
 */
export type DeckViolation =
    | { type: "pool_legality"; card_ids: string[] }
    | { type: "copy_limit"; card_ids: string[] }
    | { type: "color_identity"; card_ids: string[] }
    | { type: "deck_size_min"; current: number; min: number }
    | { type: "deck_size_max"; current: number; max: number }
    | { type: "sideboard_size_max"; current: number; max: number }
    | { type: "commander_banned"; names: string[] }
    | { type: "partner_does_not_pair"; card_ids: string[] }
    | { type: "companion_restriction"; message_key: PerCardCompanionKey; card_ids: string[] }
    | { type: "companion_size_restriction"; message_key: "yorion"; current: number; min: number };

/**
 * One result row returned by the deck card search API.
 *
 * Same shape for both the oracle endpoint (`/card-search/oracle`) and the
 * printings endpoint (`/card-search/printings`). `printing` is nullable on
 * the oracle path in the rare case an oracle card has no default card
 * printing yet; the printings path always populates it.
 */
export interface DeckSearchResult {
    oracle_id: string;
    name: string;
    cmc: number;
    color_identity: string | null;
    /**
     * True when adding this card would break the deck's current companion
     * restriction. Soft signal — the add is not blocked, the frontend just
     * renders a warning badge. Always `false` (or absent) when the deck has
     * no companion, and always `false` for Lutri/Umori/Yorion profiles for
     * now (they need deck-state and haven't been wired through).
     */
    violates_companion?: boolean;
    printing: DefaultCardImage | null;
}

/** One face of a quick-add result — same shape as commander faces. */
export interface QuickAddCardFace {
    type_line: string | null;
    mana_cost: string | null;
}

/**
 * One result row from the quick-add oracle endpoint
 * (`/api/decks/{deck}/oracle-cards`).
 *
 * Oracle-level (one row per oracle card, no printings). `faces` carries the
 * per-face `type_line` + `mana_cost` so the UI can render multi-faced cards.
 * `default_card_id` is the newest printing's UUID, used for the add-card POST.
 * `is_basic_land` and `has_unlimited_copies` flag cards exempt from the format's
 * per-card copy limit ("a deck can have any number of cards named X" rule), so
 * the result row should stay in the popover after add instead of being removed.
 * `copy_limit` is a card's own limit ("up to seven cards named Seven Dwarves",
 * or one copy of a card restricted in the format), replacing the format's;
 * null when the format's applies.
 */
export interface QuickAddCardResult {
    id: string;
    name: string;
    color_identity: string | null;
    default_card_id: string | null;
    is_basic_land: boolean;
    has_unlimited_copies: boolean;
    copy_limit: number | null;
    /**
     * The flavor name the card was found by ("Dracula the Voyager" finds Edgar,
     * Charmed Groom), carried by the printing {@link default_card_id} adds;
     * null when the card's own name explains the match.
     */
    flavor_name: string | null;
    faces: QuickAddCardFace[];
}

/**
 * Three-part card count for the deck badge. Mainboard includes commanders
 * (zone=command counts toward the legal deck size). Maybeboard rows are
 * intentionally excluded — they're a scratch pile, not part of the deck.
 */
export interface DeckCardCount {
    /** Mainboard + command zone — the legal deck size. */
    main: number;
    /** Companion (zone=companion). Always 0 or 1. */
    companion: number;
    /** Sideboard (zone=side). */
    side: number;
}

/** Sum of every part — mainboard + companion + sideboard. */
export function totalDeckCardCount(count: DeckCardCount): number {
    return count.main + count.companion + count.side;
}

/**
 * The lowest bracket a deck's cards allow (`BracketSuggestionService`): Game
 * Changers, the Permanent Fast Mana ones among them, and mass land denial,
 * counted over the main deck, command zone and companion. `reason` names the
 * count that sets `minimum`.
 */
export interface BracketSuggestion {
    minimum: number;
    reason: "mld" | "game_changers" | "fast_mana";
    game_changers: number;
    fast_mana: number;
    mld: number;
}

/** Deck metadata as passed by the controller. */
export interface DeckMeta {
    id: string;
    name: string;
    description: string | null;
    format: string;
    state: string;
    visibility: string;
    colors: string | null;
    bracket: number | null;
    /** The bracket picker's hint — owner-only, null for a format without brackets or a deck with nothing to suggest. */
    suggested_bracket: BracketSuggestion | null;
    card_count: DeckCardCount;
    /** Sum of (deck_cards.quantity × default_card price) + commanders + companion, in the request user's currency (eur/usd). */
    total_worth: number;
    max_sideboard_size: number;
    max_copies: number;
    is_singleton: boolean;
    enforces_color_identity: boolean;
    allows_companion: boolean;
    /** Whether the format has a command zone — gates the "Command zone" button. */
    requires_commander: boolean;
    /** Oracle names of companions banned in this format (e.g. Lutri in Commander). */
    banned_as_companion: string[];
    /** Whether the format uses the Game Changer list — gates the per-card GC badge in the UI. */
    uses_game_changer_list: boolean;
    last_activity: string;
    /** Deck hero / banner art — the chosen printing's art crop, or null. */
    hero_card: DefaultCardArtCrop | null;
}

/**
 * The state of a mode-C card, highest priority first. The first two
 * follow from the card's own claims alone (all copies / some of them);
 * the rest describe a card no stack is claimed for yet: a free copy, one
 * another deck claims, one lying in another deck's deckbox, another
 * printing only, nothing at all.
 */
export type CollectionStatusState =
    | "claimed_for_this_deck"
    | "partially_claimed"
    | "available"
    | "claimed_by_other_deck"
    | "in_other_deckbox"
    | "wrong_printing"
    | "not_owned";

/**
 * Per-deck-card collection-integration status. Computed by
 * `DeckCollectionStatusService::statusForDeck` and rendered by
 * `CollectionStatusBadge`. Null on `DeckCardRow.collection_status`
 * outside mode C — see the field-level doc.
 */
export interface CollectionStatus {
    state: CollectionStatusState;
    /** Copies claimed for this row, at most `quantity`. */
    claimed: number;
    /** Copies the deck row asks for (`deck_cards.quantity`). */
    quantity: number;
    /** The deck whose deckbox holds the copies — set for `in_other_deckbox` only. */
    deck_name: string | null;
}

/**
 * Mode-B "implicit deckbox" counts. Computed by
 * `DeckCollectionStatusService::implicitStatusForDeck` and rendered by
 * `CollectionImplicitBadge`. Null on `DeckCardRow.collection_implicit_status`
 * outside mode B.
 */
export interface CollectionImplicitStatus {
    /** Stacks of the matching printing in the deck's `container_id`. */
    in_deckbox: number;
    /** Stacks of the matching printing in any other container. */
    elsewhere: number;
    /** `max(0, deck_card.quantity - (in_deckbox + elsewhere))`. */
    missing: number;
}

/**
 * Planned-deck availability. Computed by
 * `DeckCollectionStatusService::availabilityForDeck` and rendered by
 * `CollectionAvailabilityBadge`. Null on every row unless the deck is
 * in state `planned`, the viewer owns it, and the user-level collection
 * master switch is on — availability and the mode-B/C badges are
 * mutually exclusive, see the field-level docs.
 */
export interface CollectionAvailability {
    /**
     * `available` — enough free copies of the row's own printing.
     * `partial` — something is free, but not enough of that printing.
     * `unavailable` — no free copy of any printing of the card.
     */
    state: "available" | "partial" | "unavailable";
    /** Copies the deck row asks for (`deck_cards.quantity`). */
    needed: number;
    /** Free copies of the row's own printing. */
    exact: number;
    /** Free copies of any other printing of the same oracle card. */
    other: number;
    /** Copies held by another deck — claimed, or in another deck's deckbox. */
    blocked: number;
}

/** Default card (specific printing) attached to a deck card. */
export interface DeckCardDefaultCard {
    id: string | null;
    name: string | null;
    /** The name printed on this printing beside the card's own ("Mermaid's Pendant" on Secret Lair's Wedding Ring); null when it has none. */
    flavor_name: string | null;
    card_image_0: string | null;
    card_image_1: string | null;
    collector_number: string | null;
    set: DeckCardSet | null;
}

/** A single card entry in the deck. */
export interface DeckCardRow {
    id: string;
    oracle_card_id: string;
    name: string;
    color_identity: string | null;
    /** Mana this card can produce (W/U/B/R/G/C). Null when the card produces no mana. */
    produced_mana: string[] | null;
    /** Where `produced_mana` comes from — see {@link ManaSource}. */
    mana_source: ManaSource | null;
    /**
     * Deck-independent fetchland classification, populated by
     * `scryfall:fetch-patterns` from `otag:fetchland` + an oracle-text
     * parse. Null for non-fetchlands. Encodes WHAT the fetch can grab,
     * not WHICH colors it produces — `useDeckStats` resolves it per
     * deck by walking the deck's other lands. Format:
     *   - `'basic'`         — any basic land (Fabled Passage, …)
     *   - `'basic:<WUBRG>'` — basic of specific types (Panoramas)
     *   - `'typed:<WUBRG>'` — typed land basic-or-not (Polluted Delta)
     *   - `'any'`           — any land card (Urza's Cave)
     */
    fetch_pattern: string | null;
    /**
     * What a non-land card can search the library for — Three Visits
     * (`typed:G`), Rampant Growth (`basic`). Same grammar as
     * `fetch_pattern`, synced from `otag:tutor-land`. Null for lands
     * and for cards that find no land.
     */
    land_search_pattern: string | null;
    cmc: number;
    /** Front face only — an MDFC's land back is flagged by `is_mdfc_land`. */
    type_line: string;
    mana_cost: (string | null)[];
    is_basic_land: boolean;
    /** Modal double-faced card with a land back (Bala Ged Recovery): it can be played as a land. */
    is_mdfc_land: boolean;
    /** Split card (Fire // Ice): the Karsten tables count both halves' pips, of every other layout only the front face's. */
    is_split: boolean;
    is_unlimited: boolean;
    /** The card's own copy limit ("up to seven cards named Seven Dwarves", or one copy of a card restricted in the format), replacing the format's — singleton included; null when the format's applies. */
    copy_limit: number | null;
    /** True when the card violates a per-card format rule (pool legality, copy limit, color identity). */
    is_illegal: boolean;
    /** True when the card is on Wizards' Game Changer list. Display gated by `DeckMeta.uses_game_changer_list`. */
    is_game_changer: boolean;
    /** True when the card is a Game Changer of the Permanent Fast Mana category (`OracleCard::PERMANENT_FAST_MANA`). */
    is_fast_mana: boolean;
    /** True when the card is tagged as mass land denial (Scryfall `otag:mass-land-denial`). Display gated by `DeckMeta.uses_game_changer_list` (same Commander-Bracket axis). */
    is_mld: boolean;
    zone: string;
    quantity: number;
    category_id: string | null;
    /**
     * Per-card collection status, computed only for owners of a deck in
     * effective mode C. Null in modes A and B and for non-owners.
     */
    collection_status: CollectionStatus | null;
    /**
     * Per-card "implicit deckbox" counts, computed only for owners in
     * effective mode B whose deck has a `container_id`. Null in modes A
     * and C and for non-owners.
     */
    collection_implicit_status: CollectionImplicitStatus | null;
    /**
     * Per-card collection availability, computed only for owners of a
     * deck in state `planned` and only while the collection master
     * switch is on. Null otherwise — and when it is set, the two status
     * fields above are null, because a planned deck shows availability
     * *instead of* its tracking-mode badge.
     */
    collection_availability: CollectionAvailability | null;
    /**
     * The collection stacks claimed for this card — what "Unclaim" in the
     * card's menu frees, with where they lie now. Owner-only and only while
     * the collection master switch is on; empty otherwise.
     */
    claimed_stacks: { id: string; container_id: string | null }[];
    /** Finish, language and proxy flag of the card's copies — see {@link DeckCardCopyGroup}. */
    copies: DeckCardCopyGroup[];
    default_card: DeckCardDefaultCard;
}

/** A user-defined category within a deck. */
export interface DeckCategoryRow {
    id: string;
    name: string;
}

/**
 * The active selection coming out of `DeckStatsCategories`. Mirrored
 * onto the card views so they can highlight cards matching the bar
 * the user clicked. Mutually exclusive with mana-curve selection at
 * the deck-page level — only one is non-null at a time.
 *
 * - `type`: matches when `card.type_line.includes(label)`.
 * - `category`: matches when `card.category_id === id`. `id: null`
 *   represents the synthetic "Uncategorized" bucket.
 * - `subtype`: matches when the card's type line carries the chosen
 *   `cardType` AND its subtypes (right of the em-dash) include
 *   `subtype`. `subtype: null` represents the "No subtype" bucket.
 */
export type DeckStatsSelection =
    | { kind: "type"; label: string }
    | { kind: "category"; id: string | null }
    | { kind: "subtype"; cardType: string; subtype: string | null };

/**
 * Single source of truth for "what's currently highlighting cards in
 * this deck view". Owned by `useDeckHighlight()` (provided once at
 * `DeckPage` level). Each axis is independently set or cleared; the
 * matcher in `useDeckHighlight` ANDs together the predicates of all
 * currently-set axes — a card highlights only if it satisfies every
 * active axis. An "empty" highlight (all axes `null`) means no
 * selection at all.
 *
 * `color` is a single uppercase WUBRG letter; colorless mana ({C}) is
 * intentionally not addressable as a highlight axis (a colorless
 * production / consumption bar wouldn't usefully partition the deck).
 */
export type DeckHighlight = {
    mv: number | null;
    category: DeckStatsSelection | null;
    /** The donut's production ring: any card that is a source of this color. */
    colorProduction: "W" | "U" | "B" | "R" | "G" | null;
    /**
     * The sources for one spell, picked on a "Mana sources" row — only
     * cards that count toward it by Karsten's weights match. Shares the
     * production axis with `colorProduction`: at most one is set.
     */
    spellSources: SpellSources | null;
    colorConsumption: "W" | "U" | "B" | "R" | "G" | null;
};

/**
 * A spell to count mana sources for: sources of any of `colors`, toward
 * a spell of mana value `mv` — one color for a single-color "Mana
 * sources" row, the combination for a multicolor one.
 */
export interface SpellSources {
    colors: ("W" | "U" | "B" | "R" | "G")[];
    mv: number;
}

/**
 * A token (or other related printing) created by one of the deck's
 * cards. Captured at the printing layer so the displayed token
 * matches the printing of its source card (MM2 Bitterblossom →
 * MM2 Faerie Rogue). Extends {@link DefaultCardImage} so the
 * `<CardFaceImage>` component can render it directly. The added
 * `color_identity` field comes from the token's oracle card and
 * drives the WUBRG sort in `DeckTokensPanel`. The added
 * `source_default_card_ids` lists the deck cards (by their printing
 * id) that create this token — resolved to names client-side for the
 * "Needed for: …" tooltip.
 */
export interface DeckToken extends DefaultCardImage {
    /** WUBRG-ordered concatenation of color letters, or null for colorless. */
    color_identity: string | null;
    /** `default_card.id` of every deck card that produces this token. */
    source_default_card_ids: string[];
}

/**
 * i18n suffix identifying which per-card companion rule was broken. Yorion
 * is excluded — its violation type is `companion_size_restriction` and
 * always maps to the `yorion` message.
 */
export type PerCardCompanionKey =
    "gyruda" | "jegantha" | "kaheera" | "keruga" | "lurrus" | "lutri" | "obosh" | "umori" | "zirda";

/**
 * Rulebreaker state for the deck header, or null when the deck is not led by
 * one — which is every deck today except a handful.
 *
 * `enforced` is false while a Rulebreaker is recognised but its rule is not
 * modelled on the backend yet. The badge then names the card without claiming
 * the deck is validated against it: the cards are from an unreleased set whose
 * oracle text may still be re-templated.
 */
export type DeckRulebreaker = {
    /** Oracle name of the commander granting the relaxation. */
    name: string | null;
    /** Whether the rule is actually implemented, not merely recognised. */
    enforced: boolean;
    /** i18n key suffix under `pages.deck.rulebreaker.rules.*`, null when unenforced. */
    messageKey: string | null;
    /** Whether this commander asks the pilot to nominate a colour (Tolabow only). */
    requiresColorChoice: boolean;
    /** The nominated colour, or null when unset — a legal state granting no widening. */
    color: string | null;
    /** The deck's own identity, so the picker can disable colours it already covers. */
    deckIdentity: string;
};
