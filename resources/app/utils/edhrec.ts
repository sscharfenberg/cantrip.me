/**
 * Links to a deck's commanders on EDHREC.
 *
 * EDHREC publishes no API, and its terms allow neither automated queries nor
 * republishing its numbers, so cantrip.me only ever links there: the card
 * details link to a card as Scryfall's data names it (`edhrec_uri`), and the
 * deck page links to its commander's page, built here. A commander's page is
 * `/commanders/<slug>`, a pair's — partners, a commander and its Background, a
 * Doctor and companion — the two slugs joined by a hyphen, in either order
 * (EDHREC redirects the other to its own).
 *
 * EDHREC's numbers come from multiplayer Commander decks, so only a Commander
 * deck links to them ({@link EDHREC_FORMATS}).
 */

/** EDHREC's address. */
export const EDHREC_URL = "https://edhrec.com";

/** The deck formats whose decks EDHREC describes. */
export const EDHREC_FORMATS: readonly string[] = ["commander"];

/**
 * EDHREC's slug for a card name: the front face of a double-faced card,
 * accents and apostrophes dropped, every other run of characters but letters
 * and digits a hyphen — "Kraum, Ludevic's Opus" is `kraum-ludevics-opus`,
 * "Lim-Dûl the Necromancer" `lim-dul-the-necromancer`.
 */
export function edhrecSlug(name: string): string {
    return (name.split(" // ")[0] ?? "")
        .normalize("NFKD")
        .replace(/[\u0300-\u036f]/g, "")
        .toLowerCase()
        .replace(/æ/g, "ae")
        .replace(/['’]/g, "")
        .replace(/[^a-z0-9]+/g, "-")
        .replace(/^-+|-+$/g, "");
}

/**
 * The EDHREC page of a command zone: one commander's, or the pair's. Null
 * without a name to link by.
 */
export function edhrecCommanderUrl(names: readonly string[]): string | null {
    const slugs = names.map(edhrecSlug).filter(slug => slug !== "");
    return slugs.length === 0 ? null : `${EDHREC_URL}/commanders/${slugs.join("-")}`;
}

/**
 * The EDHREC page of a deck's command zone, or null where there is none to
 * link to: a format EDHREC does not describe, or a deck without a commander.
 */
export function edhrecDeckUrl(format: string, commanderNames: readonly string[]): string | null {
    return EDHREC_FORMATS.includes(format) ? edhrecCommanderUrl(commanderNames) : null;
}
