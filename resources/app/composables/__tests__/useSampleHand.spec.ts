// @vitest-environment node
import { describe, expect, it } from "vitest";
import { useSampleHand } from "../useSampleHand.ts";

/** mulberry32: a small seedable PRNG, so a shuffle is the same every run. */
const seeded = (seed: number) => () => {
    seed = (seed + 0x6d2b79f5) | 0;
    let t = seed;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
};

/** A 60-card deck: 20 Forests, 40 one-ofs. */
const deck = [
    { id: "forest", quantity: 20 },
    ...Array.from({ length: 40 }, (_, index) => ({ id: `spell-${index}`, quantity: 1 }))
];

const start = (free = false, seed = 1) => {
    const game = useSampleHand(deck, free, seeded(seed));
    game.newGame();
    return game;
};

/** Every copy's key, wherever it is. */
const allKeys = (game: ReturnType<typeof start>) =>
    [...game.hand.value, ...game.library.value].map(copy => copy.key).sort();

describe("useSampleHand — dealing", () => {
    it("deals seven cards from the whole deck, one entry per copy", () => {
        const game = start();

        expect(game.hand.value).toHaveLength(7);
        expect(game.library.value).toHaveLength(53);
        expect(new Set(allKeys(game)).size).toBe(60);
        expect(allKeys(game).filter(key => key.startsWith("forest:"))).toHaveLength(20);
        expect(game.phase.value).toBe("deciding");
    });

    it("shuffles: another seed, another hand; the same seed, the same hand", () => {
        const keys = (seed: number) => start(false, seed).hand.value.map(copy => copy.key);

        expect(keys(1)).toEqual(keys(1));
        expect(keys(1)).not.toEqual(keys(2));
    });

    it("holds the whole deck in hand when it has fewer than seven cards", () => {
        const game = useSampleHand([{ id: "a", quantity: 3 }], false, seeded(1));
        game.newGame();

        expect(game.hand.value).toHaveLength(3);
        expect(game.library.value).toHaveLength(0);
    });
});

describe("useSampleHand — the London mulligan", () => {
    it("shuffles the hand back and deals seven again", () => {
        const game = start();
        const first = game.hand.value.map(copy => copy.key);

        game.mulligan();

        expect(game.mulligans.value).toBe(1);
        expect(game.hand.value).toHaveLength(7);
        expect(game.hand.value.map(copy => copy.key)).not.toEqual(first);
        expect(new Set(allKeys(game)).size).toBe(60);
    });

    it("puts one card on the bottom per mulligan, chosen from the kept hand", () => {
        const game = start();
        game.mulligan();
        game.mulligan();

        game.keep();
        expect(game.phase.value).toBe("bottom");
        expect(game.toBottom.value).toBe(2);

        const [first, second, third] = game.hand.value.map(copy => copy.key);
        game.toggleBottom(first);
        game.toggleBottom(second);
        game.toggleBottom(third); // a third is one too many
        expect(game.chosen.value).toEqual([first, second]);

        game.confirmBottom();

        expect(game.phase.value).toBe("playing");
        expect(game.hand.value).toHaveLength(5);
        expect(game.library.value.slice(-2).map(copy => copy.key)).toEqual([first, second]);
    });

    it("takes a choice back", () => {
        const game = start();
        game.mulligan();
        game.keep();
        const key = game.hand.value[0].key;

        game.toggleBottom(key);
        game.toggleBottom(key);

        expect(game.chosen.value).toEqual([]);
    });

    it("puts nothing on the bottom until enough cards are chosen", () => {
        const game = start();
        game.mulligan();
        game.mulligan();
        game.keep();
        game.toggleBottom(game.hand.value[0].key);

        game.confirmBottom();

        expect(game.phase.value).toBe("bottom");
        expect(game.hand.value).toHaveLength(7);
    });

    it("puts the whole hand on the bottom when it holds fewer cards than are owed", () => {
        const game = useSampleHand([{ id: "a", quantity: 2 }], false, seeded(1));
        game.newGame();
        game.mulligan();
        game.mulligan();
        game.mulligan();
        game.keep();
        expect(game.toBottom.value).toBe(3);

        game.hand.value.map(copy => copy.key).forEach(game.toggleBottom);
        expect(game.canConfirmBottom.value).toBe(true);
        game.confirmBottom();

        expect(game.hand.value).toHaveLength(0);
        expect(game.library.value).toHaveLength(2);
    });

    it("keeps a hand without mulligans straight away", () => {
        const game = start();

        game.keep();

        expect(game.phase.value).toBe("playing");
        expect(game.hand.value).toHaveLength(7);
    });

    it("makes the first mulligan free when asked: nothing to put on the bottom", () => {
        const game = start(true);
        game.mulligan();

        game.keep();

        expect(game.toBottom.value).toBe(0);
        expect(game.phase.value).toBe("playing");
        expect(game.hand.value).toHaveLength(7);
    });

    it("counts the second mulligan even when the first is free", () => {
        const game = start(true);
        game.mulligan();
        game.mulligan();

        expect(game.toBottom.value).toBe(1);
    });

    it("stops offering mulligans once a kept hand would hold nothing", () => {
        const game = start();
        for (let i = 0; i < 10; i++) game.mulligan();

        expect(game.mulligans.value).toBe(7);
        expect(game.canMulligan.value).toBe(false);
    });

    it("offers no mulligan once the hand is kept", () => {
        const game = start();
        game.keep();

        game.mulligan();

        expect(game.mulligans.value).toBe(0);
    });
});

describe("useSampleHand — drawing and starting over", () => {
    it("draws the library's top card, once the hand is kept", () => {
        const game = start();
        const top = game.library.value[0].key;

        game.draw();
        expect(game.hand.value).toHaveLength(7);

        game.keep();
        game.draw();

        expect(game.hand.value[game.hand.value.length - 1].key).toBe(top);
        expect(game.library.value).toHaveLength(52);
        expect(game.drawn.value).toBe(1);
    });

    it("draws nothing from an empty library", () => {
        const game = useSampleHand([{ id: "a", quantity: 8 }], false, seeded(1));
        game.newGame();
        game.keep();
        game.draw();

        game.draw();

        expect(game.hand.value).toHaveLength(8);
        expect(game.canDraw.value).toBe(false);
    });

    it("starts over with a fresh shuffle and no mulligans", () => {
        const game = start();
        game.mulligan();
        game.keep();
        game.toggleBottom(game.hand.value[0].key);
        game.confirmBottom();
        game.draw();

        game.newGame();

        expect(game.mulligans.value).toBe(0);
        expect(game.drawn.value).toBe(0);
        expect(game.phase.value).toBe("deciding");
        expect(game.hand.value).toHaveLength(7);
        expect(new Set(allKeys(game)).size).toBe(60);
    });
});
