import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia.ts";
import DeckFormatFolder from "../DeckFormatFolder.vue";
import type { DeckRow } from "../DecksPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const deck = (id: string, state: string): DeckRow => ({
    id,
    name: `Deck ${id}`,
    state,
    visibility: "private",
    colors: "W",
    bracket: null,
    card_count: { main: 100, companion: 0, side: 0 },
    total_worth: 42.5,
    last_activity: "2026-04-02T12:00:00+00:00",
    has_description: false,
    has_image: false,
    has_companion: false
});

const render = (props: Record<string, unknown> = {}) =>
    mount(DeckFormatFolder, {
        props: { format: "commander", decks: [deck("a", "built")], initialOpen: false, ...props },
        attachTo: document.body
    });

/** The state-count badges, in render order. */
const badges = (wrapper: ReturnType<typeof render>) => wrapper.findAll(".badges .badge");

beforeEach(() => {
    // `DeckListDetailsLink` formats each deck's worth, which reads the currency
    // off the shared props.
    setPageProps({ auth: { user: { id: "user-1" } }, currency: "eur" });
});

describe("DeckFormatFolder — the header", () => {
    it("names the format", () => {
        expect(render().find(".decklist__format").text()).toBe("enums.card_formats.commander");
    });

    it("counts the planned and built decks separately", () => {
        const wrapper = render({
            decks: [deck("a", "built"), deck("b", "built"), deck("c", "planned")]
        });

        expect(badges(wrapper).map(badge => badge.text())).toEqual(["1", "2"]);
    });

    it("colours the built count as done, distinct from the neutral planned one", () => {
        // `info` is `Badge`'s own default, so only the `success` half of this
        // constrains the component — stated here so the pairing is not read as
        // stronger than it is.
        const wrapper = render({ decks: [deck("a", "built"), deck("b", "planned")] });

        expect(badges(wrapper)[0].classes()).toContain("info");
        expect(badges(wrapper)[1].classes()).toContain("success");
    });

    it("hides a count that would read zero", () => {
        const wrapper = render({ decks: [deck("a", "built")] });

        expect(badges(wrapper)).toHaveLength(1);
        expect(badges(wrapper)[0].classes()).toContain("success");
    });

    it("ignores archived decks, which live on their own page", () => {
        const wrapper = render({ decks: [deck("a", "archived"), deck("b", "archived")] });

        expect(badges(wrapper)).toHaveLength(0);
    });

    it("explains each count in a tooltip", () => {
        const wrapper = render({ decks: [deck("a", "planned")] });

        expect(badges(wrapper)[0].attributes("data-tooltip")).toBe("pages.decks.state_planned");
    });
});

describe("DeckFormatFolder — the body", () => {
    it("lists one entry per deck", () => {
        const wrapper = render({ decks: [deck("a", "built"), deck("b", "planned")], initialOpen: true });

        expect(wrapper.findAllComponents({ name: "DeckListDetailsLink" })).toHaveLength(2);
    });

    it("lists only the decks the badge filters let through, the header counts unchanged", async () => {
        const wrapper = render({
            decks: [deck("a", "built"), deck("b", "planned"), deck("c", "planned")],
            initialOpen: true
        });
        const planned = wrapper
            .findAll(".deck-filters button")
            .find(button => button.text() === "enums.deck_state.planned")!;

        await planned.trigger("click");

        expect(wrapper.findAllComponents({ name: "DeckListDetailsLink" }).map(link => link.props("deck").id)).toEqual([
            "b",
            "c"
        ]);
        expect(badges(wrapper).map(badge => badge.text())).toEqual(["2", "1"]);
    });

    it("says so when no deck matches", async () => {
        const visible = { ...deck("b", "planned"), visibility: "public" };
        const wrapper = render({ decks: [deck("a", "built"), visible], initialOpen: true });
        const click = (text: string) =>
            wrapper
                .findAll(".deck-filters button")
                .find(button => button.text() === text)!
                .trigger("click");

        expect(wrapper.find(".decklist__no-match").exists()).toBe(false);

        await click("enums.deck_state.built");
        await click("enums.visibility.public");

        expect(wrapper.findAllComponents({ name: "DeckListDetailsLink" })).toHaveLength(0);
        expect(wrapper.get(".decklist__no-match").text()).toBe("pages.decks.filters.no_match");
    });

    it("starts collapsed by default", () => {
        expect(render().find(".collapsible__head").attributes("aria-expanded")).toBe("false");
    });

    it("starts expanded when the URL hash named this format", () => {
        expect(render({ initialOpen: true }).find(".collapsible__head").attributes("aria-expanded")).toBe("true");
    });
});

describe("DeckFormatFolder — pages", () => {
    /** Built decks 1…n, newest first as the page sorts them. */
    const many = (count: number) => Array.from({ length: count }, (_, index) => deck(String(index + 1), "built"));
    const listed = (wrapper: ReturnType<typeof render>) =>
        wrapper.findAllComponents({ name: "DeckListDetailsLink" }).map(link => link.props("deck").id);
    const pagination = (wrapper: ReturnType<typeof render>) => wrapper.findComponent({ name: "DataTablePagination" });

    it("lists ten decks a page, offering 5, 10 and 20", () => {
        const wrapper = render({ decks: many(25), initialOpen: true });

        expect(listed(wrapper)).toEqual(["1", "2", "3", "4", "5", "6", "7", "8", "9", "10"]);
        expect(pagination(wrapper).props()).toMatchObject({ page: 1, pageSize: 10, total: 25, pageSizes: [5, 10, 20] });
    });

    it("turns the page and changes the size, keeping the decks on screen", async () => {
        const wrapper = render({ decks: many(25), initialOpen: true });

        pagination(wrapper).vm.$emit("navigate", 3);
        await wrapper.vm.$nextTick();
        expect(listed(wrapper)).toEqual(["21", "22", "23", "24", "25"]);

        // Through the pager's own select, which is where the page for the new size comes from.
        pagination(wrapper).findComponent({ name: "MonoSelect" }).vm.$emit("change", "5");
        await wrapper.vm.$nextTick();
        expect(listed(wrapper)).toEqual(["21", "22", "23", "24", "25"]);
        expect(pagination(wrapper).props()).toMatchObject({ page: 5, pageSize: 5 });
        expect(localStorage.getItem("cantrip:decks:page-size:commander")).toBe("5");
    });

    it("needs no pages for five decks or fewer", () => {
        expect(pagination(render({ decks: many(5), initialOpen: true })).exists()).toBe(false);
    });

    it("pages the filtered decks, back on the first page when the filters change", async () => {
        const decks = [...many(8), ...Array.from({ length: 12 }, (_, index) => deck(`p${index + 1}`, "planned"))];
        const wrapper = render({ decks, initialOpen: true });
        pagination(wrapper).vm.$emit("navigate", 2);
        await wrapper.vm.$nextTick();

        await wrapper
            .findAll(".deck-filters button")
            .find(button => button.text() === "enums.deck_state.planned")!
            .trigger("click");

        expect(listed(wrapper)).toEqual(["p1", "p2", "p3", "p4", "p5", "p6", "p7", "p8", "p9", "p10"]);
        expect(pagination(wrapper).props()).toMatchObject({ page: 1, total: 12 });
    });
});

describe("DeckFormatFolder — toggling", () => {
    it("tells the parent which format was opened, so it can close the others", async () => {
        const wrapper = render();

        await wrapper.find(".collapsible__head").trigger("click");

        expect(wrapper.emitted("toggle")).toEqual([["commander", true]]);
    });

    it("reports a close as well as an open", async () => {
        const wrapper = render({ initialOpen: true });

        await wrapper.find(".collapsible__head").trigger("click");

        expect(wrapper.emitted("toggle")).toEqual([["commander", false]]);
    });

    it("can be closed by the parent without emitting back at it", async () => {
        // The parent closes siblings when one opens; echoing that back would
        // be an event loop.
        const wrapper = render({ initialOpen: true });

        (wrapper.vm as unknown as { close: () => void }).close();
        await wrapper.vm.$nextTick();

        expect(wrapper.emitted("toggle")).toBeUndefined();
        expect(wrapper.find(".collapsible__head").attributes("aria-expanded")).toBe("false");
    });

    it("is a no-op to close an already-closed folder", async () => {
        const wrapper = render({ initialOpen: false });

        (wrapper.vm as unknown as { close: () => void }).close();
        await wrapper.vm.$nextTick();

        expect(wrapper.find(".collapsible__head").attributes("aria-expanded")).toBe("false");
        expect(wrapper.emitted("toggle")).toBeUndefined();

        // …and the folder still opens on the next real click, which is what a
        // botched no-op would break by latching the animation guard.
        await wrapper.find(".collapsible__head").trigger("click");

        expect(wrapper.emitted("toggle")).toEqual([["commander", true]]);
    });
});
