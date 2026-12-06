// @vitest-environment node

import { describe, expect, it, vi } from "vitest";
import { useToast } from "Composables/useToast.ts";
import { requestFailureKey, toastRequestFailure } from "../requestFailure.ts";

vi.mock("@/i18n.ts", () => ({ getI18n: () => ({ global: { t: (key: string) => `t:${key}` } }) }));

describe("requestFailureKey", () => {
    it.each([
        [419, "toast.request.session_expired"],
        [429, "toast.request.too_many_attempts"],
        [503, "toast.maintenance"],
        [500, "toast.request.failed"],
        [404, "toast.request.failed"],
        [0, "toast.request.failed"]
    ])("names status %i as %s", (status, key) => {
        expect(requestFailureKey(status)).toBe(key);
    });
});

describe("toastRequestFailure", () => {
    it("shows the translated message as an error toast", () => {
        const { activeToasts, removeToast } = useToast();

        toastRequestFailure(419);

        const toast = activeToasts.value[activeToasts.value.length - 1];
        expect(toast).toMatchObject({ message: "t:toast.request.session_expired", type: "error" });
        removeToast(toast!.id);
    });
});
