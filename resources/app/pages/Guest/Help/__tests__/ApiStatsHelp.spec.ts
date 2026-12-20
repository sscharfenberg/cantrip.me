import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import ApiStatsHelp from "../ApiStatsHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = () => mount(ApiStatsHelp, { props: { baseUrl: "https://cantrip.example/api/v1", siteCacheMinutes: 7 } });

/** The first column of each table, which names the fields. */
const tableFields = (wrapper: ReturnType<typeof render>, index: number): string[] =>
    wrapper
        .findAll("table")
        [index].findAll("tbody tr td:first-child")
        .map(cell => cell.text());

describe("ApiStatsHelp", () => {
    it("names this server's address in both requests, sending the token", () => {
        const blocks = render()
            .findAll(".code-block")
            .map(block => block.text());

        expect(blocks[0]).toBe(
            "GET https://cantrip.example/api/v1/stats/account\nGET https://cantrip.example/api/v1/stats/site"
        );
        expect(blocks[1]).toBe(
            'curl -H "Authorization: Bearer cantrip_…" https://cantrip.example/api/v1/stats/account'
        );
    });

    it("documents exactly the fields its example answer has, at each level", () => {
        const wrapper = render();
        const example = JSON.parse(wrapper.findAll(".code-block")[2].text()) as {
            data: Record<string, unknown> & { decks: Record<string, unknown>; collection: Record<string, unknown> };
        };

        expect(tableFields(wrapper, 0)).toEqual(Object.keys(example.data));
        expect(tableFields(wrapper, 1)).toEqual(Object.keys(example.data.decks));
        expect(tableFields(wrapper, 2)).toEqual(Object.keys(example.data.collection));
    });

    it("says how long the site's statistics are kept", () => {
        setTestMessages({ de: { pages: { help: { api: { stats: { site: "{minutes} Minuten" } } } } } });

        expect(render().text()).toContain("7 Minuten");
    });

    it("links the overview and the other endpoints, not itself", () => {
        const hrefs = render()
            .findAll("nav a")
            .map(link => link.attributes("href"));

        expect(hrefs).toEqual(["/help/api", "/help/api/decks", "/help/api/containers"]);
    });
});
