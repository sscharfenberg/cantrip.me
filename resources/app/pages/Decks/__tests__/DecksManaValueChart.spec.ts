import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { DeckManaValue } from "@/utils/manaValueBuckets.ts";
import DecksManaValueChart from "../DecksManaValueChart.vue";

/** FloatingVue's tooltip, its popper slot rendered in place so the spec can read it. */
const TooltipStub = { name: "VTooltip", template: `<div class="tooltip-stub"><slot /><div class="popper"><slot name="popper" /></div></div>` };

const deck = (name: string, average: number, colors: string | null = "G"): DeckManaValue => ({
    id: name,
    name,
    colors,
    average
});

const render = (decks: DeckManaValue[]) =>
    mount(DecksManaValueChart, { props: { decks }, global: { stubs: { VTooltip: TooltipStub } } });

const bars = (wrapper: ReturnType<typeof render>) => wrapper.findAll(".decks-mana-values__bar");

describe("DecksManaValueChart", () => {
    it("draws one bar per half mana value, its count on top and its range below", () => {
        // The test locale is German: a decimal comma.
        const wrapper = render([deck("a", 2.1), deck("b", 2.4), deck("c", 3.2)]);

        expect(bars(wrapper).map(bar => bar.find(".decks-mana-values__label").text())).toEqual(["2,0", "2,5", "3,0"]);
        expect(bars(wrapper).map(bar => bar.find(".decks-mana-values__count").text())).toEqual(["2", "0", "1"]);
    });

    it("sizes each bar against the fullest", () => {
        const wrapper = render([deck("a", 2.1), deck("b", 2.4), deck("c", 3.2)]);

        expect(wrapper.findAll(".decks-mana-values__fill").map(fill => fill.attributes("style"))).toEqual([
            "height: 100%;",
            "height: 50%;"
        ]);
    });

    it("names a bar's decks with their colours and averages in its tooltip", () => {
        const wrapper = render([deck("Elves", 2.1, "G"), deck("Golgari", 2.4, "BG")]);
        const rows = bars(wrapper)[0].findAll(".decks-mana-values__deck");

        expect(rows.map(row => row.find(".decks-mana-values__name").text())).toEqual(["Elves", "Golgari"]);
        expect(rows.map(row => row.find(".decks-mana-values__average").text())).toEqual(["2,10", "2,40"]);
        expect(rows[1].findAll(".color-identity img").map(img => img.attributes("src"))).toEqual([
            "/symbol/B.svg",
            "/symbol/G.svg"
        ]);
    });

    it("renders a deck name as text, never as markup", () => {
        const wrapper = render([deck("<img src=x onerror=alert(1)>", 2)]);

        expect(wrapper.find(".decks-mana-values__name").text()).toBe("<img src=x onerror=alert(1)>");
        expect(wrapper.find(".decks-mana-values__name img").exists()).toBe(false);
    });

    it("tells a screen reader each bar's range and decks", () => {
        setTestMessages({
            de: {
                pages: {
                    decks: {
                        stats: {
                            manaValues: {
                                bar_aria: "{from}–{to}: keine | {from}–{to}: eins, {decks} | {from}–{to}: {count}, {decks}"
                            }
                        }
                    }
                }
            }
        });
        const wrapper = render([deck("Elves", 2.1), deck("Golgari", 2.4)]);

        expect(wrapper.find(".decks-mana-values__column").attributes("aria-label")).toBe("2,0–2,5: 2, Elves, Golgari");
    });

    it("draws no bars without decks", () => {
        expect(bars(render([]))).toHaveLength(0);
    });
});
