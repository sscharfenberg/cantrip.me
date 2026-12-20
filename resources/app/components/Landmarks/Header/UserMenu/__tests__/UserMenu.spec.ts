import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import Icon from "Components/UI/Icon.vue";
import CurrencySwitch from "../CurrencySwitch/CurrencySwitch.vue";
import LanguageSwitch from "../LanguageSwitch/LanguageSwitch.vue";
import ThemeSwitch from "../ThemeSwitch/ThemeSwitch.vue";
import UserMenu from "../UserMenu.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

function mountMenu(user: { name: string } | null) {
    setPageProps({ auth: { user }, features: { resetPasswords: true, registration: true } });

    return mount(UserMenu, {
        global: { stubs: { ThemeSwitch: true, CurrencySwitch: true, LanguageSwitch: true } }
    });
}

describe("UserMenu", () => {
    it("offers the language switch to a guest, the currency switch only once signed in", () => {
        const guest = mountMenu(null);

        expect(guest.findComponent(LanguageSwitch).exists()).toBe(true);
        expect(guest.findComponent(CurrencySwitch).exists()).toBe(false);
    });

    it("offers both switches to a signed-in user", () => {
        const user = mountMenu({ name: "Jace" });

        expect(user.findComponent(LanguageSwitch).exists()).toBe(true);
        expect(user.findComponent(CurrencySwitch).exists()).toBe(true);
    });

    it.each([
        ["a guest", null],
        ["a signed-in user", { name: "Jace" }]
    ])("links the release notes on GitHub in a new tab for %s, right above the theme switch", (_, user) => {
        const menu = mountMenu(user);
        const link = menu.find('a[href="https://github.com/sscharfenberg/cantrip.me/releases"]');

        expect(link.exists()).toBe(true);
        expect(link.attributes("target")).toBe("_blank");
        expect(link.attributes("rel")).toContain("noopener");
        expect(link.text()).toContain("header.user.whats_new");
        expect(link.findComponent(Icon).props("name")).toBe("release-alert");

        const items = menu.findAll("li");
        const linkIndex = items.findIndex(item => item.find('a[href$="/releases"]').exists());
        const themeIndex = items.findIndex(item => item.findComponent(ThemeSwitch).exists());
        expect(themeIndex).toBe(linkIndex + 1);
    });
});
