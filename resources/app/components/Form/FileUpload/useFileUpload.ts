import { usePage } from "@inertiajs/vue3";
import { onBeforeUnmount, ref, type Ref } from "vue";
import { useI18n } from "vue-i18n";
import { requestFailureKey } from "@/utils/requestFailure.ts";

/**
 * Where an upload stands:
 * - `uploading`: the file is on its way, `progress` says how far;
 * - `analysing`: the server has the file and is reading it;
 * - `analysed`: the server answered with what it recognised;
 * - `upload_failed` / `analysis_failed`: the file did not arrive, or the
 *   server refused it once it had read it.
 */
export type UploadPhase = "idle" | "uploading" | "analysing" | "analysed" | "upload_failed" | "analysis_failed";

/** The file the user picked, as shown in the chip. */
export type PickedFile = { name: string; size: number };

export type UseFileUploadReturn = {
    /** The picked file, null before a pick and after clearing. */
    file: Ref<PickedFile | null>;
    /** Where the upload stands. */
    phase: Ref<UploadPhase>;
    /** Upload progress, 0–100. */
    progress: Ref<number>;
    /** Why the upload failed, empty otherwise. */
    error: Ref<string>;
    /** Check a picked or dropped file and send it. */
    pick: (file: File) => void;
    /** Abort a running upload and forget the file. */
    clear: () => void;
};

export type FileUploadOptions = {
    /** The URL to POST the file to. */
    action: () => string;
    /** Accepted extensions, lower case with the dot (".csv"); empty accepts any. */
    allowedTypes: () => string[];
    /** Largest file the server takes, in bytes; 0 for no check here. */
    maxBytes: () => number;
    /** Called with the server's JSON answer once it has read the file. */
    onSuccess: (response: unknown) => void;
    /** Called when the file is cleared. */
    onClear: () => void;
};

/**
 * Upload one file with XMLHttpRequest — the only browser API that reports
 * upload progress (`xhr.upload.onprogress`) — and say what is happening:
 * the bar while the bytes travel, then `analysing` from the moment the last
 * byte arrived until the server answers. A file of the wrong type or too
 * large for the server is refused before anything is sent.
 */
export const useFileUpload = (options: FileUploadOptions): UseFileUploadReturn => {
    const page = usePage();
    const { t } = useI18n();

    const file = ref<PickedFile | null>(null);
    const phase = ref<UploadPhase>("idle");
    const progress = ref(0);
    const error = ref("");
    let request: XMLHttpRequest | null = null;

    /**
     * The first error the server gave for the file; else what its status
     * means — too large, an expired session, too many attempts — else a
     * general one.
     */
    const messageOf = (xhr: XMLHttpRequest): string => {
        try {
            const body = JSON.parse(xhr.responseText) as { errors?: Record<string, string[]>; message?: string };
            const first = body.errors?.file?.[0] ?? Object.values(body.errors ?? {})[0]?.[0];
            if (first) return first;
        } catch {
            /* not JSON — a proxy's error page, a dropped connection */
        }
        if (xhr.status === 413) return t("components.file_upload.too_large");
        const key = requestFailureKey(xhr.status);
        return key === requestFailureKey(500) ? t("components.file_upload.failed") : t(key);
    };

    /**
     * The name the file travels under: `import` and its extension. The server
     * reads an upload by its content only, and the user's own name may hold
     * an apostrophe ("They're Just Like Us.txt"), which the WAF refuses in a
     * multipart file name as a bypass attempt (CRS 920120). The page shows the
     * picked file's own name.
     */
    const sentName = (picked: File): string =>
        `import${/\.[a-z0-9]{1,8}$/i.exec(picked.name)?.[0].toLowerCase() ?? ""}`;

    const fail = (at: "upload_failed" | "analysis_failed", message: string) => {
        request = null;
        phase.value = at;
        error.value = message;
    };

    const send = (picked: File) => {
        const formData = new FormData();
        formData.append("file", picked, sentName(picked));
        const xhr = new XMLHttpRequest();
        request = xhr;

        xhr.upload.addEventListener("progress", event => {
            if (event.lengthComputable && event.total > 0) {
                progress.value = Math.min(100, Math.round((event.loaded / event.total) * 100));
            }
        });
        xhr.upload.addEventListener("load", () => {
            if (request !== xhr) return;
            progress.value = 100;
            phase.value = "analysing";
        });
        xhr.addEventListener("load", () => {
            if (request !== xhr) return;
            const uploaded = phase.value === "analysing";
            if (xhr.status < 200 || xhr.status >= 300) {
                fail(uploaded || xhr.status === 422 ? "analysis_failed" : "upload_failed", messageOf(xhr));
                return;
            }
            let body: unknown;
            try {
                body = JSON.parse(xhr.responseText);
            } catch {
                fail("analysis_failed", t("components.file_upload.failed"));
                return;
            }
            request = null;
            progress.value = 100;
            phase.value = "analysed";
            options.onSuccess(body);
        });
        xhr.addEventListener("error", () => {
            if (request !== xhr) return;
            fail(phase.value === "analysing" ? "analysis_failed" : "upload_failed", t("components.file_upload.failed"));
        });

        progress.value = 0;
        phase.value = "uploading";
        xhr.open("POST", options.action());
        xhr.setRequestHeader("X-CSRF-TOKEN", page.props.csrfToken as string);
        xhr.setRequestHeader("Accept", "application/json");
        xhr.send(formData);
    };

    const pick = (picked: File) => {
        request?.abort();
        request = null;
        file.value = { name: picked.name, size: picked.size };
        error.value = "";
        progress.value = 0;

        const types = options.allowedTypes().map(type => type.toLowerCase());
        const extension = picked.name.includes(".")
            ? picked.name.slice(picked.name.lastIndexOf(".")).toLowerCase()
            : "";
        if (types.length > 0 && !types.includes(extension)) {
            fail("upload_failed", t("components.file_upload.wrong_type", { types: types.join(", ") }));
            return;
        }
        if (options.maxBytes() > 0 && picked.size > options.maxBytes()) {
            fail("upload_failed", t("components.file_upload.too_large"));
            return;
        }
        send(picked);
    };

    const clear = () => {
        request?.abort();
        request = null;
        file.value = null;
        phase.value = "idle";
        progress.value = 0;
        error.value = "";
        options.onClear();
    };

    onBeforeUnmount(() => {
        request?.abort();
        request = null;
    });

    return { file, phase, progress, error, pick, clear };
};
