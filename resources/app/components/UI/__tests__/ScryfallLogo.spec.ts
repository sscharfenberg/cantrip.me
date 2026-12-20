import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import ScryfallLogo from "../ScryfallLogo.vue";

describe("ScryfallLogo", () => {
    it("is decorative and medium by default, like an icon", () => {
        const img = mount(ScryfallLogo).find("img");

        expect(img.attributes("alt")).toBe("");
        expect(img.classes()).toEqual(["icon", "medium", "scryfall-logo"]);
    });

    it("takes an icon's size and a text where it stands alone", () => {
        const img = mount(ScryfallLogo, { props: { size: 0, alt: "Scryfall" } }).find("img");

        expect(img.attributes("alt")).toBe("Scryfall");
        expect(img.classes()).toContain("tiny");
    });
});
