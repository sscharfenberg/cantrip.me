import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { setTestMessages } from "@/test/i18n.ts";
import type { DeckAlert, DeckAlertGroup, DeckAlertKind } from "Types/deckAlerts.ts";
import DeckAlertRow from "../DeckAlertRow.vue";
import DeckAlertsBox from "../DeckAlertsBox.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const alert = (id: string, kind: DeckAlertKind = "banned"): DeckAlert => ({
    id,
    kind,
    format: "paupercommander",
    card: { oracle_card_id: `oracle-${id}`, name: `Card ${id}`, image: `/images/${id}.webp` },
    created_at: null
});
const groups: DeckAlertGroup[] = [
    { deck: { id: "deck-a", name: "Alpha" }, alerts: [alert("1"), alert("2", "unbanned")] },
    { deck: { id: "deck-b", name: "Beta" }, alerts: [alert("3", "game_changer")] }
];
const render = (props: Partial<InstanceType<typeof DeckAlertsBox>["$props"]> = {}) =>
    mount(DeckAlertsBox, { props: { groups, busy: false, ...props } });

describe("DeckAlertsBox", () => {
    it("renders nothing without alerts", () => {
        expect(render({ groups: [] }).find("section").exists()).toBe(false);
    });

    it("lists every alert, naming and linking each deck when asked", () => {
        const wrapper = render({ linkDecks: true });

        expect(wrapper.findAll("li")).toHaveLength(3);
        expect(wrapper.findAllComponents({ name: "LabelledLink" }).map(link => link.props("icon"))).toEqual(["deck", "deck"]);
        expect(wrapper.findAll("a").map(link => [link.attributes("href"), link.text()])).toEqual([
            ["/decks/deck-a", "Alpha"],
            ["/decks/deck-b", "Beta"]
        ]);
    });

    it("names no deck on the deck's own page", () => {
        expect(render().findAll("a")).toHaveLength(0);
    });

    it("starts open in a collapsible, counting the alerts in its head", () => {
        const wrapper = render();

        expect(wrapper.find(".collapsible__head").attributes("aria-expanded")).toBe("true");
        expect(wrapper.find(".deck-alerts__count").text()).toBe("3");
    });

    it("hands a row's dismissal and the dismiss-all button up", async () => {
        const wrapper = render();

        await wrapper.findAll(".deck-alert__dismiss")[1].trigger("click");
        await wrapper.find(".deck-alerts__actions button").trigger("click");

        expect(wrapper.emitted("dismiss")).toEqual([[groups[0].alerts[1]]]);
        expect(wrapper.emitted("dismissAll")).toEqual([[]]);
    });

    it("disables every button while a dismissal is on its way", () => {
        const disabled = render({ busy: true })
            .findAll(".deck-alerts__body button")
            .map(button => button.attributes("disabled") !== undefined);

        expect(disabled).toEqual([true, true, true, true]);
    });
});

describe("DeckAlertRow", () => {
    const row = (kind: DeckAlertKind) =>
        mount(DeckAlertRow, { props: { alert: alert("1", kind), busy: false } });

    it("says what changed, with the card and the format's name", () => {
        setTestMessages({
            de: {
                pages: { deck_alerts: { kinds: { banned: "{card} ist in {format} gebannt." } } },
                enums: { card_formats: { paupercommander: "Pauper Commander" } }
            }
        });

        expect(row("banned").find(".deck-alert__text").text()).toBe("Card 1 ist in Pauper Commander gebannt.");
    });

    it.each([
        ["banned", "warning"],
        ["game_changer", "warning"],
        ["unbanned", "info"],
        ["no_longer_game_changer", "info"]
    ] as const)("marks a %s change with the %s icon", (kind, icon) => {
        expect(row(kind).findComponent({ name: "Icon" }).props("name")).toBe(icon);
    });

    it("names the card in the dismiss button's label", () => {
        expect(row("banned").find("button").attributes("aria-label")).toBe("pages.deck_alerts.dismiss_label");
    });
});
