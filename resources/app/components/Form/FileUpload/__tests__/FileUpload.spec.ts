import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { setPageProps } from "@/test/inertia.ts";
import FileUpload from "../FileUpload.vue";
import type { UploadPhase } from "../useFileUpload.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());

/** An XMLHttpRequest double: the test plays the network, step by step. */
class FakeXhr extends EventTarget {
    static instances: FakeXhr[] = [];
    upload = new EventTarget();
    status = 0;
    responseText = "";
    method = "";
    url = "";
    headers: Record<string, string> = {};
    sent: FormData | null = null;
    aborted = false;

    constructor() {
        super();
        FakeXhr.instances.push(this);
    }

    open(method: string, url: string) {
        this.method = method;
        this.url = url;
    }

    setRequestHeader(name: string, value: string) {
        this.headers[name] = value;
    }

    send(body: FormData) {
        this.sent = body;
    }

    abort() {
        this.aborted = true;
    }

    /** Bytes on their way. */
    progress(loaded: number, total: number) {
        this.upload.dispatchEvent(new ProgressEvent("progress", { lengthComputable: true, loaded, total }));
    }

    /** The last byte arrived; the server reads the file. */
    uploaded() {
        this.upload.dispatchEvent(new ProgressEvent("load"));
    }

    /** The server answers. */
    respond(status: number, body: unknown) {
        this.status = status;
        this.responseText = typeof body === "string" ? body : JSON.stringify(body);
        this.dispatchEvent(new ProgressEvent("load"));
    }

    /** The connection dropped. */
    drop() {
        this.dispatchEvent(new ProgressEvent("error"));
    }
}

const xhr = () => FakeXhr.instances[FakeXhr.instances.length - 1];

beforeEach(() => {
    FakeXhr.instances = [];
    vi.stubGlobal("XMLHttpRequest", FakeXhr);
    setPageProps({ csrfToken: "csrf-token" });
});

const render = (props: Record<string, unknown> = {}) =>
    mount(FileUpload, {
        props: { action: "/upload", allowedTypes: [".csv", ".txt"], maxBytes: 1000, ...props }
    });

/** Pick a file through the file input. */
const choose = async (wrapper: ReturnType<typeof render>, file: File) => {
    const input = wrapper.find("input[type=file]");
    Object.defineProperty(input.element, "files", { value: [file], configurable: true });
    await input.trigger("change");
};

const csv = (name = "export.csv", size = 10) => new File(["x".repeat(size)], name, { type: "text/csv" });

/** The last value the component sent for a model. */
const model = <T>(wrapper: ReturnType<typeof render>, name: string): T =>
    (wrapper.emitted(`update:${name}`) ?? []).slice(-1)[0]?.[0] as T;

describe("FileUpload — the drop zone", () => {
    it("offers the zone with the accepted types and the size limit until a file is picked", () => {
        const wrapper = render();

        expect(wrapper.find(".file-drop").exists()).toBe(true);
        expect(wrapper.find("input[type=file]").attributes("accept")).toBe(".csv,.txt");
        expect(wrapper.findAll(".file-upload__requirements li")).toHaveLength(3);
        expect(wrapper.find(".file-upload__chip").exists()).toBe(false);
    });

    it("marks the zone while a file is dragged over it, children included", async () => {
        const wrapper = render();
        const zone = wrapper.find(".file-drop");

        await zone.trigger("dragenter");
        await wrapper.find(".file-drop__title").trigger("dragenter");
        await zone.trigger("dragleave");
        expect(zone.classes()).toContain("file-drop--over");

        await zone.trigger("dragleave");
        expect(zone.classes()).not.toContain("file-drop--over");
    });

    it("uploads a dropped file", async () => {
        const wrapper = render();

        await wrapper.find(".file-drop").trigger("drop", { dataTransfer: { files: [csv("dropped.csv")] } });

        expect(xhr().sent?.get("file")).toBeInstanceOf(File);
        expect(wrapper.find(".file-upload__name").text()).toBe("dropped.csv");
    });

    it("takes no drop while disabled", async () => {
        const wrapper = render({ disabled: true });

        await wrapper.find(".file-drop").trigger("drop", { dataTransfer: { files: [csv()] } });

        expect(FakeXhr.instances).toHaveLength(0);
    });
});

describe("FileUpload — the upload", () => {
    it("reports each phase: the bar while sending, analysing once sent, then the answer", async () => {
        const wrapper = render();

        await choose(wrapper, csv());
        expect(xhr().method).toBe("POST");
        expect(xhr().url).toBe("/upload");
        expect(xhr().headers["X-CSRF-TOKEN"]).toBe("csrf-token");
        expect(model<UploadPhase>(wrapper, "phase")).toBe("uploading");

        xhr().progress(250, 1000);
        expect(model<number>(wrapper, "progress")).toBe(25);

        xhr().uploaded();
        expect(model<UploadPhase>(wrapper, "phase")).toBe("analysing");
        expect(model<number>(wrapper, "progress")).toBe(100);

        xhr().respond(200, { filename: "abc.csv", source: "moxfield" });
        expect(model<UploadPhase>(wrapper, "phase")).toBe("analysed");
        expect(wrapper.emitted("success")?.[0]).toEqual([{ filename: "abc.csv", source: "moxfield" }]);
    });

    it("sends the file under a neutral name, and shows its own", async () => {
        const wrapper = render();

        await choose(wrapper, csv('Angels_ They\'re Just Like Us; "v2"=final.TXT'));

        const sent = xhr().sent?.get("file") as File;
        expect(sent.name).toBe("import.txt");
        expect(await sent.text()).toBe("x".repeat(10));
        expect(wrapper.find(".file-upload__name").text()).toBe('Angels_ They\'re Just Like Us; "v2"=final.TXT');
    });

    it("shows the picked file with its size", async () => {
        const wrapper = render();

        await choose(wrapper, csv("my collection.csv", 512));

        expect(wrapper.find(".file-drop").exists()).toBe(false);
        expect(wrapper.find(".file-upload__name").text()).toBe("my collection.csv");
        expect(wrapper.find(".file-upload__size").text()).toBe("512 B");
    });

    it("reports the server's reason when it refuses the file it read", async () => {
        const wrapper = render();

        await choose(wrapper, csv());
        xhr().uploaded();
        xhr().respond(422, { message: "x", errors: { file: ["Not a deck list."] } });

        expect(model<UploadPhase>(wrapper, "phase")).toBe("analysis_failed");
        expect(model<string>(wrapper, "error")).toBe("Not a deck list.");
        expect(wrapper.emitted("success")).toBeUndefined();
    });

    it("reports a dropped connection as a failed upload", async () => {
        const wrapper = render();

        await choose(wrapper, csv());
        xhr().drop();

        expect(model<UploadPhase>(wrapper, "phase")).toBe("upload_failed");
        expect(model<string>(wrapper, "error")).toBe("components.file_upload.failed");
    });

    it("reads a proxy's 413 page as a file too large", async () => {
        const wrapper = render();

        await choose(wrapper, csv());
        xhr().respond(413, "<html>Request Entity Too Large</html>");

        expect(model<UploadPhase>(wrapper, "phase")).toBe("upload_failed");
        expect(model<string>(wrapper, "error")).toBe("components.file_upload.too_large");
    });

    it("reads an expired session as such", async () => {
        const wrapper = render();

        await choose(wrapper, csv());
        xhr().uploaded();
        xhr().respond(419, { message: "CSRF token mismatch." });

        expect(model<string>(wrapper, "error")).toBe("toast.request.session_expired");
    });

    it.each([
        ["a type it does not accept", csv("deck.pdf"), "components.file_upload.wrong_type"],
        ["a file over the limit", csv("big.csv", 1001), "components.file_upload.too_large"]
    ])("refuses %s before sending anything", async (_case, file, message) => {
        const wrapper = render();

        await choose(wrapper, file);

        expect(FakeXhr.instances).toHaveLength(0);
        expect(model<UploadPhase>(wrapper, "phase")).toBe("upload_failed");
        expect(model<string>(wrapper, "error")).toBe(message);
    });

    it("takes an upper-case extension", async () => {
        const wrapper = render();

        await choose(wrapper, csv("EXPORT.CSV"));

        expect(FakeXhr.instances).toHaveLength(1);
    });
});

describe("FileUpload — removing the file", () => {
    it("aborts a running upload, forgets the file and ignores a late answer", async () => {
        const wrapper = render();
        await choose(wrapper, csv());
        const request = xhr();

        await wrapper.find(".btn-clear").trigger("click");
        request.respond(200, { filename: "abc.csv" });
        await nextTick();

        expect(request.aborted).toBe(true);
        expect(wrapper.emitted("clear")).toHaveLength(1);
        expect(wrapper.emitted("success")).toBeUndefined();
        expect(model<UploadPhase>(wrapper, "phase")).toBe("idle");
        expect(wrapper.find(".file-drop").exists()).toBe(true);
    });

    it("cannot remove the file while the page works with it", async () => {
        const wrapper = render();
        await choose(wrapper, csv());
        await wrapper.setProps({ disabled: true });

        expect(wrapper.find(".btn-clear").attributes("disabled")).toBeDefined();
    });

    it("aborts a running upload when the page is left", async () => {
        const wrapper = render();
        await choose(wrapper, csv());

        wrapper.unmount();

        expect(xhr().aborted).toBe(true);
    });
});
