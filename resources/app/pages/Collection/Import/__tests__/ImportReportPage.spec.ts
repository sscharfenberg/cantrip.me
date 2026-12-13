import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import ImportReportPage from "../ImportReportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

type Report = InstanceType<typeof ImportReportPage>["$props"]["report"];

const report = (overrides: Partial<Report> = {}): Report => ({
    imported: 12,
    merged: 3,
    skipped: 0,
    skipped_rows: [],
    source: "moxfield",
    container: null,
    ...overrides
});

describe("Collection ImportReportPage", () => {
    it("lists the skipped rows with their reasons", () => {
        const wrapper = mount(ImportReportPage, {
            props: {
                report: report({
                    skipped: 1,
                    skipped_rows: [{ row: 7, name: "Nowhere Card", reason: "card_not_found" }]
                })
            }
        });

        expect(wrapper.text()).toContain("pages.import.results.skipped");
        expect(wrapper.findAll("tbody tr")).toHaveLength(1);
        expect(wrapper.find("tbody").text()).toContain("Nowhere Card");
        expect(wrapper.find("tbody").text()).toContain("pages.import.results.reasons.card_not_found");
    });

    it("shows no table when nothing was skipped", () => {
        const wrapper = mount(ImportReportPage, { props: { report: report() } });

        expect(wrapper.find("table").exists()).toBe(false);
        expect(wrapper.text()).not.toContain("pages.import.results.skipped");
    });

    it("leads to the container the cards went into, else to the collection", () => {
        const into = mount(ImportReportPage, {
            props: { report: report({ container: { id: "c-1", name: "Binder" } }) }
        });
        const loose = mount(ImportReportPage, { props: { report: report() } });

        expect(into.find('a[href="/containers/c-1"]').exists()).toBe(true);
        expect(into.text()).toContain("pages.import.report.into_container");
        expect(loose.find('a[href="/collection"]').exists()).toBe(true);
        expect(loose.find('a[href="/collection/import"]').exists()).toBe(true);
    });
});
