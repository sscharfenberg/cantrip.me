import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { resizeObservers } from "@/test/observers.ts";
import BracketsHelpCards, { type BracketsHelpCard } from "../BracketsHelpCards.vue";

const cards = (count: number): BracketsHelpCard[] =>
    Array.from({ length: count }, (_, index) => ({
        name: `Card ${String(index + 1).padStart(2, "0")}`,
        printing: { id: `p-${index + 1}`, image: null }
    }));

/** Mount the list at a width: 1200px fits five 14rem columns with their 0.75rem gaps (16px root). */
const render = async (count: number, width = 1200) => {
    const wrapper = mount(BracketsHelpCards, { props: { cards: cards(count) } });
    resizeObservers[resizeObservers.length - 1].trigger({ inlineSize: width });
    await wrapper.vm.$nextTick();
    return wrapper;
};

/** Each card's place on the grid, in the list's order. */
const places = (wrapper: Awaited<ReturnType<typeof render>>) =>
    wrapper.findAll("li").map(item => {
        const style = (item.element as HTMLElement).style;
        return [style.getPropertyValue("--column"), style.getPropertyValue("--row")].join("/");
    });

describe("BracketsHelpCards", () => {
    it("deals twelve cards over five columns, the extra ones in the first columns, none left empty", async () => {
        const wrapper = await render(12);

        expect(wrapper.find("ul").attributes("style")).toContain("--columns: 5");
        // prettier-ignore
        expect(places(wrapper)).toEqual([
            "1/1", "1/2", "1/3",
            "2/1", "2/2", "2/3",
            "3/1", "3/2",
            "4/1", "4/2",
            "5/1", "5/2"
        ]);
    });

    it("keeps the list in alphabetical order, down each column, and shades it like a checkerboard", async () => {
        const wrapper = await render(12);
        const items = wrapper.findAll("li");

        expect(items.map(item => item.text())).toEqual(cards(12).map(card => card.name));
        // Column + row odd: 1/2, 2/1, 2/3, 3/2, 4/1, 5/2 — neighbours differ across and down.
        expect(items.filter(item => item.classes("help-cards__card--shaded")).map(item => item.text())).toEqual([
            "Card 02",
            "Card 04",
            "Card 06",
            "Card 08",
            "Card 09",
            "Card 12"
        ]);
    });

    it("keeps every column its width when there are fewer cards than columns", async () => {
        const wrapper = await render(2);

        expect(wrapper.find("ul").attributes("style")).toContain("--columns: 5");
        expect(places(wrapper)).toEqual(["1/1", "2/1"]);
    });

    it("stacks the cards in one column on a phone", async () => {
        const wrapper = await render(3, 343);

        expect(wrapper.find("ul").attributes("style")).toContain("--columns: 1");
        expect(places(wrapper)).toEqual(["1/1", "1/2", "1/3"]);
    });
});
