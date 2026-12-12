import { flushPromises, mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import type { DeckSearchResult } from "Types/deckPage.ts";
import CardAddModalResults from "../CardAddModalResults.vue";

const hit = (): DeckSearchResult => ({
    oracle_id: "oracle-1",
    name: "Lightning Bolt",
    cmc: 1,
    color_identity: "R",
    printing: {
        id: "printing-1",
        name: "Lightning Bolt",
        card_image_0: "/card-images/lea/lightning-bolt--0.jpg",
        card_image_1: null,
        artist: "Christopher Rush",
        cn: "161",
        finishes: ["nonfoil"],
        set: { name: "Limited Edition Alpha", code: "lea", path: "/set/lea.svg" }
    }
});

const render = (hasSideboard: boolean, toMaybeboard = false) =>
    mount(CardAddModalResults, {
        props: { results: [hit()], hasSideboard, toMaybeboard, adding: false },
        attachTo: document.body
    });

describe("CardAddModalResults — keyboard", () => {
    it("adds a result with Enter, as a click would", async () => {
        const wrapper = render(false);
        const item = wrapper.find(".card-add-results__item");

        expect(item.attributes("tabindex")).toBe("0");
        expect(item.attributes("aria-label")).toBe("pages.deck.add.add_card");
        await item.trigger("keydown", { key: "Enter" });

        expect(wrapper.emitted("add")).toEqual([[hit(), "main"]]);
    });

    it("opens the zone picker with Space and moves focus into it", async () => {
        const wrapper = render(true);

        await wrapper.find(".card-add-results__item").trigger("keydown", { key: " " });
        await flushPromises();

        const picker = wrapper.find(".card-add-results__zone-picker");
        expect(picker.exists()).toBe(true);
        expect(document.activeElement).toBe(picker.find("button").element);
    });

    it("leaves Enter on a zone button to that button", async () => {
        // Cancelling the keydown would stop the browser turning it into the
        // button's click, so the picker could not be used from the keyboard.
        const wrapper = render(true);
        await wrapper.find(".card-add-results__item").trigger("click");
        const button = wrapper.find(".card-add-results__zone-picker button").element;

        const notCancelled = button.dispatchEvent(
            new KeyboardEvent("keydown", { key: "Enter", bubbles: true, cancelable: true })
        );

        expect(notCancelled).toBe(true);
        expect(wrapper.emitted("add")).toBeUndefined();
    });

    it.each([false, true])(
        "adds straight to the maybeboard while its switch is on (sideboard: %s)",
        async hasSideboard => {
            const wrapper = render(hasSideboard, true);

            await wrapper.find(".card-add-results__item").trigger("click");

            expect(wrapper.find(".card-add-results__zone-picker").exists()).toBe(false);
            expect(wrapper.emitted("add")).toEqual([[hit(), "maybe"]]);
        }
    );
});
