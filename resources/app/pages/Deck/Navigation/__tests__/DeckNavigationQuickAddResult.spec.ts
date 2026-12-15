import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { QuickAddCardResult } from "Types/deckPage.ts";
import DeckNavigationQuickAddResult from "../DeckNavigationQuickAddResult.vue";

const makeResult = (overrides: Partial<QuickAddCardResult> = {}): QuickAddCardResult => ({
    id: "oracle-edgar",
    name: "Edgar, Charmed Groom // Edgar Markov's Coffin",
    color_identity: "WB",
    default_card_id: "printing-vow-341",
    is_basic_land: false,
    has_unlimited_copies: false,
    copy_limit: null,
    flavor_name: null,
    faces: [
        { type_line: "Legendary Creature — Vampire Noble", mana_cost: "{2}{W}{B}" },
        { type_line: "Legendary Artifact", mana_cost: null }
    ],
    ...overrides
});

const render = (props: Partial<InstanceType<typeof DeckNavigationQuickAddResult>["$props"]> = {}) =>
    mount(DeckNavigationQuickAddResult, {
        props: { card: makeResult(), enforcesColorIdentity: true, ...props }
    });

describe("DeckNavigationQuickAddResult", () => {
    it("shows a long double-faced name whole, and each face on a line of its own", () => {
        const wrapper = render();

        expect(wrapper.find(".quickadd-result__name").text()).toBe("Edgar, Charmed Groom // Edgar Markov's Coffin");
        const faces = wrapper.findAll(".quickadd-result__face");
        expect(faces.map(face => face.find(".quickadd-result__type").text())).toEqual([
            "Legendary Creature — Vampire Noble",
            "Legendary Artifact"
        ]);
        // The front face's cost is drawn; the coffin has none.
        expect(faces[0].findAll(".mana-cost__symbol")).toHaveLength(3);
        expect(faces[1].find(".mana-cost").exists()).toBe(false);
    });

    it("shows the colour identity's symbols in the tooltip only, and names its colours for screen readers", () => {
        setTestMessages({
            de: {
                components: { commander_picker: { color_identity: "Farbidentität" } },
                enums: { colors: { W: "weiß", B: "schwarz" } },
                combinations: { and: "und" }
            }
        });
        const wrapper = render({ card: makeResult({ color_identity: "BW" }) });

        const tooltip = wrapper.find("button").attributes("data-tooltip") ?? "";
        expect(tooltip).toContain("Farbidentität");
        expect([...tooltip.matchAll(/src="([^"]+)"/g)].map(match => match[1])).toEqual([
            "/symbol/W.svg",
            "/symbol/B.svg"
        ]);
        expect(tooltip).not.toContain("weiß");
        expect(wrapper.find(".sr-only").text()).toBe("Farbidentität: weiß und schwarz");
        // Not drawn in the row, where it would read like a cost.
        expect(wrapper.find(".color-identity").exists()).toBe(false);
    });

    it("leaves the colour identity out where the deck's format does not judge it", () => {
        const wrapper = render({ enforcesColorIdentity: false });

        expect(wrapper.find("button").attributes("data-tooltip")).toBeUndefined();
        expect(wrapper.find(".sr-only").exists()).toBe(false);
    });

    it("says which flavor name the card was found by", () => {
        setTestMessages({ de: { components: { card_preview: { flavor_name_caption: "Flavor-Name: {name}" } } } });
        const wrapper = render({ card: makeResult({ flavor_name: "Dracula the Voyager // Casket of Native Earth" }) });

        expect(wrapper.find(".quickadd-result__flavor").text()).toBe(
            "Flavor-Name: Dracula the Voyager // Casket of Native Earth"
        );
        expect(render().find(".quickadd-result__flavor").exists()).toBe(false);
    });

    it("asks to add the card on a click, and takes no second click while adding", async () => {
        const wrapper = render();

        await wrapper.find("button").trigger("click");
        expect(wrapper.emitted("add")).toHaveLength(1);

        await wrapper.setProps({ state: "adding" });
        expect(wrapper.find("button").attributes("disabled")).toBeDefined();
        // Its tooltip closes with it: a disabled button fires no blur.
        expect(wrapper.find("button").attributes("data-tooltip")).toBeUndefined();
    });

    it("confirms the add in place of the faces", () => {
        const wrapper = render({ state: "added" });

        expect(wrapper.find(".quickadd-result__added").text()).toBe("pages.deck.quick_add.added");
        expect(wrapper.find(".quickadd-result__face").exists()).toBe(false);
        expect(wrapper.find("button").attributes("disabled")).toBeDefined();
    });

    it("cannot add a card without a printing", () => {
        expect(render({ card: makeResult({ default_card_id: null }) }).find("button").attributes("disabled")).toBeDefined();
    });
});
