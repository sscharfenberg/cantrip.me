import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { DeckHistoryEvent, DeckHistoryKind } from "Types/deckHistory.ts";
import DeckHistoryEntry from "../DeckHistoryEntry.vue";

const mountEntry = (
    kind: DeckHistoryKind,
    quantity: number | null,
    details: Record<string, unknown>,
    name: string | null = "Sol Ring"
) =>
    mount(DeckHistoryEntry, {
        props: {
            event: {
                id: 1,
                batch: "b",
                kind,
                card: name === null ? null : { oracle_card_id: "o", name },
                quantity,
                details,
                created_at: null
            } satisfies DeckHistoryEvent
        }
    });
const entry = (...args: Parameters<typeof mountEntry>): string => mountEntry(...args).text();

/** The sentence a change reads as — `i18n-t` puts the card and its two sides into it. */
const withChangeSentence = (): void =>
    setTestMessages({ de: { pages: { deck: { history: { change: "{card}: {from} → {to}" } } } } });

describe("DeckHistoryEntry", () => {
    it("tells copies added and removed, naming a zone other than the main deck", () => {
        setTestMessages({
            de: {
                pages: {
                    deck: {
                        history: { added: "+{count} {card}", removed: "−{count} {card}", zones: { side: "Sideboard" } }
                    }
                }
            }
        });

        expect(entry("quantity", 2, { zone: "main" })).toBe("+2 Sol Ring");
        expect(entry("quantity", -1, { zone: "side" })).toBe("−1 Sol Ring (Sideboard)");
    });

    it("tells a move, a printing switch and a group change as card: from → to, with the count past one", () => {
        withChangeSentence();
        expect(entry("zone", 2, { from: "main", to: "side" })).toBe(
            "Sol Ring: pages.deck.history.zones.main → pages.deck.history.zones.side ×2"
        );
        expect(entry("printing", 1, { from: { set: "C21", number: "263" }, to: { set: "LTC", number: "5" } })).toBe(
            "Sol Ring: C21 #263 → LTC #5"
        );
        expect(entry("group", 1, { zone: "main", from: "Ramp", to: null })).toBe(
            "Sol Ring: Ramp → pages.deck.history.no_group"
        );
    });

    it("sets both sides of a change off as values", () => {
        withChangeSentence();
        const wrapper = mountEntry("zone", 1, { from: "main", to: "side" });

        expect(wrapper.findAll(".history-entry__value").map(value => value.text())).toEqual([
            "pages.deck.history.zones.main",
            "pages.deck.history.zones.side"
        ]);
        expect(mountEntry("quantity", 1, { zone: "main" }).find(".history-entry__value").exists()).toBe(false);
    });

    it("spells a plan out, the proxy only when it is one", () => {
        withChangeSentence();
        expect(
            entry("plan", 1, {
                from: { finish: "nonfoil", language: "en", proxy: false },
                to: { finish: "foil", language: "de", proxy: true }
            })
        ).toBe(
            "Sol Ring: enums.finishes.nonfoil, enums.card_languages.en → enums.finishes.foil, enums.card_languages.de, pages.deck.history.proxy"
        );
    });

    it("tells claims taken and given back", () => {
        expect(entry("claims", 2, {})).toBe("pages.deck.history.claimed");
        expect(entry("claims", -2, {})).toBe("pages.deck.history.unclaimed");
    });

    it("tells a command-zone slot taken over, filled and emptied", () => {
        setTestMessages({
            de: {
                pages: {
                    deck: {
                        history: {
                            role_changed: "{role}: {from} → {to}",
                            role_set: "{role}: {card}",
                            role_cleared: "{role} {card} entfernt",
                            roles: { commander: "Commander", companion: "Gefährte" }
                        }
                    }
                }
            }
        });

        expect(entry("role", null, { role: "commander", from: "Krenko" }, "Purphoros")).toBe(
            "Commander: Krenko → Purphoros"
        );
        expect(entry("role", null, { role: "commander", from: null }, "Purphoros")).toBe("Commander: Purphoros");
        expect(entry("role", null, { role: "companion", from: "Lurrus" }, null)).toBe("Gefährte Lurrus entfernt");
    });

    it("tells how the deck was made, one card or more", () => {
        setTestMessages({
            de: {
                pages: {
                    deck: {
                        history: {
                            created: {
                                duplicate:
                                    "Von „{from}“ mit {count} Karte kopiert | Von „{from}“ mit {count} Karten kopiert"
                            }
                        }
                    }
                }
            }
        });

        expect(entry("created", 100, { source: "duplicate", from: "Goblins" }, null)).toBe(
            "Von „Goblins“ mit 100 Karten kopiert"
        );
        expect(entry("created", 1, { source: "duplicate", from: "Goblins" }, null)).toBe(
            "Von „Goblins“ mit 1 Karte kopiert"
        );
    });
});
