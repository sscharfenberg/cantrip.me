// @vitest-environment node

import type * as SimpleWebAuthn from "@simplewebauthn/browser";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { useToast } from "Composables/useToast.ts";
import type { Passkey } from "Types/passkeys.ts";
import { usePasskeyManagement } from "../usePasskeyManagement.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({
    getI18n: () => ({
        global: {
            t: (key: string, values: Record<string, unknown> = {}) =>
                Object.keys(values).length ? `t:${key}:${JSON.stringify(values)}` : `t:${key}`
        }
    })
}));

/** What the composable shows for a message key — the i18n double above prefixes it. */
const translate = (key: string, values: Record<string, unknown> = {}): string =>
    Object.keys(values).length ? `t:${key}:${JSON.stringify(values)}` : `t:${key}`;

/** Drop the toasts an earlier test raised — their state is module-level, shared by every caller. */
const clearToasts = (): void => {
    const { activeToasts, removeToast } = useToast();
    [...activeToasts.value].forEach(toast => removeToast(toast.id));
};

/*
 * The dashboard section's requests. Three behaviours carry the weight:
 *
 * - a 423 is not an error but a QUESTION: the section asks for the password and runs the same
 *   action again, so it comes back as `needs-password` with nothing said;
 * - a new passkey is announced under the name the SERVER gave it;
 * - `allAcceptedCredentials` is sent only from the reload after a removal — a list read from
 *   props that predate a passkey would tell the password manager to hide that passkey.
 */

const webauthn = vi.hoisted(() => ({
    startRegistration: vi.fn(),
    sendSignal: vi.fn(() => Promise.resolve())
}));

vi.mock("@simplewebauthn/browser", async importOriginal => ({
    ...(await importOriginal<typeof SimpleWebAuthn>()),
    startRegistration: webauthn.startRegistration,
    sendSignal: webauthn.sendSignal
}));

/** What the authenticator hands back from a registration. */
const credential = { id: "new-cred", rawId: "new-cred", type: "public-key", response: {}, clientExtensionResults: {} };

/** An error named like the DOMException a browser rejects a ceremony with. */
const domError = (name: string): Error => Object.assign(new Error(name), { name });

/** A passkey row as the dashboard receives it. */
const passkey = (id: string, credentialId: string): Passkey => ({
    id,
    name: `Passkey ${id}`,
    credentialId,
    createdAt: "2026-12-19T10:00:00+00:00",
    lastUsedAt: null
});

/** Answers keyed by `METHOD url`; anything unlisted is a test bug. */
let answers: Record<string, () => Response>;

const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const answer = answers[`${init.method ?? "GET"} ${url}`];
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});

/** A JSON response. */
const json = (body: unknown, status = 200) => () => new Response(JSON.stringify(body), { status });

const account = { rpId: "cantrip.test", userId: "dXNlcg", name: "Ada", displayName: "Ada" };

/** Set the page's props as the dashboard sends them; `csrfToken` and the account are always there. */
const setPage = (props: Record<string, unknown> = {}): void =>
    setPageProps({ csrfToken: "test-csrf-token", passkeys: [], passkeyAccount: account, ...props });

describe("usePasskeyManagement", () => {
    beforeEach(() => {
        clearToasts();
        setPage();
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        webauthn.startRegistration.mockReset().mockResolvedValue(credential);
        webauthn.sendSignal.mockClear();
        answers = {
            "GET /user/passkeys/options": json({ options: { challenge: "c1", user: { id: "dXNlcg" } } }),
            "POST /user/passkeys": json({ id: "p-new", name: "Apple Passwords" }, 201)
        };
    });

    describe("add", () => {
        it("runs the ceremony on the server's challenge, stores it, and names it in the toast", async () => {
            const { add } = usePasskeyManagement();

            expect(await add()).toBe("done");

            expect(webauthn.startRegistration).toHaveBeenCalledWith({
                optionsJSON: { challenge: "c1", user: { id: "dXNlcg" } }
            });
            const stored = fetchMock.mock.calls.find(([url, init]) => url === "/user/passkeys" && init.method === "POST");
            expect(JSON.parse(String(stored![1].body))).toStrictEqual({ credential });
            expect(useToast().activeToasts.value[0]).toMatchObject({
                type: "success",
                message: translate("pages.dashboard.passkeys.added", { name: "Apple Passwords" })
            });
            expect(routerMock.reload).toHaveBeenCalledExactlyOnceWith({ only: ["passkeys", "passkeyAccount"] });
        });

        it("comes back for the password when the confirmation has lapsed, and says nothing", async () => {
            answers["GET /user/passkeys/options"] = () => new Response("{}", { status: 423 });
            const { add } = usePasskeyManagement();

            expect(await add()).toBe("needs-password");

            expect(webauthn.startRegistration).not.toHaveBeenCalled();
            expect(useToast().activeToasts.value).toHaveLength(0);
        });

        it("says nothing about a dialog the user closed", async () => {
            webauthn.startRegistration.mockRejectedValue(domError("NotAllowedError"));
            const { add } = usePasskeyManagement();

            expect(await add()).toBe("cancelled");
            expect(useToast().activeToasts.value).toHaveLength(0);
        });

        it("explains a password manager that already holds a passkey for this account", async () => {
            webauthn.startRegistration.mockRejectedValue(domError("InvalidStateError"));
            const { add } = usePasskeyManagement();

            await add();

            expect(useToast().activeToasts.value[0]).toMatchObject({
                type: "warning",
                message: translate("pages.dashboard.passkeys.errors.exists")
            });
        });

        it("reaches the browser's dialog with NOTHING awaited once the challenge is prepared", async () => {
            // Safari refuses a ceremony that a network round trip separates from the press, and
            // refuses it silently (NotAllowedError reads as a closed dialog). So the dialog must
            // be called before add() first yields — checked here without awaiting it.
            const { prepare, add } = usePasskeyManagement();
            await prepare();
            fetchMock.mockClear();

            const result = add();

            expect(webauthn.startRegistration).toHaveBeenCalledWith({
                optionsJSON: { challenge: "c1", user: { id: "dXNlcg" } }
            });
            expect(fetchMock).not.toHaveBeenCalled();
            expect(await result).toBe("done");
        });

        it("opens the password prompt without a request when the prefetch was refused", async () => {
            answers["GET /user/passkeys/options"] = () => new Response("{}", { status: 423 });
            const { prepare, add } = usePasskeyManagement();
            await prepare();
            fetchMock.mockClear();

            expect(await add()).toBe("needs-password");
            expect(fetchMock).not.toHaveBeenCalled();
            expect(useToast().activeToasts.value).toHaveLength(0);
        });

        it("waits for a prefetch in flight rather than fetching beside it", async () => {
            // Each fetch replaces the session's challenge, so two in a row would leave the
            // browser answering one the server has already forgotten.
            const { prepare, add } = usePasskeyManagement();
            const inFlight = prepare();

            const result = add();
            await inFlight;

            expect(await result).toBe("done");
            const challenges = fetchMock.mock.calls.filter(([url]) => url === "/user/passkeys/options");
            // One for the press, one for the next press (fetched once the attempt ended).
            expect(challenges).toHaveLength(2);
        });

        it("never answers the same challenge twice", async () => {
            answers["GET /user/passkeys/options"] = (() => {
                let n = 0;
                return () => new Response(JSON.stringify({ options: { challenge: `c${++n}` } }), { status: 200 });
            })();
            const { prepare, add } = usePasskeyManagement();
            await prepare();

            await add();
            await vi.waitFor(() => expect(fetchMock.mock.calls.filter(([url]) => url === "/user/passkeys/options")).toHaveLength(2));
            await add();

            expect(webauthn.startRegistration.mock.calls.map(([{ optionsJSON }]) => optionsJSON.challenge)).toStrictEqual(["c1", "c2"]);
        });

        it("fetches the challenge again after a confirmed password, and the re-run add uses it", async () => {
            answers["GET /user/passkeys/options"] = () => new Response("{}", { status: 423 });
            answers["POST /confirm-password"] = () => new Response(null, { status: 201 });
            const { prepare, add, confirmPassword } = usePasskeyManagement();
            await prepare();
            expect(await add()).toBe("needs-password");

            answers["GET /user/passkeys/options"] = json({ options: { challenge: "after-confirm" } });
            expect(await confirmPassword("secret")).toBe(true);

            expect(await add()).toBe("done");
            expect(webauthn.startRegistration).toHaveBeenCalledWith({ optionsJSON: { challenge: "after-confirm" } });
        });

        it("reports a credential the server refused", async () => {
            answers["POST /user/passkeys"] = json({ errors: { credential: ["nope"] } }, 422);
            const { add } = usePasskeyManagement();

            expect(await add()).toBe("failed");
            expect(useToast().activeToasts.value[0].message).toBe(translate("pages.dashboard.passkeys.errors.not_saved"));
            expect(routerMock.reload).not.toHaveBeenCalled();
        });
    });

    describe("remove", () => {
        it("removes, reloads, and only THEN tells the browser what is still accepted", async () => {
            answers["DELETE /user/passkeys/p1"] = () => new Response(null, { status: 204 });
            setPage({ passkeys: [passkey("p1", "cred-1"), passkey("p2", "cred-2")] });
            const { remove } = usePasskeyManagement();

            expect(await remove(passkey("p1", "cred-1"))).toBe("done");
            expect(webauthn.sendSignal).not.toHaveBeenCalled();

            // The reload answers with the server's current list; the signal is read from it.
            const [options] = routerMock.reload.mock.calls[0] as [{ only: string[]; onSuccess: () => void }];
            expect(options).toMatchObject({ only: ["passkeys", "passkeyAccount"] });
            setPage({ passkeys: [passkey("p2", "cred-2")] });
            options.onSuccess();

            expect(webauthn.sendSignal).toHaveBeenCalledWith({
                signalName: "allAcceptedCredentials",
                rpID: "cantrip.test",
                userID: "dXNlcg",
                allAcceptedCredentialIDs: ["cred-2"]
            });
        });

        it("treats a passkey already gone as removed", async () => {
            answers["DELETE /user/passkeys/p1"] = () => new Response("", { status: 404 });
            const { remove } = usePasskeyManagement();

            expect(await remove(passkey("p1", "cred-1"))).toBe("done");
            expect(useToast().activeToasts.value[0].type).toBe("success");
        });

        it("comes back for the password when the confirmation has lapsed", async () => {
            answers["DELETE /user/passkeys/p1"] = () => new Response("{}", { status: 423 });
            const { remove } = usePasskeyManagement();

            expect(await remove(passkey("p1", "cred-1"))).toBe("needs-password");
            expect(routerMock.reload).not.toHaveBeenCalled();
        });
    });

    describe("confirmPassword", () => {
        it("puts a refused password's message under the field", async () => {
            answers["POST /confirm-password"] = json({ errors: { password: ["Falsches Passwort."] } }, 422);
            const { confirmPassword, passwordError } = usePasskeyManagement();

            expect(await confirmPassword("falsch")).toBe(false);
            expect(passwordError.value).toBe("Falsches Passwort.");
        });

        it("answers true once the server accepts it", async () => {
            answers["POST /confirm-password"] = () => new Response(null, { status: 201 });
            const { confirmPassword, passwordError } = usePasskeyManagement();

            expect(await confirmPassword("richtig")).toBe(true);
            expect(passwordError.value).toBe("");
        });
    });

    describe("signalUserDetails", () => {
        it("tells the password manager the account's current name", () => {
            setPage({ passkeys: [passkey("p1", "cred-1")] });

            usePasskeyManagement().signalUserDetails();

            expect(webauthn.sendSignal).toHaveBeenCalledWith({
                signalName: "currentUserDetails",
                rpID: "cantrip.test",
                userID: "dXNlcg",
                userName: "Ada",
                userDisplayName: "Ada"
            });
        });

        it("sends nothing for an account with no passkeys", () => {
            usePasskeyManagement().signalUserDetails();

            expect(webauthn.sendSignal).not.toHaveBeenCalled();
        });
    });
});
