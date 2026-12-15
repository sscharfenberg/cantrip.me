import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { makeCommanderResult } from "@/test/factories/deckList.ts";
import { setTestMessages } from "@/test/i18n.ts";
import ShowCommanderOverview from "../ShowCommanderOverview.vue";

const render = (overrides: Parameters<typeof makeCommanderResult>[1] = {}) =>
    mount(
        { components: { ShowCommanderOverview }, props: ["card"], template: "<div><show-commander-overview :card /></div>" },
        { props: { card: makeCommanderResult("Loran of the Third Path", { color_identity: "W", ...overrides }) } }
    );

describe("ShowCommanderOverview", () => {
    it("says which flavor name the card was found by", () => {
        setTestMessages({ de: { components: { card_preview: { flavor_name_caption: "Flavor-Name: {name}" } } } });
        const wrapper = render({ printing_id: "printing-trc-424", flavor_name: "Sonya Gomez, Learning Together" });

        expect(wrapper.find(".commander-picker__flavor").text()).toBe("Flavor-Name: Sonya Gomez, Learning Together");
    });

    it("shows no flavor name when the card's own name explains the match", () => {
        expect(render().find(".commander-picker__flavor").exists()).toBe(false);
    });

    it("names the colour identity in the badge's tooltip", () => {
        setTestMessages({
            de: { components: { commander_picker: { color_identity: "Farbidentität" } }, enums: { colors: { W: "weiß" } } }
        });

        expect(render().find(".commander-picker__ci").attributes("data-tooltip")).toBe("Farbidentität: weiß");
    });
});
