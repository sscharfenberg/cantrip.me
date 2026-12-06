import { beforeEach, describe, expect, it } from "vitest";
import { replaceUrlHash } from "../urlHash.ts";

describe("replaceUrlHash", () => {
    beforeEach(() => {
        history.replaceState({ page: { component: "Decks/DecksPage" } }, "", "/decks?view=grid");
    });

    it("sets the hash and keeps Inertia's page in the history state", () => {
        const entries = history.length;

        replaceUrlHash("commander");

        expect(window.location.hash).toBe("#commander");
        expect(window.location.search).toBe("?view=grid");
        expect(history.state).toEqual({ page: { component: "Decks/DecksPage" } });
        expect(history.length).toBe(entries);
    });

    it("drops the hash", () => {
        replaceUrlHash("commander");

        replaceUrlHash(null);

        expect(window.location.href.endsWith("/decks?view=grid")).toBe(true);
        expect(history.state).toEqual({ page: { component: "Decks/DecksPage" } });
    });
});
