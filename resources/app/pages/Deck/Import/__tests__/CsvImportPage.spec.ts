import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { formMocks, setPageProps } from "@/test/inertia.ts";
import FileUpload from "Components/Form/FileUpload/FileUpload.vue";
import CsvImportPage from "../CsvImportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

type Results = InstanceType<typeof CsvImportPage>["$props"]["results"];

const mountPage = (results: Results = null) =>
    mount(CsvImportPage, {
        props: {
            maxUploadBytes: 2097152,
            allowedTypes: [".csv"],
            sources: ["cantrip"],
            formats: ["commander"],
            nameMax: 64,
            results
        },
        global: { stubs: { FileUpload: true, MonoSelect: true } }
    });

const results = (overrides: Partial<NonNullable<Results>> = {}): NonNullable<Results> => ({
    imported: 4,
    commanders: 0,
    companion: 0,
    skipped: 0,
    skipped_rows: [],
    moved_rows: [],
    deck: { id: "deck-1", name: "Burn" },
    ...overrides
});

describe("Deck CsvImportPage", () => {
    it("takes the import once: the button stays disabled while it runs", async () => {
        setPageProps({ csrfToken: "csrf" });
        const wrapper = mountPage();
        const button = () => wrapper.find("button.btn-primary");

        wrapper.findComponent(FileUpload).vm.$emit("success", "upload.csv");
        await nextTick();
        expect(button().attributes("disabled")).toBeUndefined();

        formMocks[formMocks.length - 1].processing = true;
        await nextTick();
        expect(button().attributes("disabled")).toBeDefined();
    });

    it("lists the rows imported to the main deck because the format has no slot for their role", () => {
        const wrapper = mountPage(
            results({ moved_rows: [{ row: 2, name: "Atraxa, Praetors' Voice", reason: "no_command_zone" }] })
        );

        const text = wrapper.text();
        expect(text).toContain("pages.deck_import.results.moved");
        expect(text).toContain("Atraxa, Praetors' Voice");
        expect(text).toContain("pages.deck_import.results.moved_reasons.no_command_zone");
    });

    it("shows no moved-rows table when every role found its slot", () => {
        const wrapper = mountPage(results());

        expect(wrapper.text()).not.toContain("pages.deck_import.results.moved");
        expect(wrapper.findAll("table")).toHaveLength(0);
    });
});
