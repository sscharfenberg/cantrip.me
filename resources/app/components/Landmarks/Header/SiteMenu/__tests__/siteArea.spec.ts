// @vitest-environment node
import { describe, expect, it } from "vitest";
import { siteArea } from "../siteArea.ts";

describe("siteArea", () => {
    it.each([
        ["/collection", "collection"],
        ["/collection/sets/mh2?view=master", "collection"],
        ["/containers", "collection"],
        ["/containers/abc/edit", "collection"],
        ["/decks", "decks"],
        ["/decks/abc#stats", "decks"],
        ["/decks?format=commander", "decks"],
        ["/", null],
        ["/dashboard", null],
        ["/help/brackets", null],
        ["/decksomething", null],
        ["/collectionist", null]
    ])("reads %s as %s", (url, area) => {
        expect(siteArea(url)).toBe(area);
    });
});
