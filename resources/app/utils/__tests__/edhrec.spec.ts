// @vitest-environment node
import { describe, expect, it } from "vitest";
import { edhrecCommanderUrl, edhrecDeckUrl, edhrecSlug } from "../edhrec.ts";

describe("edhrecSlug", () => {
    // Every expected slug answered 200 on edhrec.com when this was written.
    it.each([
        ["Atraxa, Praetors' Voice", "atraxa-praetors-voice"],
        ["Kraum, Ludevic's Opus", "kraum-ludevics-opus"],
        ["Lim-Dûl the Necromancer", "lim-dul-the-necromancer"],
        ["Sméagol, Helpful Guide", "smeagol-helpful-guide"],
        ["Mr. House, President and CEO", "mr-house-president-and-ceo"],
        ["Esika, God of the Tree // The Prismatic Bridge", "esika-god-of-the-tree"],
        ["Ætherflux Reservoir", "aetherflux-reservoir"],
        ["Rograkh, Son of Rohgahh", "rograkh-son-of-rohgahh"]
    ])("%s → %s", (name, slug) => {
        expect(edhrecSlug(name)).toBe(slug);
    });

    it("keeps nothing of a name without letters or digits", () => {
        expect(edhrecSlug(" // ")).toBe("");
    });
});

describe("edhrecCommanderUrl", () => {
    it("links one commander to its page", () => {
        expect(edhrecCommanderUrl(["Atraxa, Praetors' Voice"])).toBe(
            "https://edhrec.com/commanders/atraxa-praetors-voice"
        );
    });

    it("links a pair to the pair's page, in the order given", () => {
        expect(edhrecCommanderUrl(["Tymna the Weaver", "Kraum, Ludevic's Opus"])).toBe(
            "https://edhrec.com/commanders/tymna-the-weaver-kraum-ludevics-opus"
        );
    });

    it("has nothing to link without a name", () => {
        expect(edhrecCommanderUrl([])).toBeNull();
        expect(edhrecCommanderUrl([" // "])).toBeNull();
    });
});

describe("edhrecDeckUrl", () => {
    it("links a Commander deck's command zone", () => {
        expect(edhrecDeckUrl("commander", ["Jodah, the Unifier"])).toBe(
            "https://edhrec.com/commanders/jodah-the-unifier"
        );
    });

    it.each(["oathbreaker", "duel", "brawl", "paupercommander", "modern"])(
        "does not link a %s deck: EDHREC describes multiplayer Commander only",
        format => {
            expect(edhrecDeckUrl(format, ["Jodah, the Unifier"])).toBeNull();
        }
    );

    it("does not link a Commander deck without a commander", () => {
        expect(edhrecDeckUrl("commander", [])).toBeNull();
    });
});
