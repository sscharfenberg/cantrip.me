import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import BracketsHelp from "../BracketsHelp.vue";
import type { BracketsHelpCard } from "../BracketsHelpCards.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

/** A Game Changer pictured by printing `p-<name>`, or by none. */
const card = (name: string, pictured = true): BracketsHelpCard => ({
    name,
    printing: pictured ? { id: `p-${name}`, image: `/img/${name}.webp` } : null
});

const render = (
    gameChangers = [card("Mana Vault"), card("Mox Opal"), card("Rhystic Study"), card("The One Ring")],
    fastMana = ["Mana Vault", "Mox Opal"]
) =>
    mount(BracketsHelp, {
        props: {
            gameChangers,
            fastMana,
            limits: { bracket3: 3, bracket4: 6, bracket4FastMana: 2 }
        },
        global: { stubs: { CardPreviewModal: true } }
    });

/** The card names of each Game Changer list. */
const nameLists = (wrapper: ReturnType<typeof render>) =>
    wrapper.findAll(".help-cards").map(list => list.findAll("li").map(item => item.text()));

describe("BracketsHelp", () => {
    it("lists the fast-mana Game Changers apart from the others", () => {
        expect(nameLists(render())).toEqual([
            ["Mana Vault", "Mox Opal"],
            ["Rhystic Study", "The One Ring"]
        ]);
    });

    it("shows no empty list while the card data has no Game Changers", () => {
        const wrapper = render([], []);

        expect(nameLists(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain("pages.help.brackets.game_changers.fast_mana_text");
    });

    it("frames each Game Changer, hovering to preview it, and opens its detail modal on a click", async () => {
        const wrapper = render();
        const triggers = wrapper.findAll(".other-game-changers .card-preview__trigger");

        expect(triggers.map(trigger => trigger.text())).toEqual(["Rhystic Study", "The One Ring"]);
        expect(triggers[0].attributes("role")).toBe("button");
        expect(wrapper.find("card-preview-modal-stub").exists()).toBe(false);

        await triggers[1].trigger("click");

        expect(wrapper.findComponent({ name: "CardPreviewModal" }).props("previewUrl")).toBe(
            "/cards/p-The One Ring/preview"
        );

        wrapper.findComponent({ name: "CardPreviewModal" }).vm.$emit("close");
        await wrapper.vm.$nextTick();

        expect(wrapper.find("card-preview-modal-stub").exists()).toBe(false);
    });

    it("opens the modal from the keyboard too", async () => {
        const wrapper = render();

        await wrapper.find(".fast-mana .card-preview__trigger").trigger("keydown", { key: "Enter" });

        expect(wrapper.findComponent({ name: "CardPreviewModal" }).props("previewUrl")).toBe(
            "/cards/p-Mana Vault/preview"
        );
    });

    it("names a Game Changer without a printing, with nothing to hover or click", () => {
        const wrapper = render([card("Mana Vault"), card("Rhystic Study", false)], ["Mana Vault"]);
        const item = wrapper.find(".other-game-changers li");

        expect(item.text()).toBe("Rhystic Study");
        expect(item.find(".card-preview__trigger").exists()).toBe(false);
        expect(item.classes()).not.toContain("help-cards__card--previewable");
    });

    it("puts the limits it was given into each bracket's list, with the infographic's qualifiers", () => {
        setTestMessages({
            de: {
                pages: {
                    help: {
                        brackets: {
                            rules: {
                                no: "Keine",
                                game_changers: "Game Changer",
                                not_fast_mana: "keiner aus Fast Mana",
                                fast_mana_up_to: "bis zu {count} aus Fast Mana"
                            }
                        }
                    }
                }
            }
        });
        const firstRule = (n: number) => render().find(`#bracket-${n} .bracket__block:last-child li`);

        expect(firstRule(1).find(".bracket__amount").text()).toBe("Keine");
        expect(firstRule(3).find(".bracket__amount").text()).toBe("0–3");
        expect(firstRule(3).find(".bracket__note").text()).toBe("keiner aus Fast Mana");
        expect(firstRule(4).find(".bracket__amount").text()).toBe("0–6");
        expect(firstRule(4).find(".bracket__note").text()).toBe("bis zu 2 aus Fast Mana");
    });

    it("lists what bracket 4 still bars, and nothing for bracket 5 but the cEDH note", () => {
        const wrapper = render();
        const rules = (n: number) =>
            wrapper.findAll(`#bracket-${n} .bracket__block:last-child li`).map(item => item.text());

        expect(rules(3)).toHaveLength(4);
        expect(rules(4)).toEqual([
            expect.stringContaining("pages.help.brackets.rules.game_changers"),
            expect.stringContaining("pages.help.brackets.rules.mld")
        ]);
        expect(rules(5)).toEqual([]);
        expect(wrapper.find("#bracket-5").text()).toContain("pages.help.brackets.no_restrictions");
        expect(wrapper.find("#bracket-5 .bracket__cedh").exists()).toBe(true);
    });

    it("names what sets each bracket apart from the one below", () => {
        const steps = render()
            .findAll(".steps__step")
            .map(step => step.find("strong").text());

        expect(steps).toEqual([
            "pages.help.brackets.steps.2",
            "pages.help.brackets.steps.3",
            "pages.help.brackets.steps.4",
            "pages.help.brackets.steps.5"
        ]);
    });

    it("gives every bracket its own anchor, in order", () => {
        const ids = render()
            .findAll("li[id^='bracket-']")
            .map(item => item.attributes("id"));

        expect(ids).toEqual(["bracket-1", "bracket-2", "bracket-3", "bracket-4", "bracket-5"]);
    });

    it("shows the deck view's own Game Changer and mass land denial badges, named for screen readers", () => {
        setTestMessages({
            de: { pages: { help: { brackets: { cantrip: { badges: "{gameChanger} Game Changer, {mld} MLD." } } } } }
        });
        const badges = render().findAll(".text-card-group svg");

        expect(badges.map(badge => badge.classes())).toEqual([
            expect.arrayContaining(["card__game-changer", "balance"]),
            expect.arrayContaining(["card__mld", "landslide"])
        ]);
        expect(badges.map(badge => badge.attributes("aria-label"))).toEqual([
            "pages.help.brackets.cantrip.game_changer_icon",
            "pages.help.brackets.cantrip.mld_icon"
        ]);
    });
});
