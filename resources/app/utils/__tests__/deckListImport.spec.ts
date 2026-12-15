// @vitest-environment node
import { describe, expect, it } from "vitest";
import { makeCommanderResult, makeDeckListCard, makeDeckListLine, makeParseResult } from "@/test/factories/deckList.ts";
import type { ChosenCommandZone, LineChoice } from "../deckListImport.ts";
import {
    blockingLines,
    commandZonePrintings,
    effectiveLines,
    lineWarnings,
    submissionRows,
    withinIdentity,
    zoneTotals
} from "../deckListImport.ts";

const noCommandZone: ChosenCommandZone = {
    commander: null,
    partner: null,
    signatureSpell: null,
    partnerSignatureSpell: null
};
const choicesFor = (...entries: Array<[number, Partial<LineChoice>]>): Record<number, LineChoice> =>
    Object.fromEntries(entries.map(([line, choice]) => [line, { excluded: false, replacement: null, ...choice }]));

describe("effectiveLines", () => {
    it("leaves out excluded and unresolved lines", () => {
        const kept = makeDeckListLine();
        const excluded = makeDeckListLine(makeDeckListCard("Shock"));
        const unresolved = makeDeckListLine(null);

        const result = effectiveLines(
            [kept, excluded, unresolved],
            choicesFor([excluded.line, { excluded: true }]),
            {},
            noCommandZone
        );

        expect(result.map(line => line.line)).toEqual([kept.line]);
    });

    it("imports the replacement picked for an unresolved line, at the line's quantity and finish", () => {
        const unresolved = makeDeckListLine(null, { quantity: 3, finish: "foil" });
        const replacement = { card: makeDeckListCard("Chain Lightning"), availability: null };

        const [line] = effectiveLines([unresolved], choicesFor([unresolved.line, { replacement }]), {}, noCommandZone);

        expect([line.card.name, line.quantity, line.finish]).toEqual(["Chain Lightning", 3, "foil"]);
    });

    it("applies the chosen zone to a guessed section only", () => {
        const guessed = makeDeckListLine(makeDeckListCard("Pyroblast"), {
            section: 1,
            zone: "side",
            zone_guessed: true
        });
        const stated = makeDeckListLine(makeDeckListCard("Hydroblast"), { section: 1, zone: "side" });

        const result = effectiveLines([guessed, stated], {}, { 1: "main" }, noCommandZone);

        expect(result.map(line => line.zone)).toEqual(["main", "side"]);
    });

    it("takes one copy of a command-zone card out of the main deck, once", () => {
        const krenko = makeDeckListCard("Krenko, Mob Boss");
        const first = makeDeckListLine(krenko, { quantity: 1 });
        const second = makeDeckListLine(krenko, { quantity: 1 });
        const side = makeDeckListLine(makeDeckListCard("Goblin Guide"), { zone: "side" });
        const zone = { ...noCommandZone, commander: makeCommanderResult("Krenko, Mob Boss") };

        const result = effectiveLines([first, second, side], {}, {}, zone);

        expect(result.map(line => [line.quantity, line.deduped])).toEqual([
            [0, 1],
            [1, 0],
            [1, 0]
        ]);
    });

    it("takes the signature spell of each partner Oathbreaker out of the main deck", () => {
        const brainstorm = makeDeckListLine(makeDeckListCard("Brainstorm"), { quantity: 1 });
        const bolt = makeDeckListLine(makeDeckListCard("Lightning Bolt"), { quantity: 1 });
        const zone: ChosenCommandZone = {
            commander: makeCommanderResult("Will Kenrith"),
            partner: makeCommanderResult("Rowan Kenrith"),
            signatureSpell: makeCommanderResult("Brainstorm"),
            partnerSignatureSpell: makeCommanderResult("Lightning Bolt")
        };

        expect(effectiveLines([brainstorm, bolt], {}, {}, zone).map(line => line.deduped)).toEqual([1, 1]);
    });

    it("does not dedupe out of the sideboard", () => {
        const side = makeDeckListLine(makeDeckListCard("Krenko, Mob Boss"), { zone: "side" });
        const zone = { ...noCommandZone, commander: makeCommanderResult("Krenko, Mob Boss") };

        expect(effectiveLines([side], {}, {}, zone)[0].deduped).toBe(0);
    });

    it("drops the category of a companion line", () => {
        const companion = makeDeckListLine(makeDeckListCard("Lurrus"), { zone: "companion", category: "Value" });
        const main = makeDeckListLine(makeDeckListCard("Ramp"), { category: "Value" });

        expect(effectiveLines([companion, main], {}, {}, noCommandZone).map(line => line.category)).toEqual([
            null,
            "Value"
        ]);
    });
});

describe("blockingLines", () => {
    it("blocks on unresolved lines until each is replaced or excluded", () => {
        const a = makeDeckListLine(null);
        const b = makeDeckListLine(null);
        const c = makeDeckListLine(null);
        const resolved = makeDeckListLine();
        const choices = choicesFor(
            [a.line, { excluded: true }],
            [b.line, { replacement: { card: makeDeckListCard(), availability: null } }]
        );

        expect(blockingLines([a, b, c, resolved], choices)).toEqual([c]);
    });
});

describe("lineWarnings", () => {
    it("counts copies across lines and the command zone", () => {
        const bolt = makeDeckListCard("Lightning Bolt", { copy_limit: 4 });
        const main = makeDeckListLine(bolt, { quantity: 3 });
        const side = makeDeckListLine(bolt, { quantity: 1, zone: "side" });
        const ring = makeDeckListLine(makeDeckListCard("Sol Ring", { copy_limit: 1 }));
        const effective = effectiveLines([main, side, ring], {}, {}, noCommandZone);

        // 3 + 1 Bolts is exactly the limit; one more makes it too many.
        expect(lineWarnings(effective, noCommandZone, false)[main.line]).toEqual([]);
        const more = effectiveLines(
            [main, makeDeckListLine(bolt, { quantity: 2, zone: "side" })],
            {},
            {},
            noCommandZone
        );
        expect(lineWarnings(more, noCommandZone, false)[main.line]).toEqual(["too_many_copies"]);

        // A singleton card that is also the commander is one copy too many.
        const commanderRing = {
            ...noCommandZone,
            commander: makeCommanderResult("Sol Ring", { color_identity: null })
        };
        const twoRings = effectiveLines([makeDeckListLine(ring.card, { quantity: 2 })], {}, {}, commanderRing);
        expect(Object.values(lineWarnings(twoRings, commanderRing, false))[0]).toEqual(["too_many_copies"]);
    });

    it("gives the maybeboard no warning and counts it toward no copy limit", () => {
        const bolt = makeDeckListCard("Lightning Bolt", { copy_limit: 4, is_legal: false, color_identity: "R" });
        const main = makeDeckListLine(makeDeckListCard("Lightning Bolt", { copy_limit: 4 }), { quantity: 4 });
        const maybe = makeDeckListLine(bolt, { quantity: 3, zone: "maybe" });
        const zone = { ...noCommandZone, commander: makeCommanderResult("Talrand", { color_identity: "U" }) };
        const warnings = lineWarnings(effectiveLines([main, maybe], {}, {}, zone), zone, true);

        expect(warnings[main.line]).toEqual(["color_identity"]);
        expect(warnings[maybe.line]).toEqual([]);
    });

    it("never limits a card without a copy limit", () => {
        const mountain = makeDeckListLine(makeDeckListCard("Mountain", { copy_limit: null }), { quantity: 40 });

        expect(
            lineWarnings(effectiveLines([mountain], {}, {}, noCommandZone), noCommandZone, false)[mountain.line]
        ).toEqual([]);
    });

    it("flags colours outside the command zone only where identity is enforced and a commander is chosen", () => {
        const blue = makeDeckListLine(makeDeckListCard("Counterspell", { color_identity: "U" }));
        const red = makeDeckListLine(makeDeckListCard("Shock", { color_identity: "R" }));
        const colourless = makeDeckListLine(makeDeckListCard("Sol Ring", { color_identity: null }));
        const lines = [blue, red, colourless];
        const zone = { ...noCommandZone, commander: makeCommanderResult("Krenko, Mob Boss", { color_identity: "R" }) };
        const effective = effectiveLines(lines, {}, {}, zone);

        expect(lines.map(line => lineWarnings(effective, zone, true)[line.line])).toEqual([["color_identity"], [], []]);
        expect(lineWarnings(effective, zone, false)[blue.line]).toEqual([]);
        expect(lineWarnings(effective, noCommandZone, true)[blue.line]).toEqual([]);
    });

    it("widens the identity with the partner", () => {
        const blue = makeDeckListLine(makeDeckListCard("Counterspell", { color_identity: "U" }));
        const zone = {
            ...noCommandZone,
            commander: makeCommanderResult("Akiri", { color_identity: "RW" }),
            partner: makeCommanderResult("Thrasios", { color_identity: "GU" })
        };

        expect(lineWarnings(effectiveLines([blue], {}, {}, zone), zone, true)[blue.line]).toEqual([]);
    });

    it("flags a card that is not legal", () => {
        const banned = makeDeckListLine(makeDeckListCard("Mana Drain", { is_legal: false }));

        expect(
            lineWarnings(effectiveLines([banned], {}, {}, noCommandZone), noCommandZone, false)[banned.line]
        ).toEqual(["not_legal"]);
    });
});

describe("withinIdentity", () => {
    it.each([
        ["R", "R", true],
        ["UR", "R", false],
        [null, "", true],
        ["G", "BG", true]
    ])("%s within %s → %s", (card, identity, expected) => {
        expect(withinIdentity(card, identity)).toBe(expected);
    });
});

describe("zoneTotals and submissionRows", () => {
    it("counts the command zone into the main deck and leaves out emptied lines", () => {
        const krenko = makeDeckListLine(makeDeckListCard("Krenko, Mob Boss"));
        const mountains = makeDeckListLine(makeDeckListCard("Mountain"), { quantity: 30, category: "Lands" });
        const side = makeDeckListLine(makeDeckListCard("Pyroblast"), { zone: "side", quantity: 2, finish: "foil" });
        const maybe = makeDeckListLine(makeDeckListCard("Goblin Lackey"), {
            zone: "maybe",
            quantity: 3,
            category: "Ignored"
        });
        const zone = { ...noCommandZone, commander: makeCommanderResult("Krenko, Mob Boss") };
        const effective = effectiveLines(makeParseResult([krenko, mountains, side, maybe]).lines, {}, {}, zone);

        expect(zoneTotals(effective, zone)).toEqual({ main: 31, side: 2, maybe: 3, companion: 0 });
        expect(submissionRows(effective)).toEqual([
            {
                oracle_card_id: "oracle-Mountain",
                default_card_id: "printing-Mountain",
                quantity: 30,
                zone: "main",
                category: "Lands",
                finish: null
            },
            {
                oracle_card_id: "oracle-Pyroblast",
                default_card_id: "printing-Pyroblast",
                quantity: 2,
                zone: "side",
                category: null,
                finish: "foil"
            },
            {
                oracle_card_id: "oracle-Goblin Lackey",
                default_card_id: "printing-Goblin Lackey",
                quantity: 3,
                zone: "maybe",
                category: null,
                finish: null
            }
        ]);
    });
});

describe("commandZonePrintings", () => {
    const marchesa = makeDeckListCard("Queen Marchesa", { default_card_id: "printing-cmr-531" });
    const zoneOf = (commander: string) => ({ ...noCommandZone, commander: makeCommanderResult(commander) });

    it("keeps the printing and finish of a pre-filled card, and of no card left out of the zone", () => {
        const zone = zoneOf("Krenko, Mob Boss");
        const prefilled = {
            printings: { "oracle-Krenko, Mob Boss": "printing-ddt-52", "oracle-Picked Over": "printing-x" },
            finishes: { "oracle-Krenko, Mob Boss": "foil" as const, "oracle-Picked Over": "etched" as const }
        };

        expect(commandZonePrintings(zone, prefilled, [])).toEqual({
            printings: { "oracle-Krenko, Mob Boss": "printing-ddt-52" },
            finishes: { "oracle-Krenko, Mob Boss": "foil" }
        });
    });

    it("gives a card picked from the list the printing and finish of the line it took its copy from", () => {
        const zone = zoneOf("Queen Marchesa");
        const lines = [makeDeckListLine(marchesa, { finish: "etched" }), makeDeckListLine()];
        const effective = effectiveLines(makeParseResult(lines).lines, {}, {}, zone);

        expect(commandZonePrintings(zone, { printings: {}, finishes: {} }, effective)).toEqual({
            printings: { "oracle-Queen Marchesa": "printing-cmr-531" },
            finishes: { "oracle-Queen Marchesa": "etched" }
        });
    });

    it("gives a card the picker found by a flavor name that printing, unless a line gave it its copy", () => {
        const zone = {
            ...noCommandZone,
            commander: makeCommanderResult("Queen Marchesa", { printing_id: "printing-flavor" })
        };
        const unpicked = effectiveLines(makeParseResult([makeDeckListLine()]).lines, {}, {}, zone);
        const listed = effectiveLines(makeParseResult([makeDeckListLine(marchesa), makeDeckListLine()]).lines, {}, {}, zone);

        expect(commandZonePrintings(zone, { printings: {}, finishes: {} }, unpicked).printings).toEqual({
            "oracle-Queen Marchesa": "printing-flavor"
        });
        expect(commandZonePrintings(zone, { printings: {}, finishes: {} }, listed).printings).toEqual({
            "oracle-Queen Marchesa": "printing-cmr-531"
        });
    });

    it("gives a picked card nothing when no line of the list held it, or the line no copy", () => {
        const zone = zoneOf("Queen Marchesa");
        const unpicked = effectiveLines(makeParseResult([makeDeckListLine()]).lines, {}, {}, zone);
        // A side-board copy is not taken out for the command zone.
        const side = effectiveLines(
            makeParseResult([makeDeckListLine(marchesa, { zone: "side", finish: "foil" })]).lines,
            {},
            {},
            zone
        );

        expect(commandZonePrintings(zone, { printings: {}, finishes: {} }, unpicked)).toEqual({
            printings: {},
            finishes: {}
        });
        expect(commandZonePrintings(zone, { printings: {}, finishes: {} }, side)).toEqual({
            printings: {},
            finishes: {}
        });
    });
});
