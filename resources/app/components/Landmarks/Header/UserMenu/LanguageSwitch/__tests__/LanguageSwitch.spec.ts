import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import { setTestLocale } from "@/test/i18n.ts";
import { setPageProps } from "@/test/inertia.ts";
import LanguageSwitch from "../LanguageSwitch.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const i18nMocks = vi.hoisted(() => ({
    getI18n: vi.fn(() => "the app's i18n"),
    loadLocaleMessages: vi.fn(async () => undefined),
    setI18nLanguage: vi.fn()
}));
vi.mock("@/i18n.ts", () => i18nMocks);

beforeEach(() => {
    setTestLocale("de");
    setPageProps({ supportedLocales: ["de", "en"], csrfToken: "csrf-token" });
    i18nMocks.setI18nLanguage.mockImplementation((_i18n: unknown, locale: string) => setTestLocale(locale));
});

describe("LanguageSwitch", () => {
    it("shows every locale as its flag and code on one line, the current one marked", () => {
        const buttons = mount(LanguageSwitch).findAll(".menu-switch__nav > button");

        expect(buttons.map(button => button.text())).toEqual(["DE", "EN"]);
        expect(buttons.map(button => button.attributes("aria-label"))).toEqual(["Deutsch", "English"]);
        expect(buttons.map(button => button.attributes("lang"))).toEqual(["de", "en"]);
        expect(buttons.map(button => button.find("img.flag").exists())).toEqual([true, true]);
        expect(buttons.map(button => button.attributes("aria-current") ?? null)).toEqual(["true", null]);
        expect(buttons.map(button => button.classes("menu-switch__item--selected"))).toEqual([true, false]);
    });

    it("switches to another locale, persists it and closes the menu", async () => {
        const fetchMock = installFetchMock().status("/lang/en", 204, "POST");
        const wrapper = mount(LanguageSwitch);

        await wrapper.findAll(".menu-switch__nav > button")[1].trigger("click");
        await flushPromises();

        expect(i18nMocks.loadLocaleMessages).toHaveBeenCalledWith("the app's i18n", "en");
        expect(i18nMocks.setI18nLanguage).toHaveBeenCalledWith("the app's i18n", "en");
        expect(fetchMock.callsTo("/lang/en")).toHaveLength(1);
        expect(fetchMock.lastCall("/lang/en")?.headers["X-CSRF-TOKEN"]).toBe("csrf-token");
        expect(wrapper.emitted("close")).toHaveLength(1);
        expect(wrapper.findAll(".menu-switch__nav > button").map(button => button.attributes("aria-current") ?? null)).toEqual([
            null,
            "true"
        ]);
    });

    it("does nothing for the current locale", async () => {
        const fetchMock = installFetchMock();
        const wrapper = mount(LanguageSwitch);

        await wrapper.findAll(".menu-switch__nav > button")[0].trigger("click");
        await flushPromises();

        expect(i18nMocks.loadLocaleMessages).not.toHaveBeenCalled();
        expect(fetchMock.calls).toHaveLength(0);
        expect(wrapper.emitted("close")).toBeUndefined();
    });
});
