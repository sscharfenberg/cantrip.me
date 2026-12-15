import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import DeckNavigationQuickAdd from "../DeckNavigationQuickAdd.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const SEARCH = "/api/decks/deck-1/oracle-cards";
let http: FetchMock;

beforeEach(() => {
    vi.useFakeTimers();
    http = installFetchMock();
});

afterEach(() => {
    vi.useRealTimers();
});

const render = () =>
    mount(DeckNavigationQuickAdd, {
        props: { deckId: "deck-1", enforcesColorIdentity: true, maxCopies: 1, cards: [] },
        attachTo: document.body
    });

/** Type a query and let the debounce fire its search. */
const search = async (wrapper: ReturnType<typeof render>, query: string): Promise<void> => {
    await wrapper.find("input").setValue(query);
    vi.advanceTimersByTime(500);
    await flushPromises();
};

describe("DeckNavigationQuickAdd — the search field", () => {
    it("steps the (i) aside while its spinner shows, and brings it back once the search is done", async () => {
        http.hang(SEARCH);
        const wrapper = render();

        await search(wrapper, "sol ring");

        expect(wrapper.find(".loading-spinner").exists()).toBe(true);
        expect(wrapper.find(".search-tokens-field__help--hidden").exists()).toBe(true);

        http.json(SEARCH, []);
        await search(wrapper, "sol ri");

        expect(wrapper.find(".loading-spinner").exists()).toBe(false);
        expect(wrapper.find(".search-tokens-field__help--hidden").exists()).toBe(false);
    });
});
