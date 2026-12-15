// @vitest-environment node

import { describe, expect, it } from "vitest";
import { colorIdentityLabel, colorIdentitySymbolsHtml, combineCI, isSubsetCI } from "../colorIdentity.ts";

describe("isSubsetCI", () => {
    it("accepts a card whose identity is fully contained in the commander's", () => {
        expect(isSubsetCI("W", "WU")).toBe(true);
        expect(isSubsetCI("WU", "WUBRG")).toBe(true);
        expect(isSubsetCI("WU", "WU")).toBe(true);
    });

    it("rejects a card carrying a colour the commander does not", () => {
        expect(isSubsetCI("WU", "W")).toBe(false);
        expect(isSubsetCI("G", "WUBR")).toBe(false);
    });

    it("treats a colourless card as legal in any deck", () => {
        // `oracle_cards.color_identity` is NULL for colourless cards. The
        // empty string is covered too because the guard is a truthiness check,
        // and a caller assembling an identity by hand can produce one.
        expect(isSubsetCI(null, "WU")).toBe(true);
        expect(isSubsetCI(null, "")).toBe(true);
        expect(isSubsetCI("", "WU")).toBe(true);
    });

    it("rejects any coloured card in a colourless commander deck", () => {
        expect(isSubsetCI("W", "")).toBe(false);
    });

    it("ignores the order the letters arrive in", () => {
        // Scryfall stores identities alphabetically (`UW`, `BU`, `GR`), not in
        // WUBRG order, so neither side can be compared as a whole string.
        expect(isSubsetCI("GW", "WUBRG")).toBe(true);
        expect(isSubsetCI("W", "GRBUW")).toBe(true);
        expect(isSubsetCI("UW", "WU")).toBe(true);
    });
});

describe("combineCI", () => {
    it("returns the empty identity for an empty or all-null input", () => {
        expect(combineCI([])).toBe("");
        expect(combineCI([null, null])).toBe("");
        expect(combineCI([""])).toBe("");
    });

    it("normalises to WUBRG order regardless of input order", () => {
        // The inputs come out of the DB alphabetically; the UI wants WUBRG.
        expect(combineCI(["G", "W"])).toBe("WG");
        expect(combineCI(["GRBUW"])).toBe("WUBRG");
        expect(combineCI(["UW"])).toBe("WU");
    });

    it("unions the parts and de-duplicates shared colours", () => {
        // The partner case: two commanders, overlapping identities.
        expect(combineCI(["WU", "UB"])).toBe("WUB");
        expect(combineCI(["W", "W"])).toBe("W");
    });

    it("skips null parts, so a deck with only one commander still resolves", () => {
        expect(combineCI(["WU", null, "B"])).toBe("WUB");
    });

    it("drops anything outside WUBRG, so colourless never widens an identity", () => {
        expect(combineCI(["C"])).toBe("");
        expect(combineCI(["WC"])).toBe("W");
    });
});

describe("colorIdentityLabel", () => {
    /** Echoes the key, so the assertions read which words were chosen and in which order. */
    const t = (key: string): string => key.replace("enums.colors.", "").replace("components.commander_picker.", "");

    it("names a colourless identity, with or without letters", () => {
        expect(colorIdentityLabel(null, t)).toBe("color_identity: C");
        expect(colorIdentityLabel("", t)).toBe("color_identity: C");
    });

    it("names a single colour without a conjunction", () => {
        expect(colorIdentityLabel("B", t)).toBe("color_identity: B");
    });

    it("joins two colours with the conjunction, in WUBRG order whatever the input's", () => {
        expect(colorIdentityLabel("GW", t)).toBe("color_identity: W combinations.and G");
    });

    it("lists more colours with commas before the conjunction", () => {
        expect(colorIdentityLabel("WUBRG", t)).toBe("color_identity: W, U, B, R combinations.and G");
    });
});

describe("colorIdentitySymbolsHtml", () => {
    const sources = (html: string): string[] => [...html.matchAll(/src="([^"]+)"/g)].map(match => match[1]);

    it("draws one symbol per colour, in WUBRG order whatever the input's", () => {
        expect(sources(colorIdentitySymbolsHtml("GUW"))).toEqual(["/symbol/W.svg", "/symbol/U.svg", "/symbol/G.svg"]);
    });

    it("draws the colourless symbol for no colours", () => {
        expect(sources(colorIdentitySymbolsHtml(null))).toEqual(["/symbol/C.svg"]);
        expect(sources(colorIdentitySymbolsHtml(""))).toEqual(["/symbol/C.svg"]);
    });

    it("lets nothing but the colour letters into the markup", () => {
        expect(colorIdentitySymbolsHtml('R"><script>x</script>')).toBe(
            '<img src="/symbol/R.svg" alt="R" class="color-identity-tooltip__symbol" />'
        );
    });
});
