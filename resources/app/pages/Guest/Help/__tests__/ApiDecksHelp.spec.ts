import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import ApiDecksHelp from "../ApiDecksHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = () => mount(ApiDecksHelp, { props: { baseUrl: "https://cantrip.example/api/v1" } });

/** The first column of each table, which names the fields. */
const tableFields = (wrapper: ReturnType<typeof render>, index: number): string[] =>
    wrapper
        .findAll("table")
        [index].findAll("tbody tr td:first-child")
        .map(cell => cell.text());

describe("ApiDecksHelp", () => {
    it("names this server's address in the request, sending the token", () => {
        const blocks = render()
            .findAll(".code-block")
            .map(block => block.text());

        expect(blocks[0]).toBe("GET https://cantrip.example/api/v1/decks/{id}");
        expect(blocks[1]).toMatch(
            /^curl -H "Authorization: Bearer cantrip_…" https:\/\/cantrip\.example\/api\/v1\/decks\//
        );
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

    it("links the overview and the other endpoints, not itself", () => {
        const hrefs = render()
            .findAll("nav a")
            .map(link => link.attributes("href"));

        expect(hrefs).toEqual(["/help/api", "/help/api/containers", "/help/api/stats"]);
    });
});
