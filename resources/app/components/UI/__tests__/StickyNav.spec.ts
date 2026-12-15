import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { resizeObservers } from "@/test/observers.ts";
import StickyNav from "../StickyNav.vue";

const ITEMS = [
    { id: "collections", label: "Collections" },
    { id: "grammar", label: "The deck list format" }
];

describe("StickyNav", () => {
    it("links every section by its id, under the label it is given", () => {
        const wrapper = mount(StickyNav, { props: { items: ITEMS, label: "Contents" } });

        expect(wrapper.get("nav").attributes("aria-label")).toBe("Contents");
        expect(wrapper.findAll("nav a").map(link => [link.attributes("href"), link.text()])).toEqual([
            ["#collections", "Collections"],
            ["#grammar", "The deck list format"]
        ]);
    });

    it("measures its own nav, which the page's scroll padding follows", () => {
        const wrapper = mount(StickyNav, { props: { items: ITEMS } });

        expect(resizeObservers[0].targets).toEqual([wrapper.get("nav").element]);
        resizeObservers[0].trigger({ inlineSize: 800, blockSize: 84 });
        expect(document.documentElement.style.getPropertyValue("scroll-padding-top")).toBe("84px");

        wrapper.unmount();
        expect(document.documentElement.style.getPropertyValue("scroll-padding-top")).toBe("");
    });
});
