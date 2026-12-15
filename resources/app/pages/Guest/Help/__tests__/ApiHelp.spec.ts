import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import ApiHelp from "../ApiHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = () => mount(ApiHelp, { props: { baseUrl: "https://cantrip.example/api/v1", perMinute: 60 } });

/** The first column of each table, which names the fields. */
const tableFields = (wrapper: ReturnType<typeof render>, index: number): string[] =>
    wrapper
        .findAll("table")
        [index].findAll("tbody tr td:first-child")
        .map(cell => cell.text());

describe("ApiHelp", () => {
    it("names this server's address in the request examples", () => {
        const blocks = render().findAll(".code-block").map(block => block.text());

        expect(blocks[0]).toBe("GET https://cantrip.example/api/v1/decks/{id}");
        expect(blocks[1]).toContain("https://cantrip.example/api/v1/decks/");
    });

    it("documents exactly the fields its example answer has, for the deck and for a card", () => {
        const wrapper = render();
        const example = JSON.parse(wrapper.findAll(".code-block")[2].text()) as {
            data: Record<string, unknown> & { main: Record<string, unknown>[] };
        };

        expect(tableFields(wrapper, 0)).toEqual(Object.keys(example.data));
        expect(tableFields(wrapper, 1)).toEqual(Object.keys(example.data.main[0]));
        expect(example.data.url).toBe(`https://cantrip.example/decks/${example.data.id}`);
    });

    it("states the rate limit it was given", () => {
        setTestMessages({ de: { pages: { help: { api: { limits: { rate: "{count} Anfragen pro Minute" } } } } } });

        expect(render().text()).toContain("60 Anfragen pro Minute");
    });
});
