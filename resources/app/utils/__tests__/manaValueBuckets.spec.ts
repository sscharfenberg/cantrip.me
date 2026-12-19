// @vitest-environment node
import { describe, expect, it } from "vitest";
import { bucketDeckManaValues, type DeckManaValue } from "../manaValueBuckets.ts";

const deck = (name: string, average: number): DeckManaValue => ({ id: name, name, colors: null, average });

/** Each bar as [from, deck names]. */
const bars = (decks: DeckManaValue[]) =>
    bucketDeckManaValues(decks).map(bucket => [bucket.from, bucket.decks.map(d => d.name)]);

describe("bucketDeckManaValues", () => {
    it("has no bars without decks", () => {
        expect(bucketDeckManaValues([])).toEqual([]);
    });

    it("puts each deck into the half mana value its average lies in", () => {
        expect(bars([deck("a", 2.49), deck("b", 2.5), deck("c", 2.99), deck("d", 3)])).toEqual([
            [2, ["a"]],
            [2.5, ["b", "c"]],
            [3, ["d"]]
        ]);
    });

    it("keeps the empty bars between the lowest and the highest", () => {
        expect(bars([deck("low", 1.2), deck("high", 3.1)])).toEqual([
            [1, ["low"]],
            [1.5, []],
            [2, []],
            [2.5, []],
            [3, ["high"]]
        ]);
    });

    it("lists a bar's decks lowest average first, then by name", () => {
        expect(bars([deck("z", 2.7), deck("b", 2.6), deck("a", 2.6)])).toEqual([[2.5, ["a", "b", "z"]]]);
    });
});
