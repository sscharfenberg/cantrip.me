import { shallowMount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckHeader from "../DeckHeader.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const deck = (state: string): DeckMeta => ({
    id: "deck-1",
    name: "Test Deck",
    description: null,
    format: "commander",
    state,
    visibility: "private",
    colors: "WU",
    bracket: null,
    suggested_bracket: null,
    card_count: { main: 100, companion: 0, side: 0 },
    total_worth: 0,
    max_sideboard_size: 0,
    max_copies: 1,
    is_singleton: true,
    enforces_color_identity: true,
    allows_companion: false,
    requires_commander: true,
    banned_as_companion: [],
    uses_game_changer_list: true,
    last_activity: "2026-09-20T00:00:00+00:00",
    hero_card: null
});

/**
 * Shallow — every child is stubbed, so the assertions are about which
 * badges this header decides to render, not about what they look like.
 */
const render = (state: string, overrides: Record<string, unknown> = {}) =>
    shallowMount(DeckHeader, {
        props: {
            deck: deck(state),
            isOwner: true,
            rulebreaker: null,
            isArchived: state === "archived",
            hasCommanders: false,
            companion: null,
            cards: [],
            categories: [],
            categoryNameMax: 32,
            violations: [],
            heroArtCrop: null,
            collectionMode: "C",
            collectionBadgeMode: "C",
            collectionModeContext: { master_switch_enabled: true },
            hasUnclaimedCards: false,
            unavailableCards: [],
            containers: [],
            ...overrides
        }
    });

const hasModeBadge = (wrapper: ReturnType<typeof render>): boolean =>
    wrapper.findComponent({ name: "CollectionModeBadge" }).exists();

describe("DeckHeader — the collection-mode picker", () => {
    it("is hidden on a planned deck", () => {
        // A planned deck ignores its tracking mode and shows availability
        // instead, so a picker that changes nothing on the page would only
        // mislead. The stored mode is untouched.
        expect(hasModeBadge(render("planned"))).toBe(false);
    });

    it.each(["built", "archived"])("is offered on a %s deck", state => {
        expect(hasModeBadge(render(state))).toBe(true);
    });

    it("stays hidden for a non-owner whatever the state", () => {
        expect(hasModeBadge(render("built", { isOwner: false, collectionModeContext: null }))).toBe(false);
    });

    it("stays hidden while the collection master switch is off", () => {
        expect(hasModeBadge(render("built", { collectionModeContext: { master_switch_enabled: false } }))).toBe(false);
    });
});

describe("DeckHeader — the state badge legend", () => {
    const explainsOn = (wrapper: ReturnType<typeof render>): unknown =>
        wrapper.findComponent({ name: "DeckState" }).props("explain");

    it("is on for an owner with the master switch on — including on a planned deck", () => {
        // The legend describes the availability icons, which is exactly the
        // planned case; it must not disappear with the mode picker.
        expect(explainsOn(render("planned"))).toBe(true);
        expect(explainsOn(render("built"))).toBe(true);
    });

    it("is off for a non-owner", () => {
        expect(explainsOn(render("planned", { isOwner: false, collectionModeContext: null }))).toBe(false);
    });

    it("is off while the collection master switch is off", () => {
        // No per-card badge renders at all, so there is nothing to explain.
        expect(explainsOn(render("planned", { collectionModeContext: { master_switch_enabled: false } }))).toBe(false);
    });
});

describe("DeckHeader — the state and visibility badges change them", () => {
    const stateBadge = (wrapper: ReturnType<typeof render>) => wrapper.findComponent({ name: "DeckState" });
    const visibilityBadge = (wrapper: ReturnType<typeof render>) => wrapper.findComponent({ name: "VisibilityBadge" });

    it("lets the owner change the state from its badge, and moves it out of the actions menu", () => {
        const wrapper = render("built");

        expect(stateBadge(wrapper).props("deckId")).toBe("deck-1");
        expect(wrapper.findComponent({ name: "DeckActionsMenu" }).props("statusInBadges")).toBe(true);
    });

    it("lets the owner change the visibility from its badge", () => {
        expect(visibilityBadge(render("built")).props("endpoint")).toBe("/decks/deck-1/visibility");
    });

    it("keeps an archived deck's visibility as it is, as the menu did", () => {
        const wrapper = render("archived");

        expect(visibilityBadge(wrapper).props("endpoint")).toBeUndefined();
        expect(stateBadge(wrapper).props("deckId")).toBe("deck-1");
    });

    it("gives a visitor plain badges", () => {
        const wrapper = render("built", { isOwner: false, collectionModeContext: null });

        expect(stateBadge(wrapper).props("deckId")).toBeUndefined();
        expect(visibilityBadge(wrapper).props("endpoint")).toBeUndefined();
    });
});

describe("DeckHeader — the bracket badge", () => {
    const bracketBadge = (wrapper: ReturnType<typeof render>) => wrapper.findComponent({ name: "BracketBadge" });
    const withBracket = (bracket: number | null, overrides: Record<string, unknown> = {}) =>
        render("built", { deck: { ...deck("built"), bracket }, ...overrides });

    it("lets the owner pick a bracket even while none is set", () => {
        const badge = bracketBadge(withBracket(null));

        expect(badge.exists()).toBe(true);
        expect(badge.props("canEdit")).toBe(true);
    });

    it("is read-only on an archived deck", () => {
        const wrapper = render("archived", { deck: { ...deck("archived"), bracket: 3 }, hasCommanders: true });

        expect(bracketBadge(wrapper).props("canEdit")).toBe(false);
    });

    it("shows a visitor the bracket of a commander deck that names one, read-only", () => {
        const badge = bracketBadge(withBracket(3, { isOwner: false, hasCommanders: true }));

        expect(badge.exists()).toBe(true);
        expect(badge.props("canEdit")).toBe(false);
    });

    it("shows a visitor nothing while no bracket is set", () => {
        expect(bracketBadge(withBracket(null, { isOwner: false, hasCommanders: true })).exists()).toBe(false);
    });

    it("offers no picker in a format without brackets", () => {
        const wrapper = render("built", { deck: { ...deck("built"), uses_game_changer_list: false } });

        expect(bracketBadge(wrapper).exists()).toBe(false);
    });
});
