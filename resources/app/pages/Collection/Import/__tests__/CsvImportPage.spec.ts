import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { installFetchMock } from "@/test/http.ts";
import type { FetchMock } from "@/test/http.ts";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import FileUpload from "Components/Form/FileUpload/FileUpload.vue";
import type { UploadPhase } from "Components/Form/FileUpload/useFileUpload.ts";
import MonoSelect from "Components/Form/Select/MonoSelect.vue";
import ProgressSteps from "Components/UI/ProgressSteps.vue";
import CsvImportPage from "../CsvImportPage.vue";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

let http: FetchMock;

beforeEach(() => {
    setPageProps({ csrfToken: "csrf" });
    http = installFetchMock();
});

afterEach(() => {
    vi.useRealTimers();
});

const render = (container: { id: string; name: string } | null = null) =>
    mount(CsvImportPage, {
        props: {
            container: container as never,
            containers: [
                { id: "c-1", name: "Binder" },
                { id: "c-2", name: "Box" }
            ] as never,
            maxUploadBytes: 2097152,
            allowedTypes: [".csv", ".txt"],
            sources: ["cantrip", "moxfield", "archidekt"]
        },
        global: { stubs: { FileUpload: true, MonoSelect: true } }
    });
type Wrapper = ReturnType<typeof render>;

/** Play the upload through the stubbed drop zone: sent, read, answered. */
const uploaded = async (wrapper: Wrapper, answer: { filename: string; source: string | null }) => {
    const upload = wrapper.findComponent(FileUpload);
    upload.vm.$emit("update:progress", 100);
    upload.vm.$emit("update:phase", "analysed" satisfies UploadPhase);
    upload.vm.$emit("success", answer);
    await flushPromises();
};

const selects = (wrapper: Wrapper) => wrapper.findAllComponents(MonoSelect);
const steps = (wrapper: Wrapper) => wrapper.findComponent(ProgressSteps).props("steps");
const submit = async (wrapper: Wrapper) => {
    await wrapper.find("form").trigger("submit");
    await flushPromises();
};

describe("Collection CsvImportPage — the file first", () => {
    it("shows only the drop zone before a file is picked", () => {
        const wrapper = render();

        expect(wrapper.findComponent(FileUpload).props("action")).toBe("/collection/import/upload");
        expect(selects(wrapper)).toHaveLength(0);
        expect(wrapper.findComponent(ProgressSteps).exists()).toBe(false);
        expect(wrapper.find("button[type=submit]").exists()).toBe(false);
    });

    it("shows the steps while the file travels, the bar's progress on the first", async () => {
        const wrapper = render();
        const upload = wrapper.findComponent(FileUpload);

        upload.vm.$emit("update:phase", "uploading");
        upload.vm.$emit("update:progress", 40);
        await flushPromises();

        expect(steps(wrapper).map(s => [s.key, s.state])).toEqual([
            ["upload", "active"],
            ["analyse", "pending"],
            ["import", "pending"]
        ]);
        expect(steps(wrapper)[0].progress).toBe(40);

        upload.vm.$emit("update:phase", "analysing");
        await flushPromises();
        expect(steps(wrapper).map(s => s.state)).toEqual(["done", "active", "pending"]);
    });

    it("shows why the server refused the file, and no fields", async () => {
        const wrapper = render();
        const upload = wrapper.findComponent(FileUpload);

        upload.vm.$emit("update:phase", "analysis_failed");
        upload.vm.$emit("update:error", "The file could not be read.");
        await flushPromises();

        expect(steps(wrapper)[1]).toMatchObject({ state: "failed", detail: "The file could not be read." });
        expect(selects(wrapper)).toHaveLength(0);
    });

    it("picks the source the server recognised and says so", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", source: "moxfield" });

        expect(selects(wrapper)[0].props("selected")).toBe("moxfield");
        expect(steps(wrapper)[1]).toMatchObject({ state: "done", detail: "pages.import.steps.detected" });
        expect(wrapper.find("button[type=submit]").attributes("disabled")).toBeUndefined();
    });

    it("asks for the source of a file it did not recognise", async () => {
        const wrapper = render();

        await uploaded(wrapper, { filename: "f.csv", source: null });

        expect(selects(wrapper)[0].props("selected")).toBe("");
        expect(steps(wrapper)[1].detail).toBe("pages.import.steps.not_detected");
        expect(wrapper.text()).toContain("pages.import.source_missing");
        expect(wrapper.find("button[type=submit]").attributes("disabled")).toBeDefined();

        selects(wrapper)[0].vm.$emit("change", "archidekt");
        await flushPromises();
        expect(wrapper.find("button[type=submit]").attributes("disabled")).toBeUndefined();
    });

    it("preselects the container the page was opened from", async () => {
        const wrapper = render({ id: "c-2", name: "Box" });

        await uploaded(wrapper, { filename: "f.csv", source: "cantrip" });

        expect(selects(wrapper)[1].props("selected")).toBe("c-2");
    });

    it("hides the fields again when the file is removed", async () => {
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "cantrip" });

        wrapper.findComponent(FileUpload).vm.$emit("update:phase", "idle");
        wrapper.findComponent(FileUpload).vm.$emit("clear");
        await flushPromises();

        expect(selects(wrapper)).toHaveLength(0);
    });
});

describe("Collection CsvImportPage — the import", () => {
    it("imports the upload, shows it done, then opens the report", async () => {
        vi.useFakeTimers();
        http.json("/collection/import", { redirect: "/collection/import/report" });
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "cantrip" });
        selects(wrapper)[1].vm.$emit("change", "c-1");

        await submit(wrapper);

        expect(http.lastCall("/collection/import")?.body).toEqual({
            source: "cantrip",
            container: "c-1",
            filename: "f.csv"
        });
        expect(steps(wrapper)[2]).toMatchObject({ state: "done", detail: "pages.import.steps.done" });
        expect(wrapper.find("button[type=submit]").attributes("disabled")).toBeDefined();
        expect(wrapper.findComponent(FileUpload).props("disabled")).toBe(true);
        expect(routerMock.visit).not.toHaveBeenCalled();

        vi.advanceTimersByTime(800);
        expect(routerMock.visit).toHaveBeenCalledWith("/collection/import/report");
    });

    it("sends no container when none is picked", async () => {
        http.json("/collection/import", { redirect: "/collection/import/report" });
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "moxfield" });

        await submit(wrapper);

        expect(http.lastCall("/collection/import")?.body).toMatchObject({ container: null });
    });

    it("shows a spinner on the import step while it runs and sends it once", async () => {
        http.hang("/collection/import");
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "cantrip" });

        await submit(wrapper);
        await submit(wrapper);

        expect(steps(wrapper)[2]).toMatchObject({ state: "active" });
        expect(steps(wrapper)[2].progress).toBeUndefined();
        expect(http.callsTo("/collection/import")).toHaveLength(1);
    });

    it("shows a refusal on the step and lets the user pick another source and retry", async () => {
        http.json("/collection/import", { errors: { filename: ["The file misses the columns name."] } }, 422);
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "archidekt" });

        await submit(wrapper);

        expect(steps(wrapper)[2]).toMatchObject({ state: "failed", detail: "The file misses the columns name." });
        expect(wrapper.find("button[type=submit]").attributes("disabled")).toBeUndefined();
        expect(routerMock.visit).not.toHaveBeenCalled();
    });

    it("shows a field's refusal at the field", async () => {
        http.json("/collection/import", { errors: { container: ["The container is invalid."] } }, 422);
        const wrapper = render();
        await uploaded(wrapper, { filename: "f.csv", source: "cantrip" });

        await submit(wrapper);

        expect(wrapper.text()).toContain("The container is invalid.");
    });
});

describe("Collection CsvImportPage — the import help", () => {
    const helpLink = (wrapper: Wrapper) => wrapper.find('a[href^="/help/import"]');

    it("links the help page's collections, then its section about the recognised export", async () => {
        const wrapper = render();
        expect(helpLink(wrapper).attributes("href")).toBe("/help/import#collections");
        expect(helpLink(wrapper).attributes("target")).toBe("_blank");

        await uploaded(wrapper, { filename: "f.csv", source: "moxfield" });

        expect(helpLink(wrapper).attributes("href")).toBe("/help/import#collection-moxfield");
        expect(helpLink(wrapper).text()).toContain("pages.help.import.link_source");
    });
});
