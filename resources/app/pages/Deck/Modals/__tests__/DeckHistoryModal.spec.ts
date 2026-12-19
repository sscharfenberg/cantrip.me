import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import type { DeckHistoryEvent } from "Types/deckHistory.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckHistoryModal from "../DeckHistoryModal.vue";

const URL = "/api/decks/deck-1/history";
const deck = { id: "deck-1", name: "Goblins" } as DeckMeta;
const added = (id: number, name: string, createdAt: string, batch = `b${id}`): DeckHistoryEvent => ({
    id,
    batch,
    kind: "quantity",
    card: { oracle_card_id: `o${id}`, name },
    quantity: 1,
    details: { zone: "main" },
    created_at: createdAt
});

let fetchMock: FetchMock;
const render = async () => {
    const wrapper = mount(DeckHistoryModal, { props: { deck }, attachTo: document.body });
    await flushPromises();
    return wrapper;
};
/** Modal teleports to <body>. */
const text = () => document.querySelector("dialog")?.textContent ?? "";
const moreButton = () =>
    [...document.querySelectorAll<HTMLButtonElement>("dialog button")].find(b =>
        b.textContent?.includes("pages.deck.history.more")
    );

describe("DeckHistoryModal", () => {
    beforeEach(() => {
        fetchMock = installFetchMock();
    });

    it("loads the history when it opens and lists each day's entries under its date", async () => {
        fetchMock.json(URL, {
            events: [
                added(2, "Goblin Guide", "2026-12-19T20:00:00"),
                added(1, "Lightning Bolt", "2026-12-18T09:00:00")
            ],
            next_before: null
        });

        await render();

        expect(fetchMock.callsTo(URL)).toHaveLength(1);
        const dates = [...document.querySelectorAll(".deck-history__date")].map(h => h.textContent);
        expect(dates).toEqual(["19.12.2026", "18.12.2026"]);
        expect(document.querySelectorAll(".deck-history__entry")).toHaveLength(2);
        expect(moreButton()).toBeUndefined();
    });

    it("offers older changes while there are any and loads them below", async () => {
        fetchMock.on(URL, call =>
            Response.json(
                call.url === URL
                    ? { events: [added(2, "Goblin Guide", "2026-12-19T20:00:00")], next_before: 2 }
                    : { events: [added(1, "Lightning Bolt", "2026-12-01T09:00:00")], next_before: null }
            )
        );
        await render();

        moreButton()!.click();
        await flushPromises();

        expect(document.querySelectorAll(".deck-history__entry")).toHaveLength(2);
        expect(moreButton()).toBeUndefined();
    });

    it("shows a change's time once and its first five entries, the rest on request", async () => {
        fetchMock.json(URL, {
            events: [7, 6, 5, 4, 3, 2, 1].map(id => added(id, `Card ${id}`, "2026-12-19T20:00:00", "mode-switch")),
            next_before: null
        });
        await render();
        expect(document.querySelectorAll(".deck-history__time")).toHaveLength(1);
        expect(document.querySelectorAll(".deck-history__entry")).toHaveLength(5);
        const showMore = [...document.querySelectorAll<HTMLButtonElement>("dialog button")].find(b =>
            b.textContent?.includes("pages.deck.history.show_more")
        );

        showMore!.click();
        await flushPromises();

        expect(document.querySelectorAll(".deck-history__entry")).toHaveLength(7);
    });

    it("says when there is nothing yet", async () => {
        fetchMock.json(URL, { events: [], next_before: null });

        await render();

        expect(text()).toContain("pages.deck.history.empty");
    });

    it("says when the history cannot be loaded", async () => {
        fetchMock.status(URL, 500);

        await render();

        expect(text()).toContain("pages.deck.history.failed");
        expect(text()).not.toContain("pages.deck.history.empty");
    });
});
