import { mount, shallowMount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckNavigation from "../DeckNavigation.vue";
import DeckNavigationHistory from "../DeckNavigationHistory.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const deck = { id: "deck-1", name: "Goblins" } as DeckMeta;

describe("DeckNavigationHistory", () => {
    it("opens the history only when asked — it loads on opening", async () => {
        const wrapper = mount(DeckNavigationHistory, {
            props: { deck },
            global: { stubs: { DeckHistoryModal: true } }
        });
        expect(wrapper.findComponent({ name: "DeckHistoryModal" }).exists()).toBe(false);

        await wrapper.get("button").trigger("click");

        expect(wrapper.findComponent({ name: "DeckHistoryModal" }).exists()).toBe(true);
    });

    it.each([
        [true, true],
        [false, false]
    ])("is in the deck navigation for the deck's owner only (owner: %s)", (ownsDeck, shown) => {
        const navigation = shallowMount(DeckNavigation, {
            props: {
                deck,
                isOwner: false,
                ownsDeck,
                cards: [],
                companion: null,
                companionRoster: [],
                commanderColorIdentity: ""
            }
        });

        expect(navigation.findComponent(DeckNavigationHistory).exists()).toBe(shown);
    });
});
