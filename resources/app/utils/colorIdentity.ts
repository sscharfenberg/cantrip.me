const WUBRG = ["W", "U", "B", "R", "G"] as const;

/**
 * Whether a card's color identity fits within a (combined) commander identity.
 * Colorless cards always fit.
 */
export function isSubsetCI(cardCI: string | null, commanderCI: string): boolean {
    if (!cardCI) return true;
    return cardCI.split("").every(letter => commanderCI.includes(letter));
}

/**
 * Combine a set of partial identities (e.g. each commander's) into a single
 * WUBRG-ordered string.
 */
export function combineCI(parts: (string | null)[]): string {
    const letters = new Set<string>();
    for (const part of parts) {
        if (!part) continue;
        for (const letter of part) letters.add(letter);
    }
    return WUBRG.filter(letter => letters.has(letter)).join("");
}

/** Colour letter → i18n key, in WUBRG order. */
const COLOR_NAME_KEYS: Record<(typeof WUBRG)[number], string> = {
    W: "enums.colors.W",
    U: "enums.colors.U",
    B: "enums.colors.B",
    R: "enums.colors.R",
    G: "enums.colors.G"
};

/**
 * A colour identity in words, for a tooltip or a screen reader: "Color
 * Identity: white, blue and green", "Color Identity: colorless" for none.
 *
 * @param ci - Color identity letters, e.g. "WUG", or null for colorless.
 * @param t - The caller's translate function.
 */
export function colorIdentityLabel(ci: string | null, t: (key: string) => string): string {
    const prefix = t("components.commander_picker.color_identity");
    const names = WUBRG.filter(letter => ci?.includes(letter)).map(letter => t(COLOR_NAME_KEYS[letter]));
    if (names.length === 0) return `${prefix}: ${t("enums.colors.C")}`;
    const last = names.pop()!;
    return names.length === 0 ? `${prefix}: ${last}` : `${prefix}: ${names.join(", ")} ${t("combinations.and")} ${last}`;
}

/**
 * A colour identity as mana symbols, for an HTML tooltip (`html: true`):
 * one `<img>` per colour in WUBRG order, {C} for none. Built from the five
 * colour letters alone, never from the input as given, so no text of the
 * caller's reaches the markup.
 *
 * @param ci - Color identity letters, e.g. "WUG", or null for colorless.
 */
export function colorIdentitySymbolsHtml(ci: string | null): string {
    const letters: string[] = WUBRG.filter(letter => ci?.includes(letter));
    return (letters.length ? letters : ["C"])
        .map(letter => `<img src="/symbol/${letter}.svg" alt="${letter}" class="color-identity-tooltip__symbol" />`)
        .join("");
}
