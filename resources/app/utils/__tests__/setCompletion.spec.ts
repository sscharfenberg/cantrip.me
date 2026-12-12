// @vitest-environment node
import { describe, expect, it } from "vitest";
import { completionOf, percentOf, progressOf, sortSets } from "@/utils/setCompletion.ts";
import type { SetCompletionRow } from "Types/setCompletion";

const row = (overrides: Partial<SetCompletionRow>): SetCompletionRow => ({
    code: "tst",
    name: "Test",
    path: null,
    set_type: "expansion",
    released_at: "2020-01-01",
    set: { owned: 1, total: 10 },
    master: { owned: 1, total: 20 },
    ...overrides
});

describe("progressOf", () => {
    it("reads the set as printed in the set view", () => {
        expect(progressOf(row({}), "set")).toEqual({ owned: 1, total: 10 });
    });

    it("reads the master set in the master view", () => {
        expect(progressOf(row({}), "master")).toEqual({ owned: 1, total: 20 });
    });

    it("falls back to the master set where no printed size is known", () => {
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
        master: { owned: 5, total: 100 }
    });
    const beta = row({
        code: "b",
        name: "Beta",
        released_at: null,
        set: { owned: 2, total: 10 },
        master: { owned: 50, total: 100 }
    });
    // Named so that name order disagrees with every tie-break by cards owned.
    const gamma = row({
        code: "g",
        name: "Aether",
        released_at: "2024-01-01",
        set: { owned: 1, total: 2 },
        master: { owned: 1, total: 2 }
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

    it("sorts by name", () => {
        expect(codes(sortSets([beta, alpha, gamma], "name", "set"))).toEqual(["g", "a", "b"]);
    });

    it("leaves the given list alone", () => {
        const rows = [alpha, gamma];
        sortSets(rows, "name", "set");
        expect(codes(rows)).toEqual(["a", "g"]);
    });
});
