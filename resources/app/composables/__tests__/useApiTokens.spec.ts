// @vitest-environment node

import { beforeEach, describe, expect, it, vi } from "vitest";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { ApiToken } from "Types/apiTokens.ts";
import { useApiTokens } from "../useApiTokens.ts";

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

const site: ApiToken = {
    id: "9d7c3b1e-0000-4000-8000-000000000001",
    name: "My deck site",
    hint: "aB3x",
    createdAt: "2026-12-20T10:00:00+00:00",
    lastUsedAt: null
};
const PLAIN = "cantrip_" + "x".repeat(36) + "aB3x";

describe("useApiTokens", () => {
    beforeEach(() => {
        clearToasts();
        setPageProps({ csrfToken: "test-csrf-token", apiTokens: [] });
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        answers = {};
    });

    describe("create", () => {
        it("makes a token, keeps its whole value for the dialog and reloads the list alone", async () => {
            answers["POST /user/api-tokens"] = status(201, { token: site, plain: PLAIN });
            const { create, created } = useApiTokens();

            expect(await create("My deck site")).toBe("done");

            const [, init] = fetchMock.mock.calls[0];
            expect(JSON.parse(String(init.body))).toEqual({ name: "My deck site" });
            expect((init.headers as Record<string, string>)["X-CSRF-TOKEN"]).toBe("test-csrf-token");
            expect((init.headers as Record<string, string>).Accept).toBe("application/json");
            expect(created.value).toEqual({ name: "My deck site", plain: PLAIN });
            expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: ["apiTokens"] });
        });

        it("comes back for the password when the confirmation has lapsed, and says nothing", async () => {
            answers["POST /user/api-tokens"] = status(423);
            const { create, created } = useApiTokens();

            expect(await create("My deck site")).toBe("needs-password");

            expect(created.value).toBeNull();
            expect(toasts()).toEqual([]);
            expect(routerMock.reload).not.toHaveBeenCalled();
        });

        it("puts a refused name's message under the field, and clears it on the next try", async () => {
            answers["POST /user/api-tokens"] = status(422, { errors: { name: ["An account may hold 5 API tokens."] } });
            const { create, nameError } = useApiTokens();

            expect(await create("One more")).toBe("invalid");
            expect(nameError.value).toBe("An account may hold 5 API tokens.");
            expect(toasts()).toEqual([]);

            answers["POST /user/api-tokens"] = status(201, { token: site, plain: PLAIN });
            expect(await create("My deck site")).toBe("done");
            expect(nameError.value).toBe("");
        });

        it.each([
            [429, "t:pages.dashboard.api_tokens.errors.throttled"],
            [500, "t:pages.dashboard.api_tokens.errors.request"]
        ])("says a %i went wrong and shows no token", async (code, message) => {
            answers["POST /user/api-tokens"] = status(code);
            const { create, created } = useApiTokens();

            expect(await create("My deck site")).toBe("failed");

            expect(created.value).toBeNull();
            expect(toasts()).toEqual([{ type: "error", message }]);
            expect(routerMock.reload).not.toHaveBeenCalled();
        });

        it("runs one request at a time", async () => {
            let release: () => void = () => {};
            fetchMock.mockImplementationOnce(
                () =>
                    new Promise(resolve => {
                        release = () =>
                            resolve(new Response(JSON.stringify({ token: site, plain: PLAIN }), { status: 201 }));
                    })
            );
            const { create, remove, processing } = useApiTokens();

            const first = create("My deck site");
            expect(processing.value).toBe(true);
            expect(await create("Another")).toBe("cancelled");
            expect(await remove(site)).toBe("cancelled");
            release();

            expect(await first).toBe("done");
            expect(processing.value).toBe(false);
            expect(fetchMock).toHaveBeenCalledOnce();
        });
    });

    describe("remove", () => {
        it("deletes a token by its id, says so and reloads the list", async () => {
            answers[`DELETE /user/api-tokens/${site.id}`] = status(204);
            const { remove } = useApiTokens();

            expect(await remove(site)).toBe("done");

            expect(toasts()).toEqual([{ type: "success", message: "t:pages.dashboard.api_tokens.removed" }]);
            expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: ["apiTokens"] });
        });

        it("takes a token that is already gone as deleted", async () => {
            answers[`DELETE /user/api-tokens/${site.id}`] = status(404);
            const { remove } = useApiTokens();

            expect(await remove(site)).toBe("done");
            expect(routerMock.reload).toHaveBeenCalledOnce();
        });

        it("says a failure and reloads nothing", async () => {
            answers[`DELETE /user/api-tokens/${site.id}`] = status(500);
            const { remove } = useApiTokens();

            expect(await remove(site)).toBe("failed");
            expect(toasts()).toEqual([{ type: "error", message: "t:pages.dashboard.api_tokens.errors.request" }]);
            expect(routerMock.reload).not.toHaveBeenCalled();
        });
    });

    describe("confirmPassword", () => {
        it("confirms the password", async () => {
            answers["POST /confirm-password"] = status(201);
            const { confirmPassword, passwordError } = useApiTokens();

            expect(await confirmPassword("secret")).toBe(true);
            expect(JSON.parse(String(fetchMock.mock.calls[0][1].body))).toEqual({ password: "secret" });
            expect(passwordError.value).toBe("");
        });

        it("puts a wrong password's message under the field", async () => {
            answers["POST /confirm-password"] = status(422, { errors: { password: ["Wrong password."] } });
            const { confirmPassword, passwordError } = useApiTokens();

            expect(await confirmPassword("wrong")).toBe(false);
            expect(passwordError.value).toBe("Wrong password.");
            expect(toasts()).toEqual([]);
        });
    });
});
