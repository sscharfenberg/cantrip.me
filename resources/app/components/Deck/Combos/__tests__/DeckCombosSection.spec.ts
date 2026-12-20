import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { installFetchMock, type FetchMock } from "@/test/http.ts";
import { setTestMessages } from "@/test/i18n.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { intersectionObservers } from "@/test/observers.ts";
import { useToast } from "Composables/useToast.ts";
import type { DeckCombo, DeckComboCard } from "Types/deckCombos.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckCombosSection from "../DeckCombosSection.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const URL = "/api/decks/deck-1/combos";
const ADD_URL = "/api/decks/deck-1/cards";
const deck = { id: "deck-1", name: "Thrasios Tymna" } as DeckMeta;

const card = (name: string, inDeck: boolean, overrides: Partial<DeckComboCard> = {}): DeckComboCard => ({
    oracle_id: `oracle-${name}`,
    name,
    in_deck: inDeck,
    default_card_id: `printing-${name}`,
    card_image_0: `/images/${name}.webp`,
    card_image_1: null,
    ...overrides
});
const combo = (id: string, cards: DeckComboCard[], overrides: Partial<DeckCombo> = {}): DeckCombo => ({
    id,
    url: `https://commanderspellbook.com/combo/${id}/`,
    cards,
    requirements: [],
    produces: ["Win the game"],
    ...overrides
});

/** The deck holds Thoracle + Consultation and is one card short of two Scepter combos. */
const answer = {
    combos: [
        combo("held", [card("Demonic Consultation", true), card("Thassa's Oracle", true)]),
        combo("scepter-1", [card("Dramatic Reversal", true), card("Isochron Scepter", false)], {
            requirements: ["Nonland permanents that tap for mana"],
            produces: ["Infinite colorless mana", "Infinite storm count"]
        }),
        combo("scepter-2", [card("Thrasios, Triton Hero", true), card("Isochron Scepter", false)])
    ],
    more: false
};

let http: FetchMock;
/** The section, opened: its combos load on the first opening. */
const render = async (canAdd = true) => {
    const wrapper = mount(DeckCombosSection, { props: { deck, canAdd, listKey: "a,b" } });
    await wrapper.find(".collapsible__head").trigger("click");
    await flushPromises();
    return wrapper;
};
type Wrapper = Awaited<ReturnType<typeof render>>;
const tabs = (wrapper: Wrapper) => wrapper.findAll('[role="tab"]');
/** The selected tab's label. */
const selectedTab = (wrapper: Wrapper): string | undefined =>
    tabs(wrapper)
        .find(tab => tab.attributes("aria-selected") === "true")
        ?.text();
/** The combos the open tab shows, by their links. */
const shown = (wrapper: Wrapper): string[] =>
    wrapper.findAll('[role="tabpanel"] .deck-combo__link').map(link => link.attributes("href") ?? "");
/** Combo links per tab, in the tabs' order — each tab opened in turn. */
const lists = async (wrapper: Wrapper): Promise<string[][]> => {
    const perTab: string[][] = [];
    for (const tab of tabs(wrapper)) {
        await tab.trigger("click");
        perTab.push(shown(wrapper));
    }
    return perTab;
};
/** The section, opened on the tab of the combos one card short. */
const renderOneAway = async (canAdd = true): Promise<Wrapper> => {
    const wrapper = await render(canAdd);
    await tabs(wrapper)
        .find(tab => tab.text() === "pages.deck.combos.one_away")
        ?.trigger("click");
    return wrapper;
};
const toastMessages = (): string[] => useToast().activeToasts.value.map(toast => toast.message);

beforeEach(() => {
    setPageProps({ csrfToken: "csrf-token" });
    http = installFetchMock();
    const { activeToasts, removeToast } = useToast();
    for (const toast of [...activeToasts.value]) removeToast(toast.id);
});

describe("DeckCombosSection — loading", () => {
    it("asks for nothing until it is opened, and only on the first opening", async () => {
        http.json(URL, answer);
        const wrapper = mount(DeckCombosSection, { props: { deck, canAdd: true, listKey: "a,b" } });
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(0);

        await wrapper.find(".collapsible__head").trigger("click");
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(1);

        wrapper.findComponent({ name: "Accordion" }).vm.$emit("toggle", false);
        wrapper.findComponent({ name: "Accordion" }).vm.$emit("toggle", true);
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(1);
    });

    it("says when Commander Spellbook did not answer, and asks again on request", async () => {
        http.json(URL, { message: "unavailable" }, 503);
        const wrapper = await render();
        expect(wrapper.find(".deck-combos__failed").text()).toContain("pages.deck.combos.failed");

        http.json(URL, answer);
        await wrapper.find(".deck-combos__failed button").trigger("click");
        await flushPromises();

        expect(wrapper.find(".deck-combos__failed").exists()).toBe(false);
        expect(tabs(wrapper)).toHaveLength(2);
    });

    it("says so when there is no combo at all", async () => {
        http.json(URL, { combos: [], more: false });
        const wrapper = await render();

        expect(wrapper.find(".deck-combos__empty").text()).toBe("pages.deck.combos.empty");
        expect(tabs(wrapper)).toHaveLength(0);
        expect(wrapper.find('[role="tabpanel"]').exists()).toBe(false);
    });

    it("credits Commander Spellbook above the combos, and says when it knows more than shown", async () => {
        setTestMessages({ de: { pages: { deck: { combos: { credit: "Combos von {site}." } } } } });
        http.json(URL, { ...answer, more: true });
        const wrapper = await render();

        const hints = wrapper.findAll(".deck-combos__hint");
        expect(hints.map(hint => hint.text())).toEqual([
            "Combos von Commander Spellbook.",
            "pages.deck.combos.more_known"
        ]);
        const link = hints[0].find('a.text-link[href="https://commanderspellbook.com"]');
        expect(link.attributes("target")).toBe("_blank");
        expect(link.find("use").attributes("xlink:href")).toBe("#external-link");
        const body = wrapper.find(".deck-combos__body").element;
        expect(body.firstElementChild).toBe(hints[0].element);
    });
});

describe("DeckCombosSection — the lists", () => {
    it("lists the combos the deck holds apart from those it is one card short of", async () => {
        http.json(URL, answer);
        const wrapper = await render();

        expect(tabs(wrapper).map(tab => tab.text())).toEqual(["pages.deck.combos.held", "pages.deck.combos.one_away"]);
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.held");
        expect(await lists(wrapper)).toEqual([
            ["https://commanderspellbook.com/combo/held/"],
            ["https://commanderspellbook.com/combo/scepter-1/", "https://commanderspellbook.com/combo/scepter-2/"]
        ]);
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.one_away");
    });

    it("shows a tab only for a list that has combos", async () => {
        http.json(URL, { combos: answer.combos.slice(1), more: false });
        const wrapper = await render();

        expect(tabs(wrapper).map(tab => tab.text())).toEqual(["pages.deck.combos.one_away"]);
        expect(shown(wrapper)).toHaveLength(2);
    });

    it("moves between the tabs with the arrow keys, Home and End", async () => {
        http.json(URL, answer);
        const wrapper = await render();
        const [heldTab, oneAwayTab] = tabs(wrapper);
        document.body.appendChild(wrapper.element);

        await heldTab.trigger("keydown", { key: "ArrowRight" });
        await flushPromises();
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.one_away");
        expect(document.activeElement).toBe(oneAwayTab.element);
        expect(oneAwayTab.attributes("tabindex")).toBe("0");
        expect(heldTab.attributes("tabindex")).toBe("-1");

        await oneAwayTab.trigger("keydown", { key: "ArrowRight" });
        await flushPromises();
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.held");

        await heldTab.trigger("keydown", { key: "End" });
        await flushPromises();
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.one_away");

        await oneAwayTab.trigger("keydown", { key: "Home" });
        await flushPromises();
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.held");
        expect(wrapper.find('[role="tabpanel"]').attributes("aria-labelledby")).toBe(heldTab.attributes("id"));
    });

    it("marks the card a combo misses, and shows what it needs and produces", async () => {
        http.json(URL, answer);
        const wrapper = await renderOneAway();
        const scepter = wrapper.findAll(".deck-combo")[0];

        const missing = scepter.findAll(".deck-combo__card--missing");
        expect(missing).toHaveLength(1);
        expect(missing[0].find(".deck-combo__name").text()).toBe("Isochron Scepter");
        expect(missing[0].find(".deck-combo__frame .deck-combo__missing").text()).toBe("pages.deck.combos.missing");
        expect(scepter.findAll(".deck-combo__missing")).toHaveLength(1);
        expect(scepter.find(".deck-combo__frame--text").text()).toBe("Nonland permanents that tap for mana");
        expect(scepter.findAll(".deck-combo__result").map(r => r.text())).toEqual([
            "Infinite colorless mana",
            "Infinite storm count"
        ]);
        const link = scepter.find("a.deck-combo__link");
        expect(link.attributes("target")).toBe("_blank");
        expect(link.classes()).toContain("btn-default");
        expect(link.find("use").attributes("xlink:href")).toBe("#commander-spellbook");
    });

    it("shows ten combos one card short, and twenty more each time their end scrolls into view", async () => {
        const many = Array.from({ length: 45 }, (_, i) =>
            combo(`short-${i}`, [card("Thassa's Oracle", true), card(`Card ${i}`, false)])
        );
        http.json(URL, { combos: many, more: false });
        const wrapper = await render();
        const reachEnd = async (isIntersecting = true): Promise<void> => {
            const sentinel = wrapper.find(".deck-combos__sentinel").element;
            const observer = intersectionObservers.find(o => !o.disconnected && o.targets.includes(sentinel));
            if (!observer) throw new Error("nothing observes the end of the list");
            observer.trigger([{ target: sentinel, isIntersecting }]);
            await nextTick();
        };
        expect(wrapper.findAll(".deck-combo")).toHaveLength(10);

        await reachEnd(false);
        expect(wrapper.findAll(".deck-combo")).toHaveLength(10);

        await reachEnd();
        expect(wrapper.findAll(".deck-combo")).toHaveLength(30);

        await reachEnd();
        expect(wrapper.findAll(".deck-combo")).toHaveLength(45);
        expect(wrapper.find(".deck-combos__sentinel").exists()).toBe(false);
    });

    it("names Commander Spellbook, with its logo, as the combos' source in the section's head", async () => {
        setTestMessages({
            de: { pages: { deck: { combos: { title: "Combos", source: "von {logo} Commander Spellbook" } } } }
        });
        http.json(URL, answer);
        const wrapper = await render();

        const source = wrapper.find(".collapsible__head .deck-combos__source");
        expect(source.text().replace(/\s+/g, " ")).toBe("von Commander Spellbook");
        expect(source.find("use").attributes("xlink:href")).toBe("#commander-spellbook");
    });
});

describe("DeckCombosSection — adding the missing card", () => {
    const addButton = (wrapper: Wrapper) => wrapper.find(".deck-combo__add");

    it("is offered to the owner of a deck that is not archived, and to nobody else", async () => {
        http.json(URL, answer);
        expect(addButton(await renderOneAway(true)).exists()).toBe(true);
        expect(addButton(await renderOneAway(false)).exists()).toBe(false);
    });

    it("names the card it adds", async () => {
        setTestMessages({ de: { pages: { deck: { combos: { add_button: "{name} hinzufügen" } } } } });
        http.json(URL, answer);

        expect(addButton(await renderOneAway()).text()).toBe("Isochron Scepter hinzufügen");
    });

    it("is not offered for a card without a printing to add", async () => {
        http.json(URL, {
            combos: [combo("x", [card("Thassa's Oracle", true), card("Oddity", false, { default_card_id: null })])],
            more: false
        });

        expect(addButton(await renderOneAway()).exists()).toBe(false);
    });

    it("adds the pictured printing to the main deck and counts its combos as held", async () => {
        http.json(URL, answer);
        http.json(ADD_URL, { id: "new-row" }, 201, "POST");
        const wrapper = await renderOneAway();

        await addButton(wrapper).trigger("click");
        await flushPromises();

        expect(http.lastCall(ADD_URL)?.body).toEqual({ default_card_id: "printing-Isochron Scepter", zone: "main" });
        expect(selectedTab(wrapper)).toBe("pages.deck.combos.held");
        expect(await lists(wrapper)).toEqual([
            [
                "https://commanderspellbook.com/combo/held/",
                "https://commanderspellbook.com/combo/scepter-1/",
                "https://commanderspellbook.com/combo/scepter-2/"
            ]
        ]);
        expect(routerMock.reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: ["cards", "deck", "violations", "tokens", "hasUnclaimedCards"] })
        );
        expect(toastMessages()).toEqual(["pages.deck.combos.added"]);
        expect(http.callsTo(URL)).toHaveLength(1);
    });

    it("says why the deck refuses the card, and leaves the combo one card short", async () => {
        http.json(URL, answer);
        http.json(ADD_URL, { reason: "violates_color_identity" }, 422, "POST");
        const wrapper = await renderOneAway();

        await addButton(wrapper).trigger("click");
        await flushPromises();

        expect(toastMessages()).toEqual(["pages.deck.add_refused.violates_color_identity"]);
        expect(shown(wrapper)).toHaveLength(2);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("says so when the add fails otherwise", async () => {
        http.json(URL, answer);
        http.status(ADD_URL, 500, "POST");
        const wrapper = await renderOneAway();

        await addButton(wrapper).trigger("click");
        await flushPromises();

        expect(toastMessages()).toEqual(["pages.deck.combos.add_failed"]);
    });
});

describe("DeckCombosSection — when the deck changes", () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it("asks again a moment after the last change while it is open, once for a burst", async () => {
        vi.useFakeTimers();
        http.json(URL, answer);
        const wrapper = await render();
        expect(http.callsTo(URL)).toHaveLength(1);

        await wrapper.setProps({ listKey: "a,b,c" });
        await wrapper.setProps({ listKey: "a,b,c,d" });
        await vi.advanceTimersByTimeAsync(1000);
        expect(http.callsTo(URL)).toHaveLength(1);

        await vi.advanceTimersByTimeAsync(1000);
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(2);
    });

    it("asks again the next time it opens when the deck changed while it was closed", async () => {
        http.json(URL, answer);
        const wrapper = await render();
        const accordion = wrapper.findComponent({ name: "Accordion" });
        accordion.vm.$emit("toggle", false);

        await wrapper.setProps({ listKey: "a,b,c" });
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(1);

        accordion.vm.$emit("toggle", true);
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(2);

        accordion.vm.$emit("toggle", false);
        accordion.vm.$emit("toggle", true);
        await flushPromises();
        expect(http.callsTo(URL)).toHaveLength(2);
    });

    it("asks nothing for a change before it was ever opened", async () => {
        vi.useFakeTimers();
        http.json(URL, answer);
        const wrapper = mount(DeckCombosSection, { props: { deck, canAdd: true, listKey: "a,b" } });

        await wrapper.setProps({ listKey: "a,b,c" });
        await vi.advanceTimersByTimeAsync(5000);

        expect(http.callsTo(URL)).toHaveLength(0);
    });

    it("says so when the lookup's own limit was reached, not Commander Spellbook", async () => {
        http.json(URL, { message: "Too Many Attempts." }, 429);
        const wrapper = await render();

        expect(wrapper.find(".deck-combos__failed").text()).toContain("pages.deck.combos.throttled");
        expect(wrapper.find(".deck-combos__failed").text()).not.toContain("pages.deck.combos.failed");
    });
});
