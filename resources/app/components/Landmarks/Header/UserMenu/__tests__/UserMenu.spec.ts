import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import CurrencySwitch from "../CurrencySwitch/CurrencySwitch.vue";
import LanguageSwitch from "../LanguageSwitch/LanguageSwitch.vue";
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
});
