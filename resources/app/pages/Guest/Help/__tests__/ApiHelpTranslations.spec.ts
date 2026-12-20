import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import de from "@/lang/de.json";
import en from "@/lang/en.json";
import { setTestLocale, setTestMessages } from "@/test/i18n.ts";
import ApiContainersHelp from "../ApiContainersHelp.vue";
import ApiDecksHelp from "../ApiDecksHelp.vue";
import ApiHelp from "../ApiHelp.vue";
import ApiStatsHelp from "../ApiStatsHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const baseUrl = "https://cantrip.example/api/v1";
/** Every API help page with props it renders with. */
const PAGES = [
    [
        "overview",
        ApiHelp,
        { baseUrl, perMinute: 60, perDay: 120, suspendAfterDays: 3, withinDays: 7, failuresPerMinute: 10, maxTokens: 5 }
    ],
    ["decks", ApiDecksHelp, { baseUrl }],
    ["containers", ApiContainersHelp, { baseUrl, perPage: 100, maxPerPage: 500 }],
    ["stats", ApiStatsHelp, { baseUrl, siteCacheMinutes: 5 }]
] as const;

/**
 * The field tables, the endpoints and the status codes build their keys at
 * runtime, which the i18n check cannot follow: rendered with the real texts
 * of one language, no page may show a key instead of a text, in either.
 */
describe.each(["de", "en"])("the API help pages in %s", locale => {
    it.each(PAGES)("%s shows a text for every key", (_name, page, props) => {
        // Only the language under test: a key missing in it would otherwise show the other's text.
        setTestMessages({ [locale]: locale === "de" ? de : en });
        setTestLocale(locale);

        const text = mount(page, { props: props as never }).text();

        expect(text).not.toMatch(/pages\.help\.api\./);
        expect(text).toContain(locale === "de" ? "Bedeutung" : "Meaning");
    });
});
