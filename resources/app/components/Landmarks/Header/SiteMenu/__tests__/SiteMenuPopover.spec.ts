import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import SiteMenuPopover from "../SiteMenuPopover.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

describe("SiteMenuPopover", () => {
    it("closes itself, not the user menu, when a link is followed", async () => {
        const wrapper = mount(SiteMenuPopover, { attachTo: document.body });
        const siteMenu = document.getElementById("siteMenu")!;
        const hide = vi.fn();
        siteMenu.hidePopover = hide;

        await wrapper.find('a[href="/collection"]').trigger("click");

        expect(hide).toHaveBeenCalledOnce();
    });

    it("is labelled as the site navigation", () => {
        const wrapper = mount(SiteMenuPopover);

        expect(wrapper.find("button.popover-button").attributes("aria-label")).toBe("header.site_nav");
    });
});
