import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { CollectionStatus, CollectionStatusState } from "Types/deckPage.ts";
import CollectionStatusBadge from "../CollectionStatusBadge.vue";

const status = (state: CollectionStatusState, overrides: Partial<CollectionStatus> = {}): CollectionStatus => ({
    state,
    claimed: 0,
    quantity: 1,
    deck_name: null,
    ...overrides
});

const render = (state: CollectionStatusState | CollectionStatus, variant?: "inline" | "corner") =>
    mount(CollectionStatusBadge, { props: { status: typeof state === "string" ? status(state) : state, variant } });

const ALL_STATES: CollectionStatusState[] = [
    "claimed_for_this_deck",
    "partially_claimed",
    "available",
    "claimed_by_other_deck",
    "in_other_deckbox",
    "wrong_printing",
    "not_owned"
];

describe("CollectionStatusBadge — icons", () => {
    it.each([
        ["claimed_for_this_deck", "#check"],
        ["partially_claimed", "#claimed"],
        ["available", "#edit"],
        ["claimed_by_other_deck", "#swords"],
        ["in_other_deckbox", "#storage"],
        ["wrong_printing", "#planned"],
        ["not_owned", "#money"]
    ] as [CollectionStatusState, string][])("shows %s as %s", (state, icon) => {
        expect(render(state).find("use").attributes("xlink:href")).toBe(icon);
    });

    it("gives each state its own icon, so they are distinguishable at a glance", () => {
        const icons = ALL_STATES.map(state => render(state).find("use").attributes("xlink:href"));

        expect(new Set(icons).size).toBe(ALL_STATES.length);
    });
});

describe("CollectionStatusBadge — classes", () => {
    it.each(ALL_STATES)("carries %s as a colour class", state => {
        expect(render(state).classes()).toContain(`collection-status--${state}`);
    });

    it("lays out inline unless told otherwise", () => {
        // Text rows use `inline`; the image grid overlays a `corner`.
        expect(render("available").classes()).toContain("collection-status--inline");
    });

    it("switches to the corner variant on request", () => {
        const classes = render("available", "corner").classes();

        expect(classes).toContain("collection-status--corner");
        expect(classes).not.toContain("collection-status--inline");
    });

    it("keeps the shared base class so the flag styling applies", () => {
        expect(render("available").classes()).toContain("collection-status");
    });
});

describe("CollectionStatusBadge — tooltip", () => {
    it.each(ALL_STATES)("explains %s in the tooltip", state => {
        expect(render(state).attributes("data-tooltip")).toBe(`pages.deck.collection_status.${state}`);
    });

    it("counts the claimed copies of a partly claimed card", () => {
        setTestMessages({
            de: { pages: { deck: { collection_status: { partially_claimed: "{claimed} von {quantity}" } } } }
        });

        expect(render(status("partially_claimed", { claimed: 1, quantity: 4 })).attributes("data-tooltip")).toBe(
            "1 von 4"
        );
    });

    it("names the deck whose deckbox holds the copy", () => {
        setTestMessages({
            de: { pages: { deck: { collection_status: { in_other_deckbox: "Deckbox von {deck}" } } } }
        });

        expect(render(status("in_other_deckbox", { deck_name: "Krenko Goblins" })).attributes("data-tooltip")).toBe(
            "Deckbox von Krenko Goblins"
        );
    });
});
