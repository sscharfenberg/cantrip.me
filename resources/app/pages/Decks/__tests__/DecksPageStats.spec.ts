import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import DecksPageStats from "../DecksPageStats.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const stats = {
    totalDecks: 2,
    totalWorth: 0,
    avgWorth: 0,
    medianWorth: 0,
    formats: { commander: 2 },
    states: { built: 2 },
    modes: { A: 2 },
    colors: { W: 1, U: 0, B: 0, R: 0, G: 1 },
    manaValues: [{ id: "a", name: "Elves", colors: "G", average: 2.4 }],
    types: { Creature: 30, Planeswalker: 0, Battle: 0, Artifact: 12, Enchantment: 0, Instant: 5, Sorcery: 0, Land: 70 }
};

const render = () =>
    mount(DecksPageStats, {
        props: { stats },
        global: {
            stubs: {
                // the body renders without opening the accordion
                Accordion: { template: `<div><slot name="head" /><slot name="body" /></div>` },
                DecksManaValueChart: true
            }
        }
    });

beforeEach(() => setPageProps({ currency: "eur" }));

describe("DecksPageStats — the decks' cards", () => {
    it("shows the card types, the most common first, a type no deck has left out", () => {
        const donut = render()
            .findAllComponents({ name: "StatsDonut" })
            .find(d => d.props("title") === "pages.decks.stats.types.title")!;

        expect(donut.props("segments").map((segment: { key: string; count: number }) => [segment.key, segment.count])).toEqual([
            ["Land", 70],
            ["Creature", 30],
            ["Artifact", 12],
            ["Instant", 5]
        ]);
        expect(donut.props("segments")[0].label).toBe("enums.card_types.Land");
    });

    it("hands the decks' average mana values to the chart", () => {
        expect(render().findComponent({ name: "DecksManaValueChart" }).props("decks")).toEqual(stats.manaValues);
    });

    it("ends with the average deck worth", () => {
        const tiles = render().find(".stats, ul, ol").element.children;

        expect(tiles[tiles.length - 1].textContent).toContain("pages.decks.stats.avgWorth.title");
    });
});
