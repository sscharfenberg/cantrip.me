// @vitest-environment node

import { beforeEach, describe, expect, it, vi } from "vitest";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { UserSession } from "Types/userSessions.ts";
import { useSignedInDevices } from "../useSignedInDevices.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({
    getI18n: () => ({ global: { t: (key: string) => `t:${key}` } })
}));

/** Drop the toasts an earlier test raised — their state is module-level, shared by every caller. */
const clearToasts = (): void => {
    const { activeToasts, removeToast } = useToast();
    [...activeToasts.value].forEach(toast => removeToast(toast.id));
};
const toasts = () => useToast().activeToasts.value.map(({ type, message }) => ({ type, message }));

/** Answers keyed by `METHOD url`; anything unlisted is a test bug. */
let answers: Record<string, () => Response>;
const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const answer = answers[`${init.method ?? "GET"} ${url}`];
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});
/** An answer with that status; a 204 carries no body, as the Response constructor insists. */
const status =
    (code: number, body: unknown = {}) =>
    () =>
        new Response(code === 204 ? null : JSON.stringify(body), { status: code });

const phone: UserSession = {
    key: "0123456789abcdef0123456789abcdef",
    ipAddress: "203.0.113.7",
    userAgent: "Mozilla/5.0 (iPhone) Safari",
    lastActiveAt: "2026-12-19T10:00:00+00:00",
    current: false
};

describe("useSignedInDevices", () => {
    beforeEach(() => {
        clearToasts();
        setPageProps({ csrfToken: "test-csrf-token", sessions: [phone] });
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        answers = {};
    });

    it("signs out one device by its key, says so and reloads the list", async () => {
        answers[`DELETE /user/sessions/${phone.key}`] = status(204);
        const { signOut } = useSignedInDevices();

        expect(await signOut(phone)).toBe("done");

        const [, init] = fetchMock.mock.calls[0];
        expect((init.headers as Record<string, string>)["X-CSRF-TOKEN"]).toBe("test-csrf-token");
        expect((init.headers as Record<string, string>).Accept).toBe("application/json");
        expect(toasts()).toEqual([{ type: "success", message: "t:pages.dashboard.sessions.signed_out" }]);
        expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: ["sessions", "csrfToken"] });
    });

    it("signs out every other device", async () => {
        answers["DELETE /user/sessions"] = status(204);
        const { signOutOthers } = useSignedInDevices();

        expect(await signOutOthers()).toBe("done");

        expect(toasts()).toEqual([{ type: "success", message: "t:pages.dashboard.sessions.signed_out_others" }]);
    });

    it("comes back for the password when the confirmation has lapsed, and says nothing", async () => {
        answers["DELETE /user/sessions"] = status(423);
        const { signOutOthers } = useSignedInDevices();

        expect(await signOutOthers()).toBe("needs-password");

        expect(toasts()).toEqual([]);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("takes a device that is already gone as signed out", async () => {
        answers[`DELETE /user/sessions/${phone.key}`] = status(404);
        const { signOut } = useSignedInDevices();

        expect(await signOut(phone)).toBe("done");
        expect(routerMock.reload).toHaveBeenCalledOnce();
    });

    it.each([
        [429, "t:pages.dashboard.sessions.errors.throttled"],
        [500, "t:pages.dashboard.sessions.errors.request"]
    ])("says a %i went wrong and reloads nothing", async (code, message) => {
        answers["DELETE /user/sessions"] = status(code);
        const { signOutOthers } = useSignedInDevices();

        expect(await signOutOthers()).toBe("failed");

        expect(toasts()).toEqual([{ type: "error", message }]);
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it("runs one sign-out at a time", async () => {
        let release: () => void = () => {};
        answers["DELETE /user/sessions"] = status(204);
        fetchMock.mockImplementationOnce(
            () => new Promise(resolve => (release = () => resolve(new Response(null, { status: 204 }))))
        );
        const { signOutOthers, processing } = useSignedInDevices();

        const first = signOutOthers();
        expect(processing.value).toBe(true);
        expect(await signOutOthers()).toBe("cancelled");
        release();

        expect(await first).toBe("done");
        expect(processing.value).toBe(false);
        expect(fetchMock).toHaveBeenCalledOnce();
    });

    describe("confirmPassword", () => {
        it("confirms the password", async () => {
            answers["POST /confirm-password"] = status(201);
            const { confirmPassword, passwordError } = useSignedInDevices();

            expect(await confirmPassword("secret")).toBe(true);

            expect(JSON.parse(String(fetchMock.mock.calls[0][1].body))).toEqual({ password: "secret" });
            expect(passwordError.value).toBe("");
        });

        it("puts a wrong password's message under the field", async () => {
            answers["POST /confirm-password"] = status(422, { errors: { password: ["Wrong password."] } });
            const { confirmPassword, passwordError } = useSignedInDevices();

            expect(await confirmPassword("wrong")).toBe(false);

            expect(passwordError.value).toBe("Wrong password.");
            expect(toasts()).toEqual([]);
        });

        it("says a throttled confirmation in a toast", async () => {
            answers["POST /confirm-password"] = status(429);
            const { confirmPassword } = useSignedInDevices();

            expect(await confirmPassword("secret")).toBe(false);

            expect(toasts()).toEqual([{ type: "error", message: "t:pages.dashboard.sessions.errors.throttled" }]);
        });
    });
});
