import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import FaceImageLazy from "@/pages/Deck/Cards/FaceImageLazy.vue";
import { makeDeckCard } from "@/test/factories/deckCard.ts";
import type { DeckCardRow, DeckMeta } from "Types/deckPage.ts";
import DeckSampleHandModal from "../DeckSampleHandModal.vue";

const deck = (requiresCommander: boolean): DeckMeta => ({
    id: "deck-1",
    name: "Deck",
    description: null,
    format: requiresCommander ? "commander" : "modern",
    state: "built",
    visibility: "private",
    colors: "G",
    bracket: null,
    suggested_bracket: null,
    card_count: { main: 60, companion: 0, side: 0 },
    total_worth: 0,
    max_sideboard_size: 15,
    max_copies: 4,
    is_singleton: requiresCommander,
    enforces_color_identity: requiresCommander,
    allows_companion: true,
    requires_commander: requiresCommander,
    banned_as_companion: [],
    uses_game_changer_list: requiresCommander,
    last_activity: "2026-12-19T00:00:00+00:00",
    hero_card: null
});

/** A 60-card main deck, plus a sideboard and maybeboard that never reach the library. */
const cards: DeckCardRow[] = [
    makeDeckCard({ name: "Forest", quantity: 24 }),
    makeDeckCard({ name: "Elf", quantity: 36 }),
    makeDeckCard({ name: "Sideboard card", quantity: 15, zone: "side" }),
    makeDeckCard({ name: "Maybe card", quantity: 30, zone: "maybe" })
];

/** Always the first remaining card: a shuffle that keeps the order, so the hand is predictable. */
const noShuffle = () => 0.999999;

const render = (rows = cards, requiresCommander = false) =>
    mount(DeckSampleHandModal, {
        props: { cards: rows, deck: deck(requiresCommander), random: noShuffle },
        attachTo: document.body
    });

const hand = (wrapper: ReturnType<typeof render>) =>
    wrapper.findAllComponents(FaceImageLazy).map(image => image.props("name"));
/** A footer button by its label's key; Modal teleports to <body>. */
const button = (key: string) =>
    [...document.querySelectorAll<HTMLButtonElement>("dialog button")].find(b => b.textContent?.includes(key));
const status = () => document.querySelector(".sample-hand__status")?.textContent;

describe("DeckSampleHandModal", () => {
    it("draws seven from the main deck alone", async () => {
        const wrapper = render();
        await wrapper.vm.$nextTick(); // dealt on mount

        expect(hand(wrapper)).toHaveLength(7);
        expect(hand(wrapper).every(name => name === "Forest" || name === "Elf")).toBe(true);
        expect(status()).toBe("pages.deck.sample_hand.deciding");
    });

    it("gives a Commander deck its free first mulligan: no card goes to the bottom", async () => {
        const wrapper = render(cards, true);
        expect(document.querySelector(".sample-hand__rule")?.textContent).toBe("pages.deck.sample_hand.free_mulligan");

        button("pages.deck.sample_hand.mulligan")!.click();
        await wrapper.vm.$nextTick();
        button("pages.deck.sample_hand.keep")!.click();
        await wrapper.vm.$nextTick();

        expect(button("pages.deck.sample_hand.confirm_bottom")).toBeUndefined();
        expect(hand(wrapper)).toHaveLength(7);
    });

    it("gives a Modern deck no free mulligan, and says nothing about one", async () => {
        const wrapper = render(cards, false);
        expect(document.querySelector(".sample-hand__rule")).toBeNull();

        button("pages.deck.sample_hand.mulligan")!.click();
        await wrapper.vm.$nextTick();
        button("pages.deck.sample_hand.keep")!.click();
        await wrapper.vm.$nextTick();

        expect(button("pages.deck.sample_hand.confirm_bottom")).toBeDefined();
    });

    it("keeps after a mulligan by choosing a card for the bottom, then draws", async () => {
        const wrapper = render();

        button("pages.deck.sample_hand.mulligan")!.click();
        await wrapper.vm.$nextTick();
        button("pages.deck.sample_hand.keep")!.click();
        await wrapper.vm.$nextTick();

        const confirm = button("pages.deck.sample_hand.confirm_bottom")!;
        expect(confirm.disabled).toBe(true);

        wrapper.findAllComponents(FaceImageLazy)[0].vm.$emit("preview");
        await wrapper.vm.$nextTick();
        expect(wrapper.findAllComponents(FaceImageLazy)[0].classes()).toContain("sample-hand__card--chosen");
        expect(confirm.disabled).toBe(false);

        confirm.click();
        await wrapper.vm.$nextTick();
        expect(hand(wrapper)).toHaveLength(6);

        button("pages.deck.sample_hand.draw")!.click();
        await wrapper.vm.$nextTick();
        expect(hand(wrapper)).toHaveLength(7);
    });

    it("starts over with a new hand", async () => {
        const wrapper = render();
        button("pages.deck.sample_hand.keep")!.click();
        await wrapper.vm.$nextTick();
        button("pages.deck.sample_hand.draw")!.click();
        await wrapper.vm.$nextTick();

        button("pages.deck.sample_hand.new_hand")!.click();
        await wrapper.vm.$nextTick();

        expect(hand(wrapper)).toHaveLength(7);
        expect(button("pages.deck.sample_hand.keep")).toBeDefined();
    });

    it("says so when the main deck is empty", () => {
        render([makeDeckCard({ zone: "side" })]);

        expect(document.querySelector("dialog")?.textContent).toContain("pages.deck.sample_hand.empty");
        expect(button("pages.deck.sample_hand.keep")).toBeUndefined();
    });
});
