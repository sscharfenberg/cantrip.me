import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import PopOver from "../PopOver.vue";

describe("PopOver", () => {
    it("names its button after what it opens", () => {
        const wrapper = mount(PopOver, { props: { icon: "more", ariaLabel: "Actions for Sol Ring" } });

        expect(wrapper.find("button").attributes("aria-label")).toBe("Actions for Sol Ring");
    });

    it("falls back to a translated 'open menu'", () => {
        const wrapper = mount(PopOver, { props: { icon: "more" } });

        expect(wrapper.find("button").attributes("aria-label")).toBe("components.popover.open");
    });
});
