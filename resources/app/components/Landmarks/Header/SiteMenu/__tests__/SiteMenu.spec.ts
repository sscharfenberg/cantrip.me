import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setPageUrl } from "@/test/inertia.ts";
import SiteMenu from "../SiteMenu.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

/** Each link's address and aria-current, in order. */
const links = (wrapper: ReturnType<typeof mount>) =>
    wrapper.findAll("a.btn-primary").map(link => [link.attributes("href"), link.attributes("aria-current") ?? null]);

describe("SiteMenu", () => {
    it("shows Collection and Decks as primary buttons, marking the current area", () => {
        setPageUrl("/decks/some-deck?tab=stats");

        expect(links(mount(SiteMenu))).toEqual([
            ["/collection", null],
            ["/decks", "true"]
        ]);
    });

    it("marks the area's own page as the page itself", () => {
        setPageUrl("/collection?page=2");

        expect(links(mount(SiteMenu))).toEqual([
            ["/collection", "page"],
            ["/decks", null]
        ]);
    });

    it("counts a container page as the collection", () => {
        setPageUrl("/containers/some-box");

        expect(links(mount(SiteMenu))).toEqual([
            ["/collection", "true"],
            ["/decks", null]
        ]);
    });

    it("marks nothing on a page outside both areas", () => {
        setPageUrl("/dashboard");

        expect(links(mount(SiteMenu))).toEqual([
            ["/collection", null],
            ["/decks", null]
        ]);
    });

    it("follows the page to another area", async () => {
        setPageUrl("/collection");
        const wrapper = mount(SiteMenu);

        setPageUrl("/decks");
        await wrapper.vm.$nextTick();

        expect(links(wrapper)).toEqual([
            ["/collection", null],
            ["/decks", "page"]
        ]);
    });
});
