// @vitest-environment node
import { describe, expect, it } from "vitest";
import { cardsSeenBy, chanceToDrawAtLeast, drawOddsTable } from "../drawOdds.ts";

describe("chanceToDrawAtLeast", () => {
    it("matches the classic four-of in a 60-card opening hand", () => {
        // 1 − C(56, 7) / C(60, 7)
        expect(chanceToDrawAtLeast(60, 4, 7, 1)).toBeCloseTo(0.3995, 4);
    });

    it("counts 'at least two' and 'at least three' too", () => {
        // 17 lands in 40 cards, 7 seen — exact values from integer binomials
        expect(chanceToDrawAtLeast(40, 17, 7, 2)).toBeCloseTo(0.894802, 5);
        expect(chanceToDrawAtLeast(40, 17, 7, 3)).toBeCloseTo(0.649342, 5);
    });

    it("handles a Commander deck's numbers without overflowing", () => {
        // 37 lands in a 99-card library, 15 cards seen; C(99, 15) is ~10¹⁶
        expect(chanceToDrawAtLeast(99, 37, 15, 3)).toBeCloseTo(0.968875, 5);
    });

    it("is certain when every card is one of them, and impossible when none is", () => {
        expect(chanceToDrawAtLeast(60, 60, 7, 3)).toBe(1);
        expect(chanceToDrawAtLeast(60, 0, 7, 1)).toBe(0);
    });

    it("is impossible to draw more of them than there are, or than the cards seen", () => {
        expect(chanceToDrawAtLeast(60, 2, 7, 3)).toBe(0);
        expect(chanceToDrawAtLeast(60, 10, 2, 3)).toBe(0);
    });

    it("counts draws beyond the library as the whole library", () => {
        expect(chanceToDrawAtLeast(5, 2, 9, 2)).toBe(1);
    });
});

describe("cardsSeenBy", () => {
    it("draws no card on turn 1 on the play, one on the draw", () => {
        expect(cardsSeenBy(1, true)).toBe(7);
        expect(cardsSeenBy(1, false)).toBe(8);
        expect(cardsSeenBy(8, true)).toBe(14);
        expect(cardsSeenBy(8, false)).toBe(15);
    });
});

describe("drawOddsTable", () => {
    it("lists turns 1 to 8, each with the chances for at least 1, 2 and 3", () => {
        const table = drawOddsTable(60, 4, true);

        expect(table.map(row => row.turn)).toEqual([1, 2, 3, 4, 5, 6, 7, 8]);
        expect(table.map(row => row.seen)).toEqual([7, 8, 9, 10, 11, 12, 13, 14]);
        expect(table[0].chances[0]).toBeCloseTo(0.3995, 4);
        expect(table[0].chances).toHaveLength(3);
    });

    it("gives better odds on the draw, one card ahead", () => {
        const play = drawOddsTable(60, 4, true);
        const draw = drawOddsTable(60, 4, false);

        expect(draw[0].chances[0]).toBeCloseTo(play[1].chances[0], 10);
        expect(draw[0].chances[0]).toBeGreaterThan(play[0].chances[0]);
    });
});
