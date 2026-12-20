// @vitest-environment node

import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import type { DeckCombo } from "Types/deckCombos.ts";
import { useDeckCombos } from "../useDeckCombos.ts";

const URL = "/api/decks/deck-1/combos";
const combo = (id: string, inDeck: boolean[]): DeckCombo => ({
    id,
    url: `https://commanderspellbook.com/combo/${id}/`,
    cards: inDeck.map((held, i) => ({
        oracle_id: `oracle-${id}-${i}`,
        name: `Card ${i}`,
        in_deck: held,
        default_card_id: null,
        card_image_0: null,
        card_image_1: null
    })),
    requirements: [],
    produces: []
});

let http: FetchMock;
beforeEach(() => {
    http = installFetchMock();
});

describe("useDeckCombos", () => {
    it("splits the combos into those the deck holds and those it is short of", async () => {
        http.json(URL, { combos: [combo("a", [true, true]), combo("b", [true, false])], more: true });
        const combos = useDeckCombos(() => "deck-1");

        await combos.load();

        expect(combos.held.value.map(c => c.id)).toEqual(["a"]);
        expect(combos.missing.value.map(c => c.id)).toEqual(["b"]);
        expect(combos.more.value).toBe(true);
        expect(combos.loaded.value).toBe(true);
    });

    it("moves a combo over once the card it missed is in the deck", async () => {
        http.json(URL, { combos: [combo("b", [true, false])], more: false });
        const combos = useDeckCombos(() => "deck-1");
        await combos.load();

        combos.markInDeck("oracle-b-1");

        expect(combos.held.value.map(c => c.id)).toEqual(["b"]);
        expect(combos.missing.value).toEqual([]);
    });

    it("asks once more after a lookup that was asked for again while it ran", async () => {
        let release: () => void = () => {};
        const answers = [
            { combos: [combo("old", [true, true])], more: false },
            { combos: [combo("new", [true, true])], more: false }
        ];
        http.on(URL, async () => {
            const body = answers.shift();
            if (http.callsTo(URL).length === 1) await new Promise<void>(resolve => (release = resolve));
            return new Response(JSON.stringify(body), { headers: { "Content-Type": "application/json" } });
        });
        const combos = useDeckCombos(() => "deck-1");

        const first = combos.load();
        await combos.load();
        release();
        await first;

        expect(http.callsTo(URL)).toHaveLength(2);
        expect(combos.held.value.map(c => c.id)).toEqual(["new"]);
    });

    it("tells its own limit apart from Commander Spellbook failing", async () => {
        const combos = useDeckCombos(() => "deck-1");

        http.json(URL, { message: "Too Many Attempts." }, 429);
        await combos.load();
        expect([combos.failed.value, combos.throttled.value]).toEqual([true, true]);

        http.json(URL, { message: "unavailable" }, 503);
        await combos.load();
        expect([combos.failed.value, combos.throttled.value]).toEqual([true, false]);
    });
});
