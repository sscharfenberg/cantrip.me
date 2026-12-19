import type * as SimpleWebAuthn from "@simplewebauthn/browser";
import { flushPromises } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { ref } from "vue";
import type { Ref } from "vue";
import { routerMock, setPageProps } from "@/test/inertia.ts";
import { withSetup } from "@/test/withSetup.ts";
import { usePasskeyLogin } from "../usePasskeyLogin.ts";
import type { UsePasskeyLoginReturn } from "../usePasskeyLogin.ts";

vi.mock("@inertiajs/vue3", async () => (await import("@/test/inertia.ts")).inertiaModuleMock());
vi.mock("@/i18n.ts", () => ({ getI18n: () => ({ global: { t: (key: string) => `t:${key}` } }) }));

/** What the composable shows for a message key — the i18n double above prefixes it. */
const translate = (key: string): string => `t:${key}`;

/*
 * The login page's passkey half. What these pin is the CHOREOGRAPHY, because each step of it
 * exists for a browser behaviour a test cannot see:
 *
 * - one challenge serves autofill AND the button, so the button reaches the browser's dialog
 *   with nothing awaited in front of it (Safari counts a request between click and ceremony
 *   against the gesture);
 * - a new challenge is fetched only after a POST, because only a POST spends one;
 * - autofill never starts while the button's ceremony runs — starting a ceremony aborts the
 *   one before it, so a late autofill would close the dialog the user just opened.
 *
 * The WebAuthn library is replaced by a fake that behaves like the real one where it matters:
 * a new ceremony rejects the pending autofill request with an AbortError.
 */

const webauthn = vi.hoisted(() => ({
    startAuthentication: vi.fn(),
    browserSupportsWebAuthn: vi.fn(() => true),
    browserSupportsWebAuthnAutofill: vi.fn(() => Promise.resolve(true)),
    sendSignal: vi.fn(() => Promise.resolve()),
    cancelCeremony: vi.fn()
}));

vi.mock("@simplewebauthn/browser", async importOriginal => ({
    ...(await importOriginal<typeof SimpleWebAuthn>()),
    startAuthentication: webauthn.startAuthentication,
    browserSupportsWebAuthn: webauthn.browserSupportsWebAuthn,
    browserSupportsWebAuthnAutofill: webauthn.browserSupportsWebAuthnAutofill,
    sendSignal: webauthn.sendSignal,
    WebAuthnAbortService: { cancelCeremony: webauthn.cancelCeremony }
}));

/** What the authenticator hands back — its shape only matters to the server. */
const credential = { id: "cred-1", rawId: "cred-1", type: "public-key", response: {}, clientExtensionResults: {} };

/** An error named like the DOMException a browser rejects a ceremony with. */
const domError = (name: string): Error => Object.assign(new Error(name), { name });

/** The autofill request currently waiting, so a test can let the user pick from it. */
let pendingAutofill: { resolve: (value: unknown) => void; reject: (reason: unknown) => void } | null;
/** How the next BUTTON ceremony ends. */
let buttonCeremony: () => Promise<unknown>;

/** Challenges handed out so far — the nth GET answers `challenge-n`. */
let challengesIssued: number;
/** What the next POST answers. */
let loginAnswer: () => Response;
/** Holds the next challenge GET open until released, for the races. */
let holdNextChallenge: Promise<void> | null;
/** Statuses the next challenge GETs answer with instead of a challenge, in order. */
let refuseChallenges: number[];

const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    if (url === "/passkeys/login/options") {
        if (holdNextChallenge) await holdNextChallenge;
        const refused = refuseChallenges.shift();
        if (refused !== undefined) return new Response("", { status: refused });
        challengesIssued += 1;
        return new Response(JSON.stringify({ options: { challenge: `challenge-${challengesIssued}`, rpId: "cantrip.test" } }));
    }
    if (url === "/passkeys/login" && init.method === "POST") return loginAnswer();
    throw new Error(`unexpected request ${url}`);
});

/** The challenge GETs made so far. */
const challengeRequests = (): number => fetchMock.mock.calls.filter(([url]) => url === "/passkeys/login/options").length;

/** The bodies of the sign-in POSTs made so far. */
const loginBodies = (): Record<string, unknown>[] =>
    fetchMock.mock.calls.filter(([url]) => url === "/passkeys/login").map(([, init]) => JSON.parse(String(init.body)));

/** Each ceremony the page started, as `{ challenge, autofill }`. */
const ceremonies = (): { challenge: string; autofill: boolean }[] =>
    webauthn.startAuthentication.mock.calls.map(([options]) => ({
        challenge: options.optionsJSON.challenge,
        autofill: options.useBrowserAutofill === true
    }));

/** Mount a host that runs the composable, and hand back its API. */
const mountLogin = (remember: Ref<boolean> = ref(true)): UsePasskeyLoginReturn =>
    withSetup(() => usePasskeyLogin(remember))[0];

/** A 422 with the given field errors. */
const unprocessable = (errors: Record<string, string[]>) => () =>
    new Response(JSON.stringify({ errors }), { status: 422 });

describe("usePasskeyLogin", () => {
    beforeEach(() => {
        setPageProps({ csrfToken: "test-csrf-token", features: { passkeys: true } });
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        Object.values(webauthn).forEach(mock => mock.mockClear());
        webauthn.browserSupportsWebAuthn.mockReturnValue(true);
        webauthn.browserSupportsWebAuthnAutofill.mockResolvedValue(true);

        challengesIssued = 0;
        holdNextChallenge = null;
        refuseChallenges = [];
        pendingAutofill = null;
        buttonCeremony = () => Promise.resolve(credential);
        loginAnswer = () => new Response(JSON.stringify({ redirect: "/dashboard" }));

        webauthn.startAuthentication.mockImplementation((options: { useBrowserAutofill?: boolean }) => {
            // The real library aborts whatever ceremony is pending when a new one starts.
            pendingAutofill?.reject(domError("AbortError"));
            pendingAutofill = null;
            if (options.useBrowserAutofill) {
                return new Promise((resolve, reject) => {
                    pendingAutofill = { resolve, reject };
                });
            }
            return buttonCeremony();
        });
    });

    it("offers passkeys in the name field's autofill as soon as the page is up", async () => {
        mountLogin();
        await flushPromises();

        expect(challengeRequests()).toBe(1);
        expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: true }]);
    });

    it("signs in from autofill once the user picks a passkey", async () => {
        mountLogin();
        await flushPromises();

        pendingAutofill!.resolve(credential);
        await flushPromises();

        expect(loginBodies()).toStrictEqual([{ credential, remember: true }]);
        expect(routerMock.visit).toHaveBeenCalledExactlyOnceWith("/dashboard");
    });

    it("hands the button the challenge already held, with nothing fetched between click and dialog", async () => {
        const login = mountLogin();
        await flushPromises();

        await login.signIn();
        await flushPromises();

        expect(challengeRequests()).toBe(1);
        expect(ceremonies()).toStrictEqual([
            { challenge: "challenge-1", autofill: true },
            { challenge: "challenge-1", autofill: false }
        ]);
        expect(routerMock.visit).toHaveBeenCalledWith("/dashboard");
    });

    it("reaches the browser's dialog before the press has awaited anything", async () => {
        // Not even a resolved promise: Safari measures the gap from the click, and the press
        // must not depend on how a browser schedules microtasks either.
        const login = mountLogin();
        await flushPromises();

        const pressed = login.signIn();

        expect(ceremonies()[ceremonies().length - 1]).toStrictEqual({ challenge: "challenge-1", autofill: false });
        await pressed;
    });

    it("asks again on the press for a challenge that failed to arrive, rather than reporting it", async () => {
        // A 429 at page load — everybody behind one address shares the ceiling.
        refuseChallenges = [429];
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBeNull();
        expect(ceremonies()[ceremonies().length - 1]).toStrictEqual({ challenge: "challenge-1", autofill: false });
        expect(routerMock.visit).toHaveBeenCalledWith("/dashboard");
    });

    it("says 'wait' when the challenge is still refused for throttling", async () => {
        refuseChallenges = [429, 429, 429, 429];
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBe(translate("pages.login.passkey.throttled"));
        expect(login.processing.value).toBe(false);
        expect(ceremonies().filter(ceremony => !ceremony.autofill)).toStrictEqual([]);
    });

    it("reads 'stay signed in' when the assertion is posted, not when autofill was armed", async () => {
        const remember = ref(true);
        const login = mountLogin(remember);
        await flushPromises();

        remember.value = false;
        await login.signIn();

        expect(loginBodies()[0].remember).toBe(false);
    });

    it("says nothing about a closed dialog and puts autofill back on the same challenge", async () => {
        buttonCeremony = () => Promise.reject(domError("NotAllowedError"));
        const login = mountLogin();
        await flushPromises();

        await login.signIn();
        await flushPromises();

        expect(login.error.value).toBeNull();
        expect(login.processing.value).toBe(false);
        expect(challengeRequests()).toBe(1);
        expect(ceremonies()[ceremonies().length - 1]).toStrictEqual({ challenge: "challenge-1", autofill: true });
    });

    it("says so when the ceremony itself failed", async () => {
        buttonCeremony = () => Promise.reject(domError("SecurityError"));
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBe(translate("pages.login.passkey.failed"));
    });

    it("fetches a fresh challenge after a refused sign-in, because the POST spent the old one", async () => {
        loginAnswer = unprocessable({ credential: ["Unable to verify passkey."] });
        const login = mountLogin();
        await flushPromises();

        await login.signIn();
        await flushPromises();

        expect(login.error.value).toBe(translate("pages.login.passkey.failed"));
        expect(challengeRequests()).toBe(2);
        expect(ceremonies()[ceremonies().length - 1]).toStrictEqual({ challenge: "challenge-2", autofill: true });
    });

    it("tells the browser to forget a passkey the server no longer knows", async () => {
        loginAnswer = unprocessable({ unknown_credential: ["Nicht mehr hinterlegt."] });
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBe(translate("pages.login.passkey.unknown"));
        expect(webauthn.sendSignal).toHaveBeenCalledWith({
            signalName: "unknownCredential",
            rpID: "cantrip.test",
            credentialID: "cred-1"
        });
    });

    it("shows the server's own sentence for an unverified account, as the password form does", async () => {
        loginAnswer = unprocessable({ unverified: ["Bitte bestätige zuerst deine E-Mail-Adresse."] });
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBe("Bitte bestätige zuerst deine E-Mail-Adresse.");
        expect(webauthn.sendSignal).not.toHaveBeenCalled();
    });

    it.each([
        [429, "pages.login.passkey.throttled"],
        [419, "pages.login.passkey.expired"],
        [500, "pages.login.passkey.failed"]
    ])("explains a %i in words", async (status, key) => {
        loginAnswer = () => new Response("", { status });
        const login = mountLogin();
        await flushPromises();

        await login.signIn();

        expect(login.error.value).toBe(translate(key));
        expect(login.processing.value).toBe(false);
    });

    describe("never cutting the button's dialog short", () => {
        it("does not arm autofill when the button was pressed before the page had a challenge", async () => {
            let release!: () => void;
            holdNextChallenge = new Promise(resolve => (release = resolve));
            const login = mountLogin();

            const pressed = login.signIn();
            await flushPromises();
            release();
            await pressed;

            expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: false }]);
        });

        it("does not arm autofill whose challenge arrives after the button was pressed", async () => {
            // The subtle order: autofill is ALREADY waiting for the challenge when the button
            // is pressed, both wait on the same request, and autofill's turn comes first.
            let release!: () => void;
            holdNextChallenge = new Promise(resolve => (release = resolve));
            buttonCeremony = () => new Promise(() => {});
            const login = mountLogin();
            await flushPromises();

            void login.signIn();
            release();
            await flushPromises();

            expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: false }]);
        });
    });

    it("stops offering passkeys when asked — the two-factor step", async () => {
        const login = mountLogin();
        await flushPromises();

        login.stop();
        pendingAutofill?.reject(domError("AbortError"));
        await flushPromises();

        expect(webauthn.cancelCeremony).toHaveBeenCalled();
        expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: true }]);
    });

    it("offers them again on the same challenge when the user goes back from the two-factor step", async () => {
        // The password POST spends no passkey challenge, so the held one still signs in.
        const login = mountLogin();
        await flushPromises();
        login.stop();
        pendingAutofill?.reject(domError("AbortError"));
        await flushPromises();

        login.resume();
        await flushPromises();

        expect(challengeRequests()).toBe(1);
        expect(ceremonies()).toStrictEqual([
            { challenge: "challenge-1", autofill: true },
            { challenge: "challenge-1", autofill: true }
        ]);
    });

    it("does not start a second autofill request when resumed while one is still waiting", async () => {
        const login = mountLogin();
        await flushPromises();

        login.resume();
        await flushPromises();

        expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: true }]);
    });

    it("brings nothing back once the page has gone", async () => {
        const [login, app] = withSetup(() => usePasskeyLogin(ref(true)));
        await flushPromises();
        app.unmount();
        pendingAutofill?.reject(domError("AbortError"));
        await flushPromises();

        login.resume();
        await flushPromises();

        expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: true }]);
    });

    it("offers nothing while the feature is off, and asks the server for nothing", async () => {
        setPageProps({ csrfToken: "test-csrf-token", features: { passkeys: false } });
        const login = mountLogin();
        await flushPromises();

        expect(login.supported.value).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
        expect(webauthn.startAuthentication).not.toHaveBeenCalled();
    });

    it("offers nothing on a browser without WebAuthn, and asks the server for nothing", async () => {
        webauthn.browserSupportsWebAuthn.mockReturnValue(false);
        const login = mountLogin();
        await flushPromises();

        expect(login.supported.value).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("still signs in from the button where the browser has no passkey autofill", async () => {
        webauthn.browserSupportsWebAuthnAutofill.mockResolvedValue(false);
        const login = mountLogin();
        await flushPromises();
        expect(ceremonies()).toStrictEqual([]);
        // …but the challenge is fetched all the same, so the press has nothing to wait for.
        expect(challengeRequests()).toBe(1);

        await login.signIn();

        expect(ceremonies()).toStrictEqual([{ challenge: "challenge-1", autofill: false }]);
        expect(routerMock.visit).toHaveBeenCalledWith("/dashboard");
    });
});
