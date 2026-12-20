import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import Welcome from "../Welcome.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const EMPTY = { num: 0, size: 0 };

function mountWelcome() {
    return mount(Welcome, {
        props: {
            scryfallStats: {
                oracleCards: EMPTY,
                defaultCards: EMPTY,
                sets: 0,
                artists: 0,
                artCrops: EMPTY,
                cardImages: EMPTY
            },
            siteStats: {
                totalCards: 0,
                uniqueCards: 0,
                containers: 0,
                totalPrice: 0,
                containerTypes: {},
                rarities: { common: 0, uncommon: 0, rare: 0, mythic: 0 },
                topSets: [],
                mostValuableCard: null,
                mostOwnedCard: null
            },
            deckStats: {
                totalDecks: 0,
                totalWorth: 0,
                avgWorth: 0,
                medianWorth: 0,
                formats: {},
                states: {},
                modes: {},
                colors: { W: 0, U: 0, B: 0, R: 0, G: 0 }
            }
        },
        global: { stubs: { WelcomeOracleLookup: true, WelcomeCollectionStats: true, WelcomeDecksStats: true } }
    });
}

describe("Welcome", () => {
    it("links the banned & restricted lists and the Commander Brackets help side by side", () => {
        const links = mountWelcome().findAll(".welcome-actions > a.btn-primary");

        expect(links.map(link => [link.attributes("href"), link.text()])).toEqual([
            ["/b+r", "pages.banned_restricted.link"],
            ["/help/brackets", "pages.welcome.brackets_link"]
        ]);
    });

    it("marks the link to Scryfall with Scryfall's logo, not the external-link icon", () => {
        const link = mountWelcome().find('a[href="https://scryfall.com"]');

        expect(link.find("img.scryfall-logo").exists()).toBe(true);
        expect(link.find("use").exists()).toBe(false);
    });
});
