// @vitest-environment node
import { describe, expect, it } from "vitest";
import { completionOf, filterSets, percentOf, progressOf, setsInView, sortSets } from "@/utils/setCompletion.ts";
import type { SetCompletionRow } from "Types/setCompletion";

const row = (overrides: Partial<SetCompletionRow>): SetCompletionRow => ({
    code: "tst",
    name: "Test",
    path: null,
    set_type: "expansion",
    released_at: "2020-01-01",
    set: { owned: 1, total: 10 },
    master: { owned: 1, total: 20 },
    value: 0,
    ...overrides
});

describe("progressOf", () => {
    it("reads the main set in the main set view", () => {
        expect(progressOf(row({}), "set")).toEqual({ owned: 1, total: 10 });
    });

    it("reads the master set in the master view", () => {
        expect(progressOf(row({}), "master")).toEqual({ owned: 1, total: 20 });
    });

    it("falls back to the master set where the set has no main set", () => {
        expect(progressOf(row({ set: null }), "set")).toEqual({ owned: 1, total: 20 });
    });
});

describe("completionOf / percentOf", () => {
    it("rounds down, so an almost complete set never reads 100%", () => {
        expect(percentOf({ owned: 249, total: 250 })).toBe(99);
        expect(percentOf({ owned: 250, total: 250 })).toBe(100);
    });

    it("counts an empty view as complete", () => {
        expect(completionOf({ owned: 0, total: 0 })).toBe(1);
    });
});

describe("sortSets", () => {
    const alpha = row({
        code: "a",
        name: "Alpha",
        released_at: "1993-08-05",
        set: { owned: 5, total: 10 },
        master: { owned: 5, total: 100 },
        value: 10
    });
    const beta = row({
        code: "b",
        name: "Beta",
        released_at: null,
        set: { owned: 2, total: 10 },
        master: { owned: 50, total: 100 },
        value: 0.5
    });
    // Named so that name order disagrees with every tie-break by cards owned.
    const gamma = row({
        code: "g",
        name: "Aether",
        released_at: "2024-01-01",
        set: { owned: 1, total: 2 },
        master: { owned: 1, total: 2 },
        value: 30
    });
    const codes = (rows: SetCompletionRow[]): string[] => rows.map(r => r.code);

    it("puts the most complete first, ties to the bigger collection", () => {
        expect(codes(sortSets([beta, gamma, alpha], "completion", "set"))).toEqual(["a", "g", "b"]);
    });

    it("judges completion by the view shown", () => {
        expect(codes(sortSets([alpha, beta, gamma], "completion", "master"))).toEqual(["b", "g", "a"]);
    });

    it("puts the newest release first and undated sets last", () => {
        expect(codes(sortSets([beta, alpha, gamma], "released", "set"))).toEqual(["g", "a", "b"]);
        expect(codes(sortSets([alpha, beta], "released", "set"))).toEqual(["a", "b"]);
        expect(codes(sortSets([beta, alpha], "released", "set"))).toEqual(["a", "b"]);
    });

    it("puts the most unique cards owned first, by the view shown", () => {
        expect(codes(sortSets([gamma, beta, alpha], "owned", "set"))).toEqual(["a", "b", "g"]);
        expect(codes(sortSets([gamma, alpha, beta], "owned", "master"))).toEqual(["b", "a", "g"]);
    });

    it("breaks a tie in unique cards by completion, then name", () => {
        const done = row({ code: "z", name: "Zeta", set: { owned: 5, total: 5 } });
        const alsoAlpha = row({ code: "x", name: "Xi", set: { owned: 5, total: 10 } });
        expect(codes(sortSets([alsoAlpha, alpha, done], "owned", "set"))).toEqual(["z", "a", "x"]);
    });

    it("puts the most valuable first, ties by name", () => {
        expect(codes(sortSets([beta, alpha, gamma], "value", "set"))).toEqual(["g", "a", "b"]);
        const twin = row({ code: "t", name: "Aaa", value: 10 });
        expect(codes(sortSets([alpha, twin], "value", "set"))).toEqual(["t", "a"]);
    });

    it("sorts by name", () => {
        expect(codes(sortSets([beta, alpha, gamma], "name", "set"))).toEqual(["g", "a", "b"]);
    });

    it("leaves the given list alone", () => {
        const rows = [alpha, gamma];
        sortSets(rows, "name", "set");
        expect(codes(rows)).toEqual(["a", "g"]);
    });
});

describe("filterSets", () => {
    const mh1 = row({ code: "mh1", name: "Modern Horizons" });
    const mh2 = row({ code: "mh2", name: "Modern Horizons 2" });
    const eclat = row({ code: "ecl", name: "Éclat Lorwyn" });
    const rows = [mh1, mh2, eclat];
    const codes = (query: string) => filterSets(rows, query).map(r => r.code);

    it("finds a set by its code, which its name does not contain", () => {
        expect(codes("mh2")).toEqual(["mh2"]);
    });

    it("finds sets by a word of their name", () => {
        expect(codes("horizons")).toEqual(["mh1", "mh2"]);
    });

    it("keeps only the sets that contain every word, in code or name", () => {
        expect(codes("horizons 2")).toEqual(["mh2"]);
        expect(codes("mh1 modern")).toEqual(["mh1"]);
    });

    it("ignores case and accents", () => {
        expect(codes("ECLAT")).toEqual(["ecl"]);
        expect(filterSets([row({ code: "x", name: "Eclat" })], "éclat")).toHaveLength(1);
    });

    it("keeps every row, in its order, for an empty query", () => {
        expect(codes("   ")).toEqual(["mh1", "mh2", "ecl"]);
    });

    it("keeps nothing when no set matches", () => {
        expect(codes("zendikar")).toEqual([]);
    });
});

describe("setsInView", () => {
    const asPrinted = row({ code: "one", set: { owned: 3, total: 271 }, master: { owned: 4, total: 479 } });
    const beyondPrintedSize = row({ code: "c21", set: { owned: 0, total: 81 }, master: { owned: 1, total: 409 } });
    const unsized = row({ code: "dsk", set: null, master: { owned: 2, total: 400 } });
    const rows = [asPrinted, beyondPrintedSize, unsized];

    it("leaves out of the set view a set whose owned cards all lie beyond its printed size", () => {
        expect(setsInView(rows, "set").map(r => r.code)).toEqual(["one", "dsk"]);
    });

    it("lists every set in the master set view", () => {
        expect(setsInView(rows, "master").map(r => r.code)).toEqual(["one", "c21", "dsk"]);
    });
});
