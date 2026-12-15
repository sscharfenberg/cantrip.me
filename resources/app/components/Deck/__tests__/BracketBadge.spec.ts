import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import { routerMock } from "@/test/inertia.ts";
import type { BracketSuggestion } from "Types/deckPage.ts";
import BracketBadge from "../BracketBadge.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const render = (props: { bracket?: number | null; canEdit?: boolean; suggestion?: BracketSuggestion | null } = {}) =>
    mount(BracketBadge, {
        props: { deckId: "deck-1", bracket: 3, canEdit: true, suggestion: null, ...props },
        attachTo: document.body
    });

/** The five brackets, then "No bracket", then the help link. */
const menuItems = (wrapper: ReturnType<typeof render>) => wrapper.findAll(".popover-list-item");

const suggestion = (overrides: Partial<BracketSuggestion> = {}): BracketSuggestion => ({
    minimum: 4,
    reason: "fast_mana",
    game_changers: 2,
    fast_mana: 1,
    mld: 0,
    ...overrides
});

beforeEach(() => {
    Object.defineProperty(HTMLElement.prototype, "hidePopover", { value: vi.fn(), configurable: true });
});

describe("BracketBadge — what everyone sees", () => {
    it("is a plain badge without a menu for a viewer who may not change it", () => {
        const wrapper = render({ canEdit: false });

        expect(wrapper.find("button").exists()).toBe(false);
        expect(wrapper.find("dialog").exists()).toBe(false);
        expect(wrapper.text()).toBe("3");
        expect(wrapper.find(".badge").attributes("data-tooltip")).toBe("pages.deck.bracket 3: enums.bracket.3");
    });

    it("shows a dash while no bracket is set", () => {
        const wrapper = render({ bracket: null });

        expect(wrapper.find(".bracket-badge__trigger").text()).toBe("–");
        expect(wrapper.find(".bracket-badge__trigger").attributes("data-tooltip")).toBe(
            "form.fields.deck_bracket_unset"
        );
    });
});

describe("BracketBadge — the owner's menu", () => {
    it("offers the five brackets, no bracket, and the help page", () => {
        const wrapper = render();

        expect(menuItems(wrapper).map(item => item.text())).toEqual([
            "form.fields.deck_bracket_1",
            "form.fields.deck_bracket_2",
            "form.fields.deck_bracket_3",
            "form.fields.deck_bracket_4",
            "form.fields.deck_bracket_5",
            "form.fields.deck_bracket_unset",
            "pages.help.brackets.link_form"
        ]);
        expect(menuItems(wrapper)[6].attributes("href")).toBe("/help/brackets");
    });

    it("marks the deck's bracket, or no bracket, as selected", () => {
        const selected = (wrapper: ReturnType<typeof render>) =>
            menuItems(wrapper)
                .filter(item => item.classes().includes("popover-list-item--selected"))
                .map(item => item.text());

        expect(selected(render({ bracket: 2 }))).toEqual(["form.fields.deck_bracket_2"]);
        expect(selected(render({ bracket: null }))).toEqual(["form.fields.deck_bracket_unset"]);
    });

    it("says what the deck's cards suggest, with the count that sets it", () => {
        setTestMessages({
            de: {
                form: {
                    fields: {
                        deck_bracket_suggested_fast_mana: "Mindestens {minimum}: {count} Fast Mana",
                        deck_bracket_suggested_gc: "Mindestens {minimum}: {count} Game Changer",
                        deck_bracket_suggested_mld: "Mindestens {minimum}: Landzerstörung"
                    }
                }
            }
        });
        const hint = (s: BracketSuggestion) => render({ suggestion: s }).find(".bracket-badge__hint").text();

        expect(hint(suggestion())).toBe("Mindestens 4: 1 Fast Mana");
        expect(hint(suggestion({ minimum: 5, reason: "game_changers", game_changers: 7 }))).toBe(
            "Mindestens 5: 7 Game Changer"
        );
        expect(hint(suggestion({ minimum: 5, reason: "mld", mld: 1 }))).toBe("Mindestens 5: Landzerstörung");
    });

    it("shows no hint when the cards suggest nothing", () => {
        expect(render().find(".bracket-badge__hint").exists()).toBe(false);
    });
});

describe("BracketBadge — picking", () => {
    it("PATCHes the picked bracket", async () => {
        const wrapper = render();

        await menuItems(wrapper)[4].trigger("click");

        expect(routerMock.patch).toHaveBeenCalledExactlyOnceWith(
            "/decks/deck-1/bracket",
            { bracket: 5 },
            expect.objectContaining({ preserveScroll: true })
        );
    });

    it("clears the bracket with null", async () => {
        const wrapper = render();

        await menuItems(wrapper)[5].trigger("click");

        expect(routerMock.patch).toHaveBeenCalledExactlyOnceWith(
            "/decks/deck-1/bracket",
            { bracket: null },
            expect.anything()
        );
    });

    it("only closes the menu when the bracket picked is the deck's already", async () => {
        const wrapper = render();

        await menuItems(wrapper)[2].trigger("click");

        expect(routerMock.patch).not.toHaveBeenCalled();
        expect(HTMLElement.prototype.hidePopover).toHaveBeenCalled();
    });

    it("keeps the menu open with the server's reason when the save is refused", async () => {
        const wrapper = render();
        await menuItems(wrapper)[0].trigger("click");

        const options = routerMock.patch.mock.calls[0][2] as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        };
        options.onError({ bracket: "No brackets in this format." });
        options.onFinish();
        await wrapper.vm.$nextTick();

        expect(wrapper.find(".bracket-badge__error").text()).toBe("No brackets in this format.");
        expect(HTMLElement.prototype.hidePopover).not.toHaveBeenCalled();
        expect(wrapper.find(".bracket-badge__trigger").attributes("disabled")).toBeUndefined();
    });

    it("refuses a second pick while the first is in flight", async () => {
        const wrapper = render();
        await menuItems(wrapper)[0].trigger("click");

        await menuItems(wrapper)[1].trigger("click");

        expect(routerMock.patch).toHaveBeenCalledOnce();
    });
});
