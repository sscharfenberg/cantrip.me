import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { makeCategory, makeDeckCard } from "@/test/factories/deckCard.ts";
import DeckStatsDrawOdds from "../DeckStatsDrawOdds.vue";

const ramp = makeCategory("Ramp");
/**
 * A 60-card library: 20 lands (4 of them in the "Ramp" group), 24 creatures,
 * 12 instants and 4 cards in "Ramp" — plus a sideboard and maybeboard,
 * which are no part of the library.
 */
const cards = [
    makeDeckCard({ type_line: "Basic Land — Forest", quantity: 16 }),
    makeDeckCard({ type_line: "Land", quantity: 4, category_id: ramp.id }),
    makeDeckCard({ type_line: "Creature — Elf", quantity: 24 }),
    makeDeckCard({ type_line: "Instant", quantity: 12 }),
    makeDeckCard({ type_line: "Artifact", quantity: 4, category_id: ramp.id }),
    makeDeckCard({ type_line: "Instant", quantity: 15, zone: "side" }),
    makeDeckCard({ type_line: "Instant", quantity: 9, zone: "maybe" })
];

const render = (rows = cards, format = "modern") =>
    mount(DeckStatsDrawOdds, { props: { cards: rows, categories: [ramp], format } });

const select = (wrapper: ReturnType<typeof render>) => wrapper.findComponent({ name: "MonoSelect" });
/** The table's rows as [turn, seen, ≥1, ≥2, ≥3]; German puts a no-break space before "%". */
const table = (wrapper: ReturnType<typeof render>) =>
    wrapper.findAll("tbody tr").map(row => row.findAll("th, td").map(cell => cell.text().replace(/\s/gu, " ")));

describe("DeckStatsDrawOdds", () => {
    it("offers all lands first, then the deck view's groups but the lands' own", () => {
        expect(select(render()).props("options").map((option: { value: string; label: string }) => option.label)).toEqual([
            "pages.deck.groups.land (20)",
            "pages.deck.groups.creature (24)",
            "pages.deck.groups.instant (12)",
            "Ramp (8)"
        ]);
    });

    it("counts all lands out of the main deck alone, on the play by default", () => {
        const wrapper = render();

        expect(wrapper.find("caption").text()).toBe("pages.deck.stats.draw_odds.summary");
        // 20 lands of 60, 7 seen on turn 1 on the play (exact: 95.17 %, 75.30 %, 42.92 %)
        expect(table(wrapper)[0]).toEqual(["1", "7", "95 %", "75 %", "43 %"]);
        expect(table(wrapper).map(row => row[1])).toEqual(["7", "8", "9", "10", "11", "12", "13", "14"]);
    });

    it("sees one card more on the draw", async () => {
        const wrapper = render();

        await wrapper.find('input[value="draw"]').setValue(true);

        expect(table(wrapper).map(row => row[1])).toEqual(["8", "9", "10", "11", "12", "13", "14", "15"]);
    });

    it("sees eight on turn 1 of a Commander game, where everyone draws, and asks neither play nor draw", () => {
        const wrapper = render(cards, "commander");

        expect(table(wrapper).map(row => row[1])).toEqual(["8", "9", "10", "11", "12", "13", "14", "15"]);
        expect(wrapper.find('input[value="draw"]').exists()).toBe(false);
        expect(wrapper.find(".draw-odds__multiplayer").text()).toBe("pages.deck.stats.draw_odds.multiplayer");
    });

    it("asks play or draw in Duel Commander, played one against one", () => {
        const wrapper = render(cards, "duel");

        expect(table(wrapper)[0][1]).toBe("7");
        expect(wrapper.find('input[value="draw"]').exists()).toBe(true);
        expect(wrapper.find(".draw-odds__multiplayer").exists()).toBe(false);
    });

    it("counts the group picked", async () => {
        const wrapper = render();

        select(wrapper).vm.$emit("change", "cat-" + ramp.id);
        await wrapper.vm.$nextTick();

        // 8 of 60, 7 seen (exact: 65.36 %)
        expect(table(wrapper)[0][2]).toBe("65 %");
    });

    it("rounds a possible draw to no 0 % and an uncertain one to no 100 %", () => {
        const rare = render([
            makeDeckCard({ type_line: "Land", quantity: 2 }),
            makeDeckCard({ type_line: "Creature", quantity: 98 })
        ]);
        const common = render([
            makeDeckCard({ type_line: "Land", quantity: 40 }),
            makeDeckCard({ type_line: "Creature", quantity: 20 })
        ]);

        // 2 lands of 100: both by turn 1 is 0.42 %, three can never be drawn
        expect(table(rare)[0].slice(3)).toEqual(["<1 %", "0 %"]);
        // 40 lands of 60: at least one is 99.98 %, at least two 99.58 %
        expect(table(common)[0].slice(2, 4)).toEqual([">99 %", ">99 %"]);
    });

    it("says so when the main deck is empty", () => {
        const wrapper = render([makeDeckCard({ zone: "side" })]);

        expect(wrapper.find("table").exists()).toBe(false);
        expect(wrapper.find(".draw-odds__empty").text()).toBe("pages.deck.stats.draw_odds.empty");
    });
});
