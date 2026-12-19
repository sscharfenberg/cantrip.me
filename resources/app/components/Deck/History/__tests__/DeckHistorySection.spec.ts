import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it } from "vitest";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import type { DeckHistoryEvent } from "Types/deckHistory.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckHistorySection from "../DeckHistorySection.vue";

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
/** The section, opened: its history loads on the first opening. */
const render = async () => {
    const wrapper = mount(DeckHistorySection, { props: { deck } });
    await wrapper.find(".collapsible__head").trigger("click");
    await flushPromises();
    return wrapper;
};
const buttonWith = (wrapper: Awaited<ReturnType<typeof render>>, key: string) =>
    wrapper.findAll(".deck-history__body button").find(b => b.text().includes(key));

describe("DeckHistorySection", () => {
    beforeEach(() => {
        fetchMock = installFetchMock();
    });

    it("loads nothing until it is opened, and only on the first opening", async () => {
        fetchMock.json(URL, { events: [], next_before: null });
        const wrapper = mount(DeckHistorySection, { props: { deck } });
        await flushPromises();
        expect(fetchMock.callsTo(URL)).toHaveLength(0);
        expect(wrapper.text()).not.toContain("pages.deck.history.empty");

        const head = wrapper.find(".collapsible__head");
        await head.trigger("click");
        await flushPromises();
        expect(fetchMock.callsTo(URL)).toHaveLength(1);

        wrapper.findComponent({ name: "Accordion" }).vm.$emit("toggle", false);
        wrapper.findComponent({ name: "Accordion" }).vm.$emit("toggle", true);
        await flushPromises();
        expect(fetchMock.callsTo(URL)).toHaveLength(1);
    });

    it("lists each day under its date, each change in a frame of its own", async () => {
        fetchMock.json(URL, {
            events: [
                added(3, "Goblin Guide", "2026-12-19T20:00:00"),
                added(2, "Goblin Bushwhacker", "2026-12-19T19:00:00"),
                added(1, "Lightning Bolt", "2026-12-18T09:00:00")
            ],
            next_before: null
        });

        const wrapper = await render();

        const dates = wrapper.findAll(".deck-history__date");
        expect(dates.map(h => h.text())).toEqual(["19.12.2026", "18.12.2026"]);
        expect(dates[0].findComponent({ name: "Icon" }).props("name")).toBe("calendar");
        expect(wrapper.findAll(".deck-history__day")[0].findAll(".deck-history__batch")).toHaveLength(2);
        expect(wrapper.findAll(".deck-history__entry")).toHaveLength(3);
        expect(buttonWith(wrapper, "pages.deck.history.more")).toBeUndefined();
    });

    it("offers older changes while there are any and loads them below", async () => {
        fetchMock.on(URL, call =>
            Response.json(
                call.url === URL
                    ? { events: [added(2, "Goblin Guide", "2026-12-19T20:00:00")], next_before: 2 }
                    : { events: [added(1, "Lightning Bolt", "2026-12-01T09:00:00")], next_before: null }
            )
        );
        const wrapper = await render();

        await buttonWith(wrapper, "pages.deck.history.more")!.trigger("click");
        await flushPromises();

        expect(wrapper.findAll(".deck-history__entry")).toHaveLength(2);
        expect(buttonWith(wrapper, "pages.deck.history.more")).toBeUndefined();
    });

    it("shows a change's time once and its first five entries, the rest on request", async () => {
        fetchMock.json(URL, {
            events: [7, 6, 5, 4, 3, 2, 1].map(id => added(id, `Card ${id}`, "2026-12-19T20:00:00", "mode-switch")),
            next_before: null
        });
        const wrapper = await render();
        expect(wrapper.findAll(".deck-history__time")).toHaveLength(1);
        expect(wrapper.findAll(".deck-history__entry")).toHaveLength(5);

        await buttonWith(wrapper, "pages.deck.history.show_more")!.trigger("click");

        expect(wrapper.findAll(".deck-history__entry")).toHaveLength(7);
    });

    it("says when there is nothing yet", async () => {
        fetchMock.json(URL, { events: [], next_before: null });

        expect((await render()).text()).toContain("pages.deck.history.empty");
    });

    it("says when the history cannot be loaded", async () => {
        fetchMock.status(URL, 500);

        const text = (await render()).text();

        expect(text).toContain("pages.deck.history.failed");
        expect(text).not.toContain("pages.deck.history.empty");
    });
});
