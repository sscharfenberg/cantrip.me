import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { makeDeckCard } from "@/test/factories/deckCard.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckNavigationSampleHand from "../DeckNavigationSampleHand.vue";

const deck = { id: "deck-1", requires_commander: false } as DeckMeta;

const render = (cards = [makeDeckCard()]) =>
    mount(DeckNavigationSampleHand, {
        props: { deck, cards },
        global: { stubs: { DeckSampleHandModal: true } }
    });

describe("DeckNavigationSampleHand", () => {
    it("opens the sample hand", async () => {
        const wrapper = render();
        expect(wrapper.findComponent({ name: "DeckSampleHandModal" }).exists()).toBe(false);

        await wrapper.get("button").trigger("click");

        expect(wrapper.findComponent({ name: "DeckSampleHandModal" }).exists()).toBe(true);
    });

    it("offers none without a main deck to draw from", () => {
        expect(render([makeDeckCard({ zone: "side" })]).find("button").exists()).toBe(false);
    });
});
