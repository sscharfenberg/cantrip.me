import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import Icon from "Components/UI/Icon.vue";
import ApiHelp from "../ApiHelp.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = () =>
    mount(ApiHelp, {
        props: {
            baseUrl: "https://cantrip.example/api/v1",
            perMinute: 61,
            perDay: 121,
            suspendAfterDays: 4,
            withinDays: 8,
            failuresPerMinute: 11,
            maxTokens: 6
        }
    });

describe("ApiHelp", () => {
    it("names this server's address in its example requests, each sending the token", () => {
        const requests = render()
            .findAll(".code-block")
            .map(block => block.text())
            .filter(block => block.startsWith("curl"));

        expect(requests).toHaveLength(2);
        requests.forEach(block => {
            expect(block).toContain('-H "Authorization: Bearer cantrip_…"');
            expect(block).toContain("https://cantrip.example/api/v1/stats/account");
        });
    });

    it("states the numbers it was given", () => {
        setTestMessages({
            de: {
                pages: {
                    help: {
                        api: {
                            tokens: { make: "höchstens {max}" },
                            limits: {
                                rate: "{perMinute} pro Minute, {perDay} pro Tag",
                                failures: "{failures} abgewiesene"
                            },
                            suspension: { text: "{days} Tage in {within}" }
                        }
                    }
                }
            }
        });

        const wrapper = render();
        const text = wrapper.text();
        expect(text).toContain("höchstens 6");
        expect(text).toContain("61 pro Minute, 121 pro Tag");
        expect(text).toContain("11 abgewiesene");
        expect(text).toContain("4 Tage in 8");
        expect(wrapper.findAll(".code-block").some(block => block.text().includes("X-RateLimit-Limit: 121"))).toBe(
            true
        );
    });

    it("says why the API exists before what it reads", () => {
        const headlines = render()
            .findAll("h3")
            .map(headline => headline.text());

        expect(headlines.indexOf("pages.help.api.mission.title")).toBeGreaterThan(-1);
        expect(headlines.indexOf("pages.help.api.mission.title")).toBeLessThan(
            headlines.indexOf("pages.help.api.endpoints.title")
        );
        expect(render().text()).toContain("pages.help.api.mission.text");
    });

    it("lets any site import first in its terms, then names what stays forbidden, before the rules for showing decks as cantrip.me's", () => {
        const terms = render()
            .findAll("li")
            .map(item => item.text())
            .filter(text => text.startsWith("pages.help.api.terms."));

        expect(terms).toEqual([
            "pages.help.api.terms.imports",
            "pages.help.api.terms.no_selling",
            "pages.help.api.terms.bulk",
            "pages.help.api.terms.credit",
            "pages.help.api.terms.private",
            "pages.help.api.terms.account",
            "pages.help.api.terms.cards",
            "pages.help.api.terms.limits"
        ]);
    });

    it("links each endpoint's page by a button below the introduction, and in the table with its icon", () => {
        const wrapper = render();

        expect(wrapper.findAll("nav a").map(link => link.attributes("href"))).toEqual([
            "/help/api/decks",
            "/help/api/containers",
            "/help/api/stats"
        ]);
        expect(
            wrapper.findAll("tbody a").map(link => [link.attributes("href"), link.findComponent(Icon).props("name")])
        ).toEqual([
            ["/help/api/decks", "deck"],
            ["/help/api/containers", "storage"],
            ["/help/api/stats", "chart"]
        ]);
    });

    it("links every endpoint's page, the dashboard's tokens and the address that lifts a block", () => {
        const hrefs = render()
            .findAll("a")
            .map(link => link.attributes("href"));

        expect(hrefs).toEqual(
            expect.arrayContaining([
                "/help/api/decks",
                "/help/api/containers",
                "/help/api/stats",
                "/dashboard#apiTokensSection",
                "mailto:admin@cantrip.me"
            ])
        );
    });

    it("lists each endpoint's requests, and every status code the API answers with", () => {
        const wrapper = render();
        const [endpoints, statuses] = wrapper.findAll("table");

        expect(endpoints.findAll("code").map(code => code.text())).toEqual([
            "GET /api/v1/decks/{id}",
            "GET /api/v1/containers/{id}",
            "GET /api/v1/stats/account",
            "GET /api/v1/stats/site"
        ]);
        expect(statuses.findAll("tbody tr td:first-child").map(cell => cell.text())).toEqual([
            "304",
            "401",
            "403",
            "404",
            "405",
            "422",
            "429"
        ]);
    });
});
