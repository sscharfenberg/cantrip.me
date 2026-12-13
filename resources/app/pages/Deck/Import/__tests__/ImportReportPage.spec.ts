import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import ImportReportPage from "../ImportReportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

type Report = InstanceType<typeof ImportReportPage>["$props"]["report"];

const report = (overrides: Partial<Report> = {}): Report => ({
    imported: 4,
    commanders: 0,
    companion: 0,
    skipped: 0,
    skipped_rows: [],
    moved_rows: [],
    source: "archidekt",
    deck: { id: "deck-1", name: "Burn" },
    ...overrides
});

describe("Deck ImportReportPage", () => {
    it("names the new deck and leads to it", () => {
        const wrapper = mount(ImportReportPage, { props: { report: report() } });

        expect(wrapper.text()).toContain("pages.deck_import.report.deck");
        expect(wrapper.find('a[href="/decks/deck-1"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/decks/import"]').exists()).toBe(true);
    });

    it("lists the rows imported to the main deck because the format has no slot for their role", () => {
        const wrapper = mount(ImportReportPage, {
            props: {
                report: report({ moved_rows: [{ row: 2, name: "Atraxa, Praetors' Voice", reason: "no_command_zone" }] })
            }
        });

        const text = wrapper.text();
        expect(text).toContain("pages.deck_import.results.moved");
        expect(text).toContain("Atraxa, Praetors' Voice");
        expect(text).toContain("pages.deck_import.results.moved_reasons.no_command_zone");
    });

    it("shows no table when every row found its place", () => {
        const wrapper = mount(ImportReportPage, { props: { report: report({ commanders: 1 }) } });

        expect(wrapper.text()).not.toContain("pages.deck_import.results.moved");
        expect(wrapper.text()).toContain("pages.deck_import.results.commanders");
        expect(wrapper.findAll("table")).toHaveLength(0);
    });
});
