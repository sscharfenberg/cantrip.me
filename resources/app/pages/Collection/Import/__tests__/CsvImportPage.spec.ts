import { mount } from "@vue/test-utils";
import { describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { formMocks, setPageProps } from "@/test/inertia.ts";
import FileUpload from "Components/Form/FileUpload/FileUpload.vue";
import CsvImportPage from "../CsvImportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

const mountPage = () =>
    mount(CsvImportPage, {
        props: {
            container: null,
            containers: [],
            maxUploadBytes: 2097152,
            allowedTypes: [".csv"],
            sources: ["cantrip"],
            results: null
        },
        global: { stubs: { FileUpload: true, MonoSelect: true } }
    });

describe("Collection CsvImportPage", () => {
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
});
