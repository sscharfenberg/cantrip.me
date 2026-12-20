import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import ApiContainersHelp from "../ApiContainersHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = () =>
    mount(ApiContainersHelp, { props: { baseUrl: "https://cantrip.example/api/v1", perPage: 101, maxPerPage: 501 } });

/** The first column of each table, which names the fields. */
const tableFields = (wrapper: ReturnType<typeof render>, index: number): string[] =>
    wrapper
        .findAll("table")
        [index].findAll("tbody tr td:first-child")
        .map(cell => cell.text());

describe("ApiContainersHelp", () => {
    it("names this server's address and the page sizes in the requests, sending the token", () => {
        const blocks = render()
            .findAll(".code-block")
            .map(block => block.text());

        expect(blocks[0]).toBe("GET https://cantrip.example/api/v1/containers/{id}?page=1&per_page=101");
        expect(blocks[1]).toMatch(
            /^curl -H "Authorization: Bearer cantrip_…" "https:\/\/cantrip\.example\/api\/v1\/containers\/.*per_page=501"$/
        );
    });

    it("documents exactly the fields its example answer has: the container, a card and the page", () => {
        const wrapper = render();
        const example = JSON.parse(wrapper.findAll(".code-block")[2].text()) as {
            data: Record<string, unknown> & { cards: Record<string, unknown>[] };
            meta: Record<string, unknown>;
        };

        expect(tableFields(wrapper, 0)).toEqual(Object.keys(example.data));
        expect(tableFields(wrapper, 1)).toEqual(Object.keys(example.data.cards[0]));
        expect(tableFields(wrapper, 2)).toEqual(Object.keys(example.meta));
        expect(example.data.url).toBe(`https://cantrip.example/containers/${example.data.id}`);
        expect(example.meta.per_page).toBe(101);
    });

    it("states the page sizes it was given", () => {
        setTestMessages({ de: { pages: { help: { api: { containers: { pages: "{perPage} von {maxPerPage}" } } } } } });

        expect(render().text()).toContain("101 von 501");
    });

    it("links the overview and the other endpoints, not itself", () => {
        const hrefs = render()
            .findAll("nav a")
            .map(link => link.attributes("href"));

        expect(hrefs).toEqual(["/help/api", "/help/api/decks", "/help/api/stats"]);
    });
});
